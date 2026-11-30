<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;

/** "Back up now" from the settings page (runs in the queue so the page does not wait for pg_dump). */
class RunBackup implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;
    public int $tries = 1;

    public function handle(): void
    {
        Artisan::call('crm:backup', ['--force' => true]);
    }
}
