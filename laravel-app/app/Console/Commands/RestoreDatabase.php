<?php

namespace App\Console\Commands;

use App\Services\Backup;
use Illuminate\Console\Command;

/**
 * Restores the database from an R2 backup.
 *   php artisan crm:backup-restore --list
 *   php artisan crm:backup-restore                 the newest backup (asks first)
 *   php artisan crm:backup-restore --key=<key>
 * Stop the workers first (pm2 stop ecosystem.config.cjs) and put the site in maintenance (php artisan down).
 */
class RestoreDatabase extends Command
{
    protected $signature = 'crm:backup-restore {--list : Show the backups} {--key= : Restore this backup instead of the newest}';

    protected $description = 'Restore the PostgreSQL database from a Cloudflare R2 backup (replaces all current data)';

    public function handle(Backup $backup): int
    {
        if (! $backup->configured()) {
            $this->error('R2 is not configured.');

            return self::FAILURE;
        }
        $all = $backup->list();
        if ($this->option('list')) {
            $this->table(['Backup', 'Size'], array_map(fn ($b) => [$b['key'], number_format($b['size'] / 1024).' KB'], $all));

            return self::SUCCESS;
        }
        $pick = $this->option('key') ? collect($all)->firstWhere('key', $this->option('key')) : end($all);
        if (! $pick) {
            $this->error($this->option('key') ? 'No such backup. Use --list.' : 'There are no backups yet.');

            return self::FAILURE;
        }
        $this->warn("This REPLACES everything in database \"".config('database.connections.'.config('database.default').'.database')."\" with {$pick['key']}.");
        $this->warn('Stop the workers first: pm2 stop ecosystem.config.cjs, and run: php artisan down');
        if (! $this->confirm('Continue?')) {
            return self::FAILURE;
        }
        $backup->restore($pick['key']);
        $this->info('Restored. Run: php artisan migrate --force && php artisan up, then pm2 start ecosystem.config.cjs');

        return self::SUCCESS;
    }
}
