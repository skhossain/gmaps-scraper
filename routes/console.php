<?php

use Illuminate\Support\Facades\Schedule;

// Runs under `php artisan schedule:work` (PM2 app "crm-scheduler").

// Database backup to Cloudflare R2; skipped when nothing changed (and when R2 is not configured).
$every = max(5, (int) config('backup.every_minutes'));
Schedule::command('crm:backup')
    ->cron($every >= 60 ? '0 * * * *' : "*/{$every} * * * *") // */N only works for N < 60
    ->withoutOverlapping(120);

// Call recordings: finish abandoned ones, upload pending ones to R2, repair ones wrongly marked failed, apply retention.
Schedule::command('crm:recordings')->everyTwoHours()->withoutOverlapping();

// WhatsApp chat files: copy any not yet in R2 (old ones, or ones that failed earlier).
Schedule::command('crm:chat-media')->hourly()->withoutOverlapping();

// Housekeeping
Schedule::command('queue:prune-failed --hours=720')->daily();
