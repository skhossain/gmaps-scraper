<?php

// PostgreSQL backups to Cloudflare R2 (php artisan crm:backup, run by the scheduler).
return [
    'configured' => (filled(env('R2_ENDPOINT')) || filled(env('R2_ACCOUNT_ID'))) && filled(env('R2_ACCESS_KEY_ID')) && filled(env('R2_SECRET_ACCESS_KEY')) && filled(env('R2_BUCKET')),
    'prefix' => env('R2_PREFIX', 'crm/'),                       // folder inside the bucket
    'every_minutes' => (int) env('BACKUP_EVERY_MINUTES', 60),   // a backup is made this often, if anything changed
    'force_every_hours' => 24,                                  // ...and at least this often anyway
    'keep_recent' => (int) env('BACKUP_KEEP_RECENT', 48),       // newest backups to keep
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),           // plus the newest one of each day for this many days
    // Call recordings in R2 older than this many days are deleted (0 = keep forever).
    'recordings_keep_days' => (int) env('RECORDINGS_KEEP_DAYS', 0),
    'pg_dump' => env('PG_DUMP_PATH', 'pg_dump'),
    'pg_restore' => env('PG_RESTORE_PATH', 'pg_restore'),
];
