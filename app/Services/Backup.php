<?php

namespace App\Services;

use App\Models\Setting;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * PostgreSQL backups to Cloudflare R2.
 *
 * pg_dump in custom format (compressed, restorable table by table with pg_restore) is uploaded as
 *   <R2_PREFIX>backups/2026-11-30T16-05-00-Dhaka.dump   (Asia/Dhaka time; older ones are named in UTC: ...T10-05-00Z.dump)
 * A Dhaka name is never earlier than the UTC name of the same moment, so the names still sort oldest to newest.
 * Old ones are pruned: only the newest `keep_recent` (default 2) stay; `keep_days` > 0 also keeps one per day.
 * Status (including why old ones could not be deleted) is kept in the settings table so the admin page can show it.
 */
class Backup
{
    public function configured(): bool
    {
        return (bool) config('backup.configured');
    }

    private function disk()
    {
        return Storage::disk('r2');
    }

    private function dir(): string
    {
        return rtrim(config('backup.prefix'), '/').'/backups';
    }

    /** A cheap "did anything change?" counter: rows inserted/updated/deleted since the statistics started. */
    public function changeCounter(): string
    {
        return (string) DB::selectOne('SELECT coalesce(sum(n_tup_ins + n_tup_upd + n_tup_del), 0) AS n FROM pg_stat_user_tables')->n;
    }

    /** @return array{key: string, size: int}|null null when skipped (nothing changed) */
    public function run(bool $force = false): ?array
    {
        if (! $this->configured()) {
            throw new RuntimeException('R2 is not configured (R2_ENDPOINT, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_BUCKET).');
        }
        $last = json_decode(Setting::get('backup:last', '{}'), true) ?: [];
        $counter = $this->changeCounter();
        $recent = isset($last['at']) && now()->diffInHours($last['at'], true) < config('backup.force_every_hours');
        if (! $force && $recent && ($last['counter'] ?? null) === $counter) {
            $this->pruneAndRecord(); // old backups go even when no new one is needed

            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'crm-backup-');
        try {
            $this->pgDump($file);
            $key = $this->dir().'/'.now()->setTimezone(config('app.display_timezone'))->format('Y-m-d\TH-i-s').'-Dhaka.dump';
            $stream = fopen($file, 'r');
            $this->disk()->writeStream($key, $stream, ['ContentType' => 'application/octet-stream']);
            if (is_resource($stream)) {
                fclose($stream);
            }
            $size = filesize($file);
            Setting::put('backup:last', json_encode(['at' => now()->toIso8601String(), 'key' => $key, 'size' => $size, 'counter' => $counter]));
            Setting::put('backup:error', '');
            $this->pruneAndRecord();

            return ['key' => $key, 'size' => $size];
        } catch (\Throwable $e) {
            Setting::put('backup:error', json_encode(['at' => now()->toIso8601String(), 'message' => mb_substr($e->getMessage(), 0, 500)]));
            throw $e;
        } finally {
            @unlink($file);
        }
    }

    /** All backups, oldest first: [['key' => ..., 'size' => ...]] */
    public function list(): array
    {
        return collect($this->disk()->files($this->dir()))
            ->filter(fn ($k) => str_ends_with($k, '.dump'))->sort()->values()
            ->map(fn ($k) => ['key' => $k, 'size' => $this->disk()->size($k)])->all();
    }

    public function prune(): int
    {
        $keys = array_column($this->list(), 'key');
        $keep = array_flip(array_slice($keys, -config('backup.keep_recent')));
        $cutoff = now()->setTimezone(config('app.display_timezone'))->subDays(config('backup.keep_days'))->format('Y-m-d');
        $newestPerDay = [];
        foreach ($keys as $k) {
            if (config('backup.keep_days') > 0 && preg_match('#/(\d{4}-\d{2}-\d{2})T#', $k, $m) && $m[1] >= $cutoff) {
                $newestPerDay[$m[1]] = $k; // keys sort by time, so the last one of a day wins
            }
        }
        $keep += array_flip($newestPerDay);
        $delete = array_values(array_filter($keys, fn ($k) => ! isset($keep[$k])));
        if ($delete) {
            $this->disk()->delete($delete);
        }

        return count($delete);
    }

    /**
     * Prunes without failing the backup itself. A failure is logged and kept in `backup:prune-error`, so the settings page
     * shows why old backups stay (e.g. an R2 token without delete permission or a bucket lock rule); a success clears it.
     */
    private function pruneAndRecord(): void
    {
        try {
            $this->prune();
            Setting::put('backup:prune-error', '');
        } catch (\Throwable $e) {
            report($e);
            $cause = $e->getPrevious();
            $detail = $cause instanceof AwsException ? $cause->getAwsErrorCode().': '.$cause->getAwsErrorMessage() : $cause?->getMessage();
            $message = trim($e->getMessage().' '.$detail);
            Setting::put('backup:prune-error', json_encode(['at' => now()->toIso8601String(), 'message' => mb_substr($message, 0, 500)]));
        }
    }

    /** Downloads a backup and restores it over the current database (everything in it is replaced). */
    public function restore(string $key): void
    {
        $file = tempnam(sys_get_temp_dir(), 'crm-restore-');
        try {
            $out = fopen($file, 'w');
            stream_copy_to_stream($this->disk()->readStream($key), $out);
            fclose($out);
            $db = config('database.connections.'.config('database.default'));
            // --clean --if-exists: drop and recreate every object; --no-owner: works under a different database user
            $p = new Process([config('backup.pg_restore'), '--clean', '--if-exists', '--no-owner', '--no-privileges', '--single-transaction',
                '-h', $db['host'], '-p', (string) $db['port'], '-U', $db['username'], '-d', $db['database'], $file],
                null, ['PGPASSWORD' => (string) $db['password']], null, 3600);
            $p->mustRun();
        } finally {
            @unlink($file);
        }
    }

    public function status(): array
    {
        return [
            'configured' => $this->configured(),
            'last' => json_decode(Setting::get('backup:last', 'null'), true),
            'error' => json_decode(Setting::get('backup:error', '') ?: 'null', true),
            'pruneError' => json_decode(Setting::get('backup:prune-error', '') ?: 'null', true),
            'everyMinutes' => config('backup.every_minutes'),
        ];
    }

    private function pgDump(string $file): void
    {
        $db = config('database.connections.'.config('database.default'));
        $p = new Process([config('backup.pg_dump'), '--format=custom', '--compress=6', '--no-owner', '--no-privileges',
            '-h', $db['host'], '-p', (string) $db['port'], '-U', $db['username'], '-f', $file, $db['database']],
            null, ['PGPASSWORD' => (string) $db['password']], null, 3600);
        $p->mustRun(); // throws with pg_dump's error output on failure
    }
}
