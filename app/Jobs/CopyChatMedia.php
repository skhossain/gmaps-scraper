<?php

namespace App\Jobs;

use App\Models\WaChatMessage;
use App\Services\WhatsApp\ChatMedia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies one chat file from Meta to R2. */
class CopyChatMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;
    public array $backoff = [30, 300, 1800];
    public int $timeout = 180;

    public function __construct(public int $messageId) {}

    public function handle(ChatMedia $media): void
    {
        if ($m = WaChatMessage::withTrashed()->find($this->messageId)) {
            $media->copy($m);
        }
    }
}
