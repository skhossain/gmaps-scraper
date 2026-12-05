<?php

namespace App\Console\Commands;

use App\Jobs\CopyChatMedia as CopyJob;
use App\Models\WaChatMessage;
use Illuminate\Console\Command;

/** Copies every chat file not yet in R2 (old ones once, and any that failed earlier). Safe to run again. */
class CopyChatMedia extends Command
{
    protected $signature = 'crm:chat-media {--limit=0 : stop after queueing this many}';

    protected $description = 'Queue copies of WhatsApp chat files (photos, voice, video, documents) to R2';

    public function handle(): int
    {
        if (! config('backup.configured')) {
            $this->warn('R2 is not configured.');

            return self::SUCCESS;
        }
        $limit = (int) $this->option('limit');
        $n = 0;
        WaChatMessage::withTrashed()->whereNotNull('media_id')->whereNull('media_status')->orderBy('id')
            ->select('id')->lazyById(500)->each(function ($m) use (&$n, $limit) {
                if ($limit && $n >= $limit) {
                    return false;
                }
                CopyJob::dispatch($m->id);
                $n++;
            });
        $this->info("Queued {$n} file(s).");

        return self::SUCCESS;
    }
}
