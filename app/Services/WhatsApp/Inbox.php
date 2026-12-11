<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\AdSource;
use App\Models\Business;
use App\Models\Message;
use App\Models\User;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use App\Support\AppSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

/**
 * The WhatsApp inbox: one conversation per customer number (wa_id = international digits, 8801712345678),
 * every message in and out, fed by the webhook and by agents sending through the API.
 */
class Inbox
{
    private const MEDIA_TYPES = ['image', 'audio', 'video', 'document', 'sticker'];

    private const TEXT_TYPES = ['text', 'template', 'button', 'interactive'];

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
        $c->loadMissing('business:id,name', 'project:id,name', 'adSource:id,headline');
        if ($c->exists && $c->notes_count === null) {
            $c->loadCount('notes'); // the list counts them in its own query
        }

        return [
            'wa_id' => $c->wa_id, 'name' => $c->name, 'business_id' => $c->business_id, 'business_name' => $c->business?->name,
            'last_message_at' => $c->last_message_at, 'last_preview' => $c->last_preview, 'last_inbound_at' => $c->last_inbound_at,
            'unread' => $c->unread, 'lead_status' => $c->lead_status, 'notes_count' => (int) $c->notes_count, 'window_open' => $c->windowOpen(), 'can_send' => $c->canSendFreeForm(), 'call_permission' => $c->call_permission,
            'project_id' => $c->project_id, 'project_name' => $c->project?->name, 'category' => $c->category, 'source' => $c->source, 'tag_manual' => (bool) $c->tag_manual, 'ai_business' => $c->ai_business, 'ad_headline' => $c->adSource?->headline,
            'meta_pricing' => $c->meta_pricing, 'entry_denied' => $c->entry_denied_at !== null && $c->entry_denied_at->gte($c->ad_entry_at),
            'entry_window_open' => $c->entryWindowOpen(), 'entry_window_until' => $c->entryWindowOpen() ? $c->entry_window_until : null,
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

            if ($m->direction === 'out') {
                $this->openEntryWindow($m->wa_id);
            }

            return $m->load('user:id,username', 'replyTo');
        });
    }

    /**
     * Meta's free entry point window: the customer came from a Click-to-WhatsApp ad and we replied within the 24 hours
     * after their message. It runs for 7 days from the time the ad message arrived; while it is open Meta charges nothing for templates.
     * Every ad click answered in time starts its own 7 days, also while an earlier window is still open.
     */
    private function openEntryWindow(string $waId): void
    {
        if (! AppSettings::freeEntryWindow()) {
            return;
        }
        $c = WaConversation::find($waId);
        if (! $c || ! $c->ad_entry_at || $c->ad_entry_at->lt(now()->subDay()) || $c->entry_denied_at?->gte($c->ad_entry_at)) {
            return;
        }
        $until = $c->ad_entry_at->copy()->addDays(7);
        if ($c->entry_window_until?->gte($until)) {
            return; // never shorten a window
        }
        $c->update(['entry_window_until' => $until]);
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
        $this->applyReferral($conv, $msg['referral'] ?? null, isset($msg['timestamp']) ? Carbon::createFromTimestamp((int) $msg['timestamp']) : now());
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
            // "context": the customer replied to a message of this chat, or forwarded one to us.
            'reply_to_id' => isset($msg['context']['id']) ? WaChatMessage::where('wa_id', $waId)->where('wa_message_id', $msg['context']['id'])->value('id') : null,
            'forwarded' => ! empty($msg['context']['forwarded']) || ! empty($msg['context']['frequently_forwarded']),
            'created_at' => isset($msg['timestamp']) ? Carbon::createFromTimestamp((int) $msg['timestamp']) : now(),
        ]);

        ChatMedia::queue($message);

        return ['conversation' => $conv->fresh(), 'message' => $message];
    }

    /**
     * A customer who tapped a Click-to-WhatsApp ad arrives with the ad's id. Remember the ad (so an admin can map it to
     * a project + category once) and put the conversation into that project/category when the ad is already mapped.
     */
    private function applyReferral(WaConversation $conv, ?array $ref, Carbon $at): void
    {
        if (! $ref || empty($ref['source_id'])) {
            return;
        }
        $src = AdSource::firstOrCreate(['source_id' => (string) $ref['source_id']], [
            'source_type' => $ref['source_type'] ?? null, 'headline' => mb_substr((string) ($ref['headline'] ?? ''), 0, 200) ?: null,
            'source_url' => $ref['source_url'] ?? null,
        ]);
        // A tag an agent set by hand is never overridden by an ad.
        $auto = $conv->tag_manual ? [] : ['source' => 'ad'] + ($src->project_id ? ['project_id' => $src->project_id] : []) + ($src->category ? ['category' => $src->category] : []);
        $conv->update(['ad_source_id' => $src->id, 'ad_entry_at' => $at] + $auto);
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
        if (! $m) {
            return null;
        }
        // Read before the rank check: Meta puts the price on the "sent" status too, which we already have.
        $priced = $this->applyPricing($m, $status['pricing']['type'] ?? null);
        if (($rank[$status['status'] ?? ''] ?? 0) <= ($rank[$m->status] ?? 0)) {
            return $priced ? $m : null;
        }
        $err = $status['errors'][0] ?? null;
        $m->update(['status' => $status['status'], 'error' => $err ? trim(($err['code'] ?? '').' '.($err['title'] ?? $err['message'] ?? '')) : $m->error]);

        return $m;
    }

    /**
     * Meta's word on what a message of ours costs. Webhooks do not say which phone the customer uses, so this is how we
     * learn whether the ad window was really given: a charged ("regular") message after the ad click closes it.
     */
    private function applyPricing(WaChatMessage $m, ?string $type): bool
    {
        if (! $type || $m->pricing_type === $type) {
            return false;
        }
        $m->update(['pricing_type' => $type]);
        if (! $c = WaConversation::find($m->wa_id)) {
            return true;
        }
        $changes = [];
        if (! $c->meta_pricing_at || $m->created_at->gte($c->meta_pricing_at)) { // statuses can arrive out of order
            $changes = ['meta_pricing' => $type, 'meta_pricing_at' => $m->created_at];
        }
        if ($c->ad_entry_at && $m->created_at->gte($c->ad_entry_at)) {
            if ($type === 'regular') {
                $changes += ['entry_denied_at' => $m->created_at, 'entry_window_until' => null];
            } elseif ($type === 'free_entry_point') {
                $changes += ['entry_denied_at' => null];
            }
        }
        if ($changes) {
            $c->update($changes);
        }

        return true;
    }

    /* ---------- outgoing (agents) ---------- */

    /** A customer marked "Not interested" gets no message or call unless the sender is an admin or has the permission for it. */
    public static function blockedAsNotInterested(?User $user, ?WaConversation $conv): bool
    {
        return $conv?->lead_status === 'not_interested' && ! $user?->hasPermission('inbox.not_interested');
    }

    public function ensureNotBlocked(User $user, WaConversation $conv): void
    {
        abort_if(self::blockedAsNotInterested($user, $conv), 403, 'This customer is marked "Not interested": you do not have permission to message or call them. Ask an admin.');
    }

    public function sendText(User $user, string $waId, string $text, ?WaChatMessage $replyTo = null): WaChatMessage
    {
        $conv = $this->conversation($waId);
        $this->ensureNotBlocked($user, $conv);
        if (! $conv->canSendFreeForm()) {
            throw new WhatsAppException('The 24-hour window is closed: the customer has not written in the last 24 hours. Send an approved template instead.');
        }
        $wamid = $this->client->sendText($waId, $text, $replyTo?->wa_message_id);

        return $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => 'text', 'body' => $text, 'wa_message_id' => $wamid, 'reply_to_id' => $replyTo?->id,
            'status' => 'sent', 'user_id' => $user->id, 'crm_message_id' => $this->logToCrm($conv, $text, $user, $wamid)]);
    }

    /** A reply written by the AI: no agent, so it is not logged to the CRM under a user, and only in the 24-hour window. */
    public function sendAiText(string $waId, string $text): WaChatMessage
    {
        if (! $this->conversation($waId)->windowOpen()) {
            throw new WhatsAppException('The 24-hour window is closed: the AI only replies while it is open.');
        }
        $wamid = $this->client->sendText($waId, $text);

        return $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => 'text', 'body' => $text, 'wa_message_id' => $wamid,
            'status' => 'sent', 'ai' => true]);
    }

    /** Meta's limits per kind: image 5 MB, video / audio 16 MB, document 100 MB (this app caps every upload at 16 MB). */
    private const SEND_LIMITS = ['image' => 5, 'video' => 16, 'audio' => 16, 'document' => 16];

    /** Sends a photo, video, voice/audio file or document (with an optional caption) while normal messages are allowed. */
    public function sendFile(User $user, string $waId, UploadedFile $file, ?string $caption, bool $voice = false, ?WaChatMessage $replyTo = null): WaChatMessage
    {
        $conv = $this->conversation($waId);
        $this->ensureNotBlocked($user, $conv);
        if (! $conv->canSendFreeForm()) {
            throw new WhatsAppException('The 24-hour window is closed: files can only be sent while the customer has written in the last 24 hours.');
        }
        $path = $file->getRealPath();
        $temp = null;
        if ($voice) { // recorded in the browser (webm / mp4): WhatsApp only plays OGG-Opus as a voice message
            $path = $temp = $this->toOggOpus($path);
            $mime = 'audio/ogg';
        } else {
            $mime = strtolower(strtok((string) $file->getMimeType(), ';') ?: 'application/octet-stream');
        }
        $type = match (true) {
            in_array($mime, ['image/jpeg', 'image/png'], true) => 'image',
            in_array($mime, ['video/mp4', 'video/3gpp'], true) => 'video',
            in_array($mime, ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg'], true) => 'audio',
            str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') => throw new WhatsAppException(
                "WhatsApp does not accept this kind of file ({$mime}). Photos: JPG or PNG. Video: MP4. Audio: MP3, AAC, AMR, OGG, M4A."),
            default => 'document',
        };
        if ($file->getSize() > self::SEND_LIMITS[$type] * 1048576) {
            throw new WhatsAppException(ucfirst($type).' files can be at most '.self::SEND_LIMITS[$type].' MB.');
        }
        $name = $voice ? 'voice-'.now()->format('Ymd-His').'.ogg' : mb_substr(preg_replace('/[\r\n\/\\\\]+/', '_', $file->getClientOriginalName() ?: 'file'), 0, 200);
        $caption = $type === 'audio' ? null : mb_substr(trim((string) $caption), 0, 1024);
        try {
            $mediaId = $this->client->uploadMedia($path, $mime, $name);
        } finally {
            $temp && @unlink($temp);
        }
        $wamid = $this->client->sendMedia($waId, $type, $mediaId, $caption, $name, $replyTo?->wa_message_id);
        $body = $caption ?: ($type === 'document' ? $name : null);

        $message = $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => $type, 'body' => $body, 'media_id' => $mediaId, 'media_mime' => $mime,
            'wa_message_id' => $wamid, 'status' => 'sent', 'user_id' => $user->id, 'reply_to_id' => $replyTo?->id,
            'crm_message_id' => $this->logToCrm($conv, '['.$type.'] '.($body ?? ''), $user, $wamid)]);
        ChatMedia::queue($message);

        return $message;
    }

    /**
     * Sends a message of one chat to another customer. The Cloud API has no "forward", so the text or the file is sent
     * again as our own message, while the receiving customer can get normal messages.
     */
    public function forward(User $user, WaChatMessage $source, string $waId): WaChatMessage
    {
        $conv = $this->conversation($waId);
        $this->ensureNotBlocked($user, $conv);
        if (! $conv->canSendFreeForm()) {
            throw new WhatsAppException('The 24-hour window of that chat is closed: you can only forward to a customer who has written in the last 24 hours.');
        }
        $body = (string) $source->body;

        if (! $source->media_id) {
            if (! in_array($source->type, self::TEXT_TYPES, true) || $body === '') {
                throw new WhatsAppException('This kind of message cannot be forwarded.');
            }
            $type = 'text';
            $mediaId = $mime = null;
            $wamid = $this->client->sendText($waId, $body);
        } else {
            $type = $source->type;
            ['body' => $bytes, 'mime' => $mime] = app(ChatMedia::class)->fetch($source);
            $mime = strtolower(trim(explode(';', $mime)[0]));
            $name = ChatMedia::filename($source, $mime);
            $body = $type === 'document' && $body === $name ? '' : $body; // the body of a document without a caption is its file name
            $temp = tempnam(sys_get_temp_dir(), 'forward');
            try {
                file_put_contents($temp, $bytes);
                $mediaId = $this->client->uploadMedia($temp, $mime, $name);
            } finally {
                @unlink($temp);
            }
            $wamid = $this->client->sendMedia($waId, $type, $mediaId, $body, $name);
            $body = $body !== '' ? $body : ($type === 'document' ? $name : null);
        }

        $message = $this->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => $type, 'body' => $body, 'media_id' => $mediaId, 'media_mime' => $mime,
            'wa_message_id' => $wamid, 'status' => 'sent', 'user_id' => $user->id, 'forwarded' => true,
            'crm_message_id' => $this->logToCrm($conv, $type === 'text' ? $body : '['.$type.'] '.($body ?? ''), $user, $wamid)]);
        ChatMedia::queue($message);

        return $message;
    }

    /** Converts a browser recording to OGG-Opus with ffmpeg; returns the path of the new temp file. */
    private function toOggOpus(string $in): string
    {
        $out = tempnam(sys_get_temp_dir(), 'voice').'.ogg';
        $r = Process::timeout(60)->run(['ffmpeg', '-y', '-i', $in, '-vn', '-map_metadata', '-1', '-c:a', 'libopus', '-application', 'voip', '-b:a', '32k', '-ar', '48000', '-ac', '1', '-f', 'ogg', $out]);
        if ($r->failed() || ! is_file($out) || filesize($out) < 100) {
            @unlink($out);
            throw new WhatsAppException('Could not convert the voice recording (is ffmpeg installed on the server?).');
        }

        return $out;
    }

    /** Removes a message from this CRM inbox only: WhatsApp has no way to take it back from the customer's phone. */
    public function deleteMessage(WaChatMessage $m): void
    {
        DB::transaction(function () use ($m) {
            $m->delete();
            $last = WaChatMessage::where('wa_id', $m->wa_id)->orderByDesc('id')->first();
            WaConversation::where('wa_id', $m->wa_id)->update(['last_preview' => $last
                ? mb_substr(($last->direction === 'out' ? 'You: ' : '').($last->body ?: "[{$last->type}]"), 0, 120) : null]);
        });
    }

    public function sendTemplate(User $user, string $waId, string $name, string $language, array $params, ?string $preview): WaChatMessage
    {
        $conv = $this->conversation($waId);
        $this->ensureNotBlocked($user, $conv);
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
