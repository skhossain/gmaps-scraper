<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\Message;
use App\Models\User;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The WhatsApp inbox: one conversation per customer number (wa_id = international digits, 8801712345678),
 * every message in and out, fed by the webhook and by agents sending through the API.
 */
class Inbox
{
    private const MEDIA_TYPES = ['image', 'audio', 'video', 'document', 'sticker'];

    public function __construct(private WhatsAppClient $client) {}

    /** Any phone format -> WhatsApp id. Bangladeshi 01XXXXXXXXX becomes 8801XXXXXXXXX. */
    public static function waId(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone);
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (str_starts_with($d, '0')) {
            $d = '880'.substr($d, 1);
        }
        if (! preg_match('/^\d{8,15}$/', $d)) {
            throw ValidationException::withMessages(['waId' => 'Invalid WhatsApp number.']);
        }

        return $d;
    }

    public static function isValidBdMobile(string $waId): bool
    {
        return (bool) preg_match('/^8801[3-9]\d{8}$/', $waId);
    }

    /** Creates the conversation if needed and links it to a saved business with the same number. */
    public function conversation(string $waId, ?string $name = null): WaConversation
    {
        $c = WaConversation::firstOrCreate(['wa_id' => $waId], ['name' => $name]);
        $changes = [];
        if ($name && $c->name !== $name) {
            $changes['name'] = $name;
        }
        if (! $c->business_id && ($b = Business::findByPhone($waId))) {
            $changes['business_id'] = $b->id;
        }
        if ($changes) {
            $c->update($changes);
        }

        return $c;
    }

    /** The conversation as the inbox page shows it. */
    public static function present(WaConversation $c): array
    {
        $c->loadMissing('business:id,name');

        return [
            'wa_id' => $c->wa_id, 'name' => $c->name, 'business_id' => $c->business_id, 'business_name' => $c->business?->name,
            'last_message_at' => $c->last_message_at, 'last_preview' => $c->last_preview, 'last_inbound_at' => $c->last_inbound_at,
            'unread' => $c->unread, 'window_open' => $c->windowOpen(), 'call_permission' => $c->call_permission,
        ];
    }

    /** Stores a message and updates the conversation's preview, unread count and 24-hour window. */
    public function addMessage(array $attrs): WaChatMessage
    {
        return DB::transaction(function () use ($attrs) {
            $m = WaChatMessage::create($attrs);
            $m->refresh();
            $in = $m->direction === 'in';
            $prefix = $in ? '' : ($m->direction === 'out' ? 'You: ' : '');
            WaConversation::where('wa_id', $m->wa_id)->update([
                'last_message_at' => $m->created_at,
                'last_preview' => mb_substr($prefix.($m->body ?: "[{$m->type}]"), 0, 120),
                'unread' => DB::raw('unread + '.($in ? 1 : 0)),
                ...($in ? ['last_inbound_at' => $m->created_at] : []),
            ]);

            return $m->load('user:id,username');
        });
    }

    /* ---------- incoming (webhook) ---------- */

    /** @return array{conversation: WaConversation, message: WaChatMessage}|null null for a repeated delivery */
    public function recordIncoming(array $msg, ?array $contact): ?array
    {
        if (empty($msg['id']) || WaChatMessage::where('wa_message_id', $msg['id'])->exists()) {
            return null; // Meta retries webhooks
        }
        $waId = (string) $msg['from'];
        $conv = $this->conversation($waId, $contact['profile']['name'] ?? null);
        $type = $msg['type'] ?? 'unknown';
        $media = in_array($type, self::MEDIA_TYPES, true) ? ($msg[$type] ?? null) : null;
        $reply = $type === 'interactive' && ($msg['interactive']['type'] ?? '') === 'call_permission_reply' ? $msg['interactive']['call_permission_reply'] : null;
        if ($reply) {
            $conv->update([
                'call_permission' => ($reply['response'] ?? '') === 'accept' ? (! empty($reply['is_permanent']) ? 'permanent' : 'temporary') : 'no_permission',
                'call_permission_expires' => isset($reply['expiration_timestamp']) ? (int) $reply['expiration_timestamp'] : null,
            ]);
        }
        $message = $this->addMessage([
            'wa_id' => $waId, 'direction' => 'in', 'type' => $reply ? 'call_permission_reply' : $type,
            'body' => mb_substr(self::describe($msg), 0, 4000), 'media_id' => $media['id'] ?? null, 'media_mime' => $media['mime_type'] ?? null,
            'wa_message_id' => $msg['id'], 'status' => 'received',
            'created_at' => isset($msg['timestamp']) ? Carbon::createFromTimestamp((int) $msg['timestamp']) : now(),
        ]);

        return ['conversation' => $conv->fresh(), 'message' => $message];
    }

    /** Text shown for any incoming message type. */
    public static function describe(array $msg): string
    {
        $type = $msg['type'] ?? '';

        return match ($type) {
            'text' => $msg['text']['body'] ?? '',
            'button' => $msg['button']['text'] ?? '[button]',
            'interactive' => match ($msg['interactive']['type'] ?? '') {
                'call_permission_reply' => ($msg['interactive']['call_permission_reply']['response'] ?? '') === 'accept' ? 'Allowed WhatsApp calls' : 'Declined WhatsApp calls',
                default => $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? '[interactive]',
            },
            'location' => trim('Location: '.($msg['location']['name'] ?? '').' '.($msg['location']['latitude'] ?? '').','.($msg['location']['longitude'] ?? '')),
            'reaction' => 'Reacted '.($msg['reaction']['emoji'] ?? ''),
            'contacts' => trim('[contact] '.($msg['contacts'][0]['name']['formatted_name'] ?? '')),
            default => in_array($type, self::MEDIA_TYPES, true) ? ($msg[$type]['caption'] ?? $msg[$type]['filename'] ?? '') : "[{$type}]",
        };
    }

    /** Delivery status of a message we sent. Statuses can arrive out of order: never go from "read" back to "delivered". */
    public function applyStatus(array $status): ?WaChatMessage
    {
        $m = WaChatMessage::where('wa_message_id', $status['id'] ?? '')->first();
        $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];
        if (! $m || ($rank[$status['status'] ?? ''] ?? 0) <= ($rank[$m->status] ?? 0)) {
            return null;
        }
        $err = $status['errors'][0] ?? null;
        $m->update(['status' => $status['status'], 'error' => $err ? trim(($err['code'] ?? '').' '.($err['title'] ?? $err['message'] ?? '')) : $m->error]);

        return $m;
    }

    /* ---------- outgoing (agents) ---------- */

    public function sendText(User $user, string $waId, string $text): WaChatMessage
    {
        $conv = $this->conversation($waId);
        if (! $conv->windowOpen()) {
            throw new WhatsAppException('The 24-hour window is closed: the customer has not written in the last 24 hours. Send an approved template instead.');
        }
        $wamid = $this->client->sendText($waId, $text);

        return $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => 'text', 'body' => $text, 'wa_message_id' => $wamid,
            'status' => 'sent', 'user_id' => $user->id, 'crm_message_id' => $this->logToCrm($conv, $text, $user, $wamid)]);
    }

    public function sendTemplate(User $user, string $waId, string $name, string $language, array $params, ?string $preview): WaChatMessage
    {
        $conv = $this->conversation($waId);
        $values = array_map(fn ($p) => mb_substr(trim(preg_replace('/\s*[\n\t]+\s*|\s{4,}/u', ' ', (string) $p)), 0, 1000), $params);
        $wamid = $this->client->sendTemplate($waId, $name, $language, $values);
        $body = mb_substr($preview ?: "[Template {$name}] ".implode(' | ', $values), 0, 4000);

        return $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => 'template', 'body' => $body, 'wa_message_id' => $wamid,
            'status' => 'sent', 'user_id' => $user->id, 'crm_message_id' => $this->logToCrm($conv, $body, $user, $wamid)]);
    }

    /** Keeps the CRM message log in step when the number belongs to a saved business. */
    private function logToCrm(WaConversation $conv, string $body, User $user, ?string $wamid): ?int
    {
        if (! $conv->business_id) {
            return null;
        }

        return Message::create(['business_id' => $conv->business_id, 'channel' => 'whatsapp', 'body' => mb_substr($body, 0, 4000),
            'status' => 'sent', 'sent_at' => now(), 'user_id' => $user->id, 'wa_message_id' => $wamid])->id;
    }
}
