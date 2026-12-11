<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendAiReply;
use App\Models\Business;
use App\Models\ContactNote;
use App\Models\Message;
use App\Models\User;
use App\Models\WaConversation;
use App\Services\Push;
use App\Support\Realtime;
use Illuminate\Support\Facades\Log;

/** Applies one WhatsApp webhook payload: incoming messages and delivery statuses. */
class WebhookHandler
{
    // "Message undeliverable": the number has no WhatsApp account (or cannot receive this message).
    public const NOT_ON_WHATSAPP = 131026;

    public function __construct(private Inbox $inbox, private Calls $calls) {}

    /** True if the payload has call events (they are handled at once, not through the queue). */
    public static function hasCallEvents(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                if (! empty($v['calls']) || collect($v['statuses'] ?? [])->contains(fn ($s) => ($s['type'] ?? null) === 'call')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Call signalling: connect (SDP offer/answer), terminate, and call statuses. */
    public function handleCalls(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['calls'] ?? [] as $call) {
                    $this->safely(fn () => $this->calls->onCallWebhook($call, $value));
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    if (($status['type'] ?? null) === 'call') {
                        $this->safely(fn () => $this->calls->onCallStatus($status));
                    }
                }
            }
        }
    }

    public function handle(array $payload): void
    {
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return;
        }
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['messages'] ?? [] as $msg) {
                    $this->safely(fn () => $this->onMessage($msg, collect($value['contacts'] ?? [])->firstWhere('wa_id', $msg['from'] ?? null) ?? ($value['contacts'][0] ?? null)));
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    if (($status['type'] ?? null) !== 'call') { // call statuses: handleCalls()
                        $this->safely(fn () => $this->onStatus($status));
                    }
                }
            }
        }
    }

    /** One bad event must not stop the rest of the batch. */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::error('WhatsApp webhook event failed: '.$e->getMessage(), ['exception' => $e]);
        }
    }

    /** A customer wrote: store it in the inbox and keep a note on the matching business in the CRM. */
    private function onMessage(array $msg, ?array $contact): void
    {
        $saved = $this->inbox->recordIncoming($msg, $contact);
        if (! $saved) {
            return;
        }
        ['conversation' => $conv, 'message' => $m] = $saved;
        Realtime::send('inbox', 'wa.message', ['waId' => $conv->wa_id, 'message' => $m, 'conversation' => Inbox::present($conv)]);
        // The service worker / app skips it when the inbox is already open on screen.
        Push::notify(User::all()->filter(fn (User $u) => $u->hasPermission('inbox.view'))->pluck('id')->all(), [
            'title' => Inbox::present($conv)['business_name'] ?? $conv->name ?? '+'.$conv->wa_id, 'body' => $m->body ?: "[{$m->type}]",
            'url' => "/inbox?wa={$conv->wa_id}", 'tag' => "wa-{$conv->wa_id}", 'ttl' => 3600,
        ]);
        if ($conv->business_id) {
            ContactNote::create(['business_id' => $conv->business_id, 'kind' => 'whatsapp',
                'note' => 'Reply from '.($contact['profile']['name'] ?? $msg['from']).': '.($m->body ?: "[{$m->type}]")]);
        }
        if (AiReplier::enabled()) {
            SendAiReply::dispatch($m->id)->delay(now()->addSeconds(SendAiReply::delaySeconds()));
        }
    }

    /**
     * sent / delivered / read / failed for messages we sent. This is also the WhatsApp check for a number:
     * the Cloud API cannot look a number up in advance, but it reports the result of every send.
     */
    private function onStatus(array $status): void
    {
        if ($chat = $this->inbox->applyStatus($status)) {
            Realtime::send('inbox', 'wa.status', ['waId' => $chat->wa_id, 'id' => $chat->id, 'status' => $chat->status, 'error' => $chat->error, 'pricing_type' => $chat->pricing_type]);
            if (isset($status['pricing']) && ($conv = WaConversation::find($chat->wa_id))) { // the free / charged line of the chat
                Realtime::send('inbox', 'wa.message', ['waId' => $chat->wa_id, 'conversation' => Inbox::present($conv)]);
            }
        }
        $msg = Message::where('wa_message_id', $status['id'] ?? '')->first();
        if (! $msg || ! ($business = Business::find($msg->business_id))) {
            return;
        }
        $state = $status['status'] ?? '';
        if ($state === 'delivered' || $state === 'read') {
            $business->update(['no_whatsapp' => false]); // proof the number is on WhatsApp
        } elseif ($state === 'failed') {
            $err = $status['errors'][0] ?? [];
            $msg->update(['status' => 'draft', 'sent_at' => null]); // it never reached them
            $noWa = ($err['code'] ?? null) === self::NOT_ON_WHATSAPP;
            if ($noWa) {
                $business->update(['no_whatsapp' => true]);
            }
            ContactNote::create(['business_id' => $business->id, 'kind' => 'whatsapp', 'note' => sprintf('WhatsApp delivery failed (%s): %s%s',
                $err['code'] ?? '?', $err['title'] ?? $err['message'] ?? 'unknown error', $noWa ? ' - marked as no WhatsApp' : '')]);
        }
    }
}
