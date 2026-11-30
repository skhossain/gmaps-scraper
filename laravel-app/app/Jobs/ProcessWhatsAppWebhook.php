<?php

namespace App\Jobs;

use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The webhook answers Meta at once; the payload is applied here, with retries. */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;
    public array $backoff = [5, 30, 120, 600];

    public function __construct(public array $payload) {}

    public function handle(WebhookHandler $handler): void
    {
        $handler->handle($this->payload);
    }
}
