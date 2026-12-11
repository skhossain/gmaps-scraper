<?php

namespace App\Console\Commands;

use App\Services\Backup;
use App\Support\Audit;
use Illuminate\Console\Command;

/** Backs the database up to R2. The scheduler runs it; it skips the upload when nothing changed. */
class BackupDatabase extends Command
{
    protected $signature = 'crm:backup {--force : Upload even if nothing changed}';

    protected $description = 'Back up the PostgreSQL database to Cloudflare R2';

    public function handle(Backup $backup): int
    {
        if (! $backup->configured()) {
            $this->warn('R2 is not configured; skipping (set R2_ENDPOINT, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_BUCKET).');

            return self::SUCCESS;
        }
        try {
            $r = $backup->run((bool) $this->option('force'));
        } catch (\Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());
            Audit::log('backup.failed', details: ['error' => mb_substr($e->getMessage(), 0, 300)], asSystem: true);

            return self::FAILURE;
        }
        if ($pruneError = $backup->status()['pruneError']) {
            $this->warn('Old backups could not be deleted: '.$pruneError['message']);
        }
        if (! $r) {
            $this->info('Nothing changed since the last backup; skipped.');

            return self::SUCCESS;
        }
        $this->info(sprintf('Uploaded %s (%s KB).', $r['key'], number_format($r['size'] / 1024)));
        Audit::log('backup.run', details: $r, asSystem: true);

        return self::SUCCESS;
    }
}
