<?php

namespace App\Jobs;

use App\Exceptions\GeminiRateLimited;
use App\Models\WaChatMessage;
use App\Services\WhatsApp\AiReplier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts at least a minute after a customer's message (it takes as long as Gemini needs), so several quick messages
 * get one answer. On the free tier a busy or used-up Gemini puts the job back for later. A retry never sends twice:
 * once a reply is stored, the chat has a newer message and the AI stays quiet.
 */
class SendAiReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 10;

    public array $backoff = [30, 120];

    public function __construct(public int $messageId) {}

    /** The wait before the job runs: never under one minute. */
    public static function delaySeconds(): int
    {
        return max(60, (int) config('whatsapp.ai_reply.delay_seconds'));
    }

    public function handle(AiReplier $replier): void
    {
        $message = WaChatMessage::find($this->messageId);
        if (! $message) {
            return;
        }
        try {
            $replier->reply($message);
        } catch (GeminiRateLimited) {
            $this->release((int) config('whatsapp.ai_reply.rate_limit_wait_seconds'));
        }
    }
}
