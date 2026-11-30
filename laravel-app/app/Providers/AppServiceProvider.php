<?php

namespace App\Providers;

use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // `composer run dev` (php artisan dev) starts everything the app needs on a developer machine. Laravel
        // already adds: server, queue, reverb, logs, vite. Added here, as PM2 does on the server:
        if (class_exists(DevCommands::class)) {
            DevCommands::artisan('schedule:work', 'scheduler');                // backups, recording clean-up
            DevCommands::register('node collector-worker/worker.js', 'collector'); // Google Maps searches
        }
    }

    public function boot(): void
    {
        // On a developer machine, pages opened through a tunnel (e.g. the Android app pointed at cloudflared) cannot
        // reach the Vite dev server on localhost: give those visitors the built files (`npm run build`) instead.
        if ($this->app->isLocal() && ! $this->app->runningInConsole()
            && ! in_array(request()->getHost(), ['localhost', '127.0.0.1'], true)) {
            Vite::useHotFile(storage_path('framework/vite.hot.tunnel-unused'));
        }
    }
}
