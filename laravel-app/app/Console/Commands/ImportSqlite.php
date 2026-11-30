<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Copies all data from the old Express app's SQLite file (data/businesses.db) into PostgreSQL.
 *
 *   php artisan crm:import-sqlite /path/to/businesses-backup.db --dry-run     try it, change nothing
 *   php artisan crm:import-sqlite /path/to/businesses-backup.db --fresh --temp-password=Welcome-2026
 *
 * Always import from a COPY made with SQLite's backup (see README), never the live file.
 * Ids are kept, so links between rows and "?business=123" URLs stay valid.
 * Old password hashes (Node scrypt) cannot be checked by Laravel: users get a temporary password
 * and must change it at first login.
 */
class ImportSqlite extends Command
{
    protected $signature = 'crm:import-sqlite
        {file : Path to a copy of the old businesses.db}
        {--fresh : Empty the PostgreSQL tables first (required if they already contain data)}
        {--temp-password= : Temporary password for every imported user (otherwise set later with crm:set-password)}
        {--dry-run : Run the whole import inside a transaction and roll it back}
        {--chunk=1000 : Rows per batch}';

    protected $description = 'Import businesses, CRM history, users, settings and WhatsApp data from the old SQLite database';

    private const TARGET_TABLES = [
        'wa_calls', 'wa_chat_messages', 'wa_conversations', 'push_subscriptions', 'audit_log',
        'contact_notes', 'messages', 'settings', 'templates', 'businesses', 'sessions', 'users',
    ];

    private int $chunk;
    private array $report = [];
    /** @var array<int, true> imported user ids */
    private array $userIds = [];

    public function handle(): int
    {
        $file = $this->argument('file');
        if (! is_file($file)) {
            $this->error("File not found: {$file}");

            return self::FAILURE;
        }
        $this->chunk = max(100, (int) $this->option('chunk'));
        $tempPassword = $this->option('temp-password');
        if ($tempPassword !== null && strlen($tempPassword) < 8) {
            $this->error('--temp-password must be at least 8 characters.');

            return self::FAILURE;
        }

        config(['database.connections.legacy' => [
            'driver' => 'sqlite', 'database' => realpath($file), 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        $check = DB::connection('legacy')->selectOne('PRAGMA quick_check')->quick_check ?? null;
        if ($check !== 'ok') {
            $this->error("The SQLite file failed its integrity check: {$check}");

            return self::FAILURE;
        }
        if (! $this->sourceHas('businesses')) {
            $this->error('This does not look like the old app database (no "businesses" table).');

            return self::FAILURE;
        }

        $hasData = DB::table('businesses')->exists() || DB::table('users')->exists();
        if ($hasData && ! $this->option('fresh')) {
            $this->error('PostgreSQL already has data. Re-run with --fresh to replace it (everything in it will be deleted).');

            return self::FAILURE;
        }
        if ($hasData && ! $this->option('dry-run') && ! $this->option('no-interaction')
            && ! $this->confirm('This DELETES all data currently in PostgreSQL and replaces it. Continue?')) {
            return self::FAILURE;
        }

        $started = microtime(true);
        DB::beginTransaction();
        try {
            if ($this->option('fresh')) {
                DB::statement('TRUNCATE '.implode(', ', self::TARGET_TABLES).' RESTART IDENTITY CASCADE');
            }
            // last_activity is copied as-is, so the per-row triggers are not needed (and would be slow) here.
            DB::statement('ALTER TABLE messages DISABLE TRIGGER messages_activity');
            DB::statement('ALTER TABLE contact_notes DISABLE TRIGGER contact_notes_activity');

            $this->importUsers($tempPassword);
            $this->importBusinesses();
            $this->importTemplates();
            $this->importSettings();
            $this->importMessages();
            $this->importNotes();
            $this->importAuditLog();
            $this->importPushSubscriptions();
            $this->importWhatsApp();

            DB::statement('ALTER TABLE messages ENABLE TRIGGER messages_activity');
            DB::statement('ALTER TABLE contact_notes ENABLE TRIGGER contact_notes_activity');
            $this->resetSequences();

            if ($this->option('dry-run')) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Import failed, nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->table(['Table', 'In SQLite', 'Imported', 'Skipped', 'Why skipped'], $this->report);
        $this->info(sprintf('%s in %.1f s.', $this->option('dry-run') ? 'Dry run finished, everything rolled back' : 'Import committed', microtime(true) - $started));
        if (! $this->option('dry-run')) {
            $this->warn($tempPassword
                ? 'Every imported user can now sign in with the temporary password and must change it.'
                : 'Imported users have no usable password yet. Set one with: php artisan crm:set-password <username>');
        }

        return self::SUCCESS;
    }

    /* ------------------------------------------------------------------ */

    private function importUsers(?string $tempPassword): void
    {
        if (! $this->sourceHas('users')) {
            { $this->note('users', 0, 0); return; }
        }
        $cols = $this->sourceColumns('users');
        $defaults = config('permissions.default_user');
        $known = array_keys(config('permissions.list'));
        // One hash for everyone: bcrypt is deliberately slow, and the value is the same anyway.
        $hash = Hash::make($tempPassword ?? Str::random(48));
        $rows = [];
        $skipped = 0;
        $seen = [];
        foreach (DB::connection('legacy')->table('users')->orderBy('id')->cursor() as $u) {
            $name = $this->text($u->username);
            if ($name === '' || isset($seen[strtolower($name)])) {
                $skipped++;
                continue;
            }
            $seen[strtolower($name)] = true;
            $role = in_array($u->role, ['admin', 'user'], true) ? $u->role : 'user';
            $perms = $defaults;
            if (in_array('permissions', $cols, true) && $u->permissions !== null) {
                $perms = array_values(array_intersect($known, (array) json_decode($u->permissions, true)));
            }
            $rows[] = [
                'id' => $u->id, 'username' => $name, 'password' => $hash, 'role' => $role,
                'permissions' => json_encode($role === 'admin' ? [] : $perms), 'must_change_password' => true,
                'created_at' => $this->ts($u->created_at), 'updated_at' => $this->ts($u->created_at),
            ];
            $this->userIds[$u->id] = true;
        }
        DB::table('users')->insert($rows);
        $this->note('users', count($rows) + $skipped, count($rows), $skipped, $skipped ? 'empty or duplicate username' : '');
    }

    private function importBusinesses(): void
    {
        $cols = $this->sourceColumns('businesses');
        $has = fn ($c) => in_array($c, $cols, true);
        $this->copy('businesses', 'businesses', function ($b) use ($has) {
            $created = $this->ts($b->created_at);

            return [
                'id' => $b->id,
                'business_type' => $this->text($b->business_type),
                'district' => $this->text($b->district),
                'thana' => $has('thana') ? $this->text($b->thana) : '',
                'name' => $this->text($b->name),
                'phone' => mb_substr($this->text($b->phone), 0, 40),
                'address' => $this->text($b->address),
                'map_url' => $this->text($b->map_url),
                'active' => $has('active') ? (bool) $b->active : true,
                'no_whatsapp' => $has('no_whatsapp') ? (bool) $b->no_whatsapp : false,
                'last_activity' => $has('last_activity') ? $this->ts($b->last_activity) : null,
                'created_at' => $created,
                'updated_at' => $created,
            ];
        });
    }

    private function importTemplates(): void
    {
        if (! $this->sourceHas('templates')) {
            { $this->note('templates', 0, 0); return; }
        }
        $this->copy('templates', 'templates', fn ($t) => [
            'id' => $t->id, 'title' => mb_substr($this->text($t->title), 0, 100), 'body' => $this->text($t->body),
            'created_at' => $this->ts($t->updated_at), 'updated_at' => $this->ts($t->updated_at),
        ]);
    }

    private function importSettings(): void
    {
        if (! $this->sourceHas('settings')) {
            { $this->note('settings', 0, 0); return; }
        }
        $rows = DB::connection('legacy')->table('settings')->get()
            ->map(fn ($s) => ['key' => $this->text($s->key), 'value' => $this->text($s->value)])->all();
        DB::table('settings')->insert($rows);
        $this->note('settings', count($rows), count($rows));
    }

    private function importMessages(): void
    {
        if (! $this->sourceHas('messages')) {
            { $this->note('messages', 0, 0); return; }
        }
        $hasWa = in_array('wa_message_id', $this->sourceColumns('messages'), true);
        $this->copy('messages', 'messages', fn ($m) => [
            'id' => $m->id, 'business_id' => $m->business_id, 'channel' => $m->channel, 'body' => $this->text($m->body),
            'status' => $m->status, 'user_id' => $this->userOrNull($m->user_id),
            'wa_message_id' => $hasWa ? $m->wa_message_id : null,
            'created_at' => $this->ts($m->created_at), 'sent_at' => $this->ts($m->sent_at),
        ], requireBusiness: true);
    }

    private function importNotes(): void
    {
        if (! $this->sourceHas('contact_notes')) {
            { $this->note('contact_notes', 0, 0); return; }
        }
        $this->copy('contact_notes', 'contact_notes', fn ($n) => [
            'id' => $n->id, 'business_id' => $n->business_id, 'kind' => mb_substr($this->text($n->kind) ?: 'note', 0, 20),
            'note' => $this->text($n->note), 'user_id' => $this->userOrNull($n->user_id), 'created_at' => $this->ts($n->created_at),
        ], requireBusiness: true);
    }

    private function importAuditLog(): void
    {
        if (! $this->sourceHas('audit_log')) {
            { $this->note('audit_log', 0, 0); return; }
        }
        $this->copy('audit_log', 'audit_log', fn ($a) => [
            'id' => $a->id, 'user_id' => $a->user_id, 'username' => $a->username, 'action' => $a->action,
            'target_type' => $a->target_type, 'target_id' => $a->target_id,
            'details' => $a->details === null ? null : (json_decode($a->details) !== null ? $a->details : json_encode($a->details)),
            'ip' => $a->ip, 'created_at' => $this->ts($a->created_at),
        ]);
    }

    private function importPushSubscriptions(): void
    {
        if (! $this->sourceHas('push_subscriptions')) {
            { $this->note('push_subscriptions', 0, 0); return; }
        }
        $this->copy('push_subscriptions', 'push_subscriptions', fn ($p) => isset($this->userIds[$p->user_id]) ? [
            'id' => $p->id, 'user_id' => $p->user_id, 'kind' => $p->kind, 'endpoint' => $p->endpoint, 'keys' => $p->keys,
            'user_agent' => $p->user_agent, 'created_at' => $this->ts($p->created_at),
        ] : null, skipReason: 'user no longer exists');
    }

    private function importWhatsApp(): void
    {
        if ($this->sourceHas('wa_conversations')) {
            $this->copy('wa_conversations', 'wa_conversations', fn ($c) => [
                'wa_id' => $c->wa_id, 'name' => $c->name, 'business_id' => $c->business_id,
                'last_message_at' => $this->ts($c->last_message_at), 'last_preview' => mb_substr((string) $c->last_preview, 0, 200),
                'last_inbound_at' => $this->ts($c->last_inbound_at), 'unread' => (int) $c->unread,
                'call_permission' => $c->call_permission, 'call_permission_expires' => $c->call_permission_expires,
                'created_at' => $this->ts($c->created_at),
            ], orderBy: 'wa_id', fixBusinessIds: true);
        } else {
            $this->note('wa_conversations', 0, 0);
        }
        if ($this->sourceHas('wa_chat_messages')) {
            $this->copy('wa_chat_messages', 'wa_chat_messages', fn ($m) => [
                'id' => $m->id, 'wa_id' => $m->wa_id, 'direction' => $m->direction, 'type' => $m->type, 'body' => $this->text($m->body),
                'media_id' => $m->media_id, 'media_mime' => $m->media_mime, 'wa_message_id' => $m->wa_message_id,
                'status' => $m->status, 'error' => $m->error, 'user_id' => $this->userOrNull($m->user_id),
                'crm_message_id' => $m->crm_message_id, 'created_at' => $this->ts($m->created_at),
            ], fixCrmMessageIds: true);
        } else {
            $this->note('wa_chat_messages', 0, 0);
        }
        if ($this->sourceHas('wa_calls')) {
            $this->copy('wa_calls', 'wa_calls', fn ($c) => [
                'id' => $c->id, 'wa_call_id' => $c->wa_call_id, 'direction' => $c->direction, 'wa_id' => $c->wa_id, 'status' => $c->status,
                'user_id' => $this->userOrNull($c->user_id), 'created_at' => $this->ts($c->created_at), 'answered_at' => $this->ts($c->answered_at),
                'ended_at' => $this->ts($c->ended_at), 'duration' => $c->duration, 'end_reason' => $c->end_reason,
            ]);
        } else {
            $this->note('wa_calls', 0, 0);
        }
    }

    /* ------------------------------------------------------------------ */

    /**
     * Copies one table in batches. $map returns the PostgreSQL row, or null to skip it.
     * requireBusiness: drop rows whose business is gone (old orphans). fix*: clear links to rows that were not imported.
     */
    private function copy(string $from, string $to, callable $map, bool $requireBusiness = false, string $orderBy = 'id',
        bool $fixBusinessIds = false, bool $fixCrmMessageIds = false, string $skipReason = ''): void
    {
        $src = DB::connection('legacy')->table($from.' as s')->select('s.*')->orderBy('s.'.$orderBy);
        $total = DB::connection('legacy')->table($from)->count();
        $orphans = 0;
        if ($requireBusiness) {
            $src->join('businesses as b', 'b.id', '=', 's.business_id');
            $orphans = $total - (clone $src)->count();
            $skipReason = 'business no longer exists';
        }
        $bar = $this->output->createProgressBar($total);
        $bar->setFormat("  {$to}: %current%/%max% [%bar%] %percent:3s%%");
        $imported = 0;
        $skipped = 0;
        $batch = [];
        $flush = function () use (&$batch, &$imported, $to, $fixBusinessIds, $fixCrmMessageIds) {
            if (! $batch) {
                return;
            }
            if ($fixBusinessIds) {
                $this->nullMissing($batch, 'business_id', 'businesses');
            }
            if ($fixCrmMessageIds) {
                $this->nullMissing($batch, 'crm_message_id', 'messages');
            }
            DB::table($to)->insert($batch);
            $imported += count($batch);
            $batch = [];
        };
        foreach ($src->cursor() as $row) {
            $bar->advance();
            $mapped = $map($row);
            if ($mapped === null) {
                $skipped++;
                continue;
            }
            $batch[] = $mapped;
            if (count($batch) >= $this->chunk) {
                $flush();
            }
        }
        $flush();
        $bar->finish();
        $this->newLine();
        $this->note($to, $total, $imported, $orphans + $skipped, ($orphans + $skipped) ? $skipReason : '');
    }

    /** Sets $column to null in rows that point at ids missing from $table (one query per batch). */
    private function nullMissing(array &$batch, string $column, string $table): void
    {
        $ids = array_values(array_unique(array_filter(array_column($batch, $column))));
        if (! $ids) {
            return;
        }
        $exists = array_flip(DB::table($table)->whereIn('id', $ids)->pluck('id')->all());
        foreach ($batch as &$r) {
            if ($r[$column] !== null && ! isset($exists[$r[$column]])) {
                $r[$column] = null;
            }
        }
    }

    private function resetSequences(): void
    {
        foreach (['users', 'businesses', 'templates', 'messages', 'contact_notes', 'audit_log', 'push_subscriptions', 'wa_chat_messages', 'wa_calls'] as $t) {
            DB::statement("SELECT setval(pg_get_serial_sequence('{$t}', 'id'), COALESCE((SELECT MAX(id) FROM {$t}), 1), (SELECT MAX(id) FROM {$t}) IS NOT NULL)");
        }
    }

    private function note(string $table, int $source, int $imported, int $skipped = 0, string $why = ''): void
    {
        $this->report[] = [$table, number_format($source), number_format($imported), $skipped ? number_format($skipped) : '', $why];
    }

    private function sourceHas(string $table): bool
    {
        return DB::connection('legacy')->getSchemaBuilder()->hasTable($table);
    }

    private function sourceColumns(string $table): array
    {
        return DB::connection('legacy')->getSchemaBuilder()->getColumnListing($table);
    }

    private function userOrNull($id): ?int
    {
        return $id !== null && isset($this->userIds[$id]) ? (int) $id : null;
    }

    /** PostgreSQL rejects NUL bytes and invalid UTF-8, which SQLite accepts. */
    private function text($v): string
    {
        return $v === null ? '' : mb_scrub(str_replace("\0", '', (string) $v), 'UTF-8');
    }

    /** SQLite stores UTC as "YYYY-MM-DD HH:MM:SS" (no zone). */
    private function ts($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) {
            return $v.'+00';
        }
        try {
            return \Carbon\Carbon::parse($v, 'UTC')->utc()->format('Y-m-d H:i:sP');
        } catch (\Throwable) {
            throw new RuntimeException("Unreadable date: {$v}");
        }
    }
}
