<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Jobs\ExpireCall;
use App\Jobs\FinishRecording;
use App\Models\User;
use App\Models\WaCall;
use App\Models\WaConversation;
use App\Services\Push;
use App\Support\Audit;
use App\Support\Realtime;
use Illuminate\Support\Facades\Cache;

/**
 * WhatsApp Cloud API voice calls. The agent's browser/app is the WebRTC endpoint; this server only relays
 * signalling, audio flows directly between the agent's device and Meta.
 *
 *  Incoming: webhook "connect" with the customer's SDP offer -> every agent with calls.receive rings (realtime +
 *    push) -> the first to answer sends its SDP answer -> pre_accept + accept.
 *  Outgoing: the agent's browser makes an SDP offer -> "connect" -> Meta sends the SDP answer by webhook ->
 *    relayed to that agent. Needs the customer's call permission.
 *
 * State lives in wa_calls. "First answer wins" is one atomic UPDATE ... WHERE status = 'ringing'.
 */
class Calls
{
    public function __construct(private WhatsAppClient $wa, private Inbox $inbox) {}

    /* ---------- webhook events (handled immediately, not queued) ---------- */

    public function onCallWebhook(array $call, array $value): void
    {
        $sdpType = $call['session']['sdp_type'] ?? null;
        match (true) {
            ($call['event'] ?? '') === 'connect' && $sdpType === 'offer' => $this->onIncoming($call, $value),
            ($call['event'] ?? '') === 'connect' && $sdpType === 'answer' => $this->onRemoteAnswer($call),
            ($call['event'] ?? '') === 'terminate' => $this->onTerminate($call, $value),
            default => null,
        };
    }

    private function onIncoming(array $call, array $value): void
    {
        $id = $call['id'];
        if (WaCall::where('wa_call_id', $id)->exists()) {
            return; // webhook retry
        }
        $waId = (string) $call['from'];
        $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', $waId);
        $conv = $this->inbox->conversation($waId, $contact['profile']['name'] ?? null);
        WaCall::create(['wa_call_id' => $id, 'direction' => 'in', 'wa_id' => $waId, 'status' => 'ringing', 'offer_sdp' => $call['session']['sdp']]);
        ExpireCall::dispatch($id)->delay(now()->addSeconds(config('whatsapp.ring_seconds')));

        $who = $this->displayName($conv);
        Realtime::send('calls', 'call.incoming', ['callId' => $id, 'waId' => $waId, 'name' => $who, 'businessId' => $conv->business_id]);
        Push::notify($this->receivers(), ['title' => 'Incoming WhatsApp call', 'body' => $who, 'url' => "/inbox?wa={$waId}&call=".urlencode($id),
            'tag' => "call-{$id}", 'data' => ['kind' => 'call', 'callId' => $id, 'waId' => $waId, 'name' => $who], 'urgent' => true, 'ttl' => 45]);
        Audit::log('call.incoming', ['wa', $waId], ['callId' => $id], asSystem: true);
    }

    /** Business-initiated call: Meta's SDP answer for the agent's browser. */
    private function onRemoteAnswer(array $call): void
    {
        $id = $call['id'];
        $sdp = $call['session']['sdp'];
        // Our POST /calls may not have returned yet: keep the answer for start() and use the opaque user id.
        Cache::put("call-answer:{$id}", $sdp, 120);
        $userId = WaCall::where('wa_call_id', $id)->value('user_id')
            ?? (preg_match('/^u:(\d+)$/', $call['biz_opaque_callback_data'] ?? '', $m) ? (int) $m[1] : null);
        if ($userId) {
            Realtime::toUser($userId, 'call.remote-sdp', ['callId' => $id, 'sdp' => $sdp]);
        }
    }

    /** Call status webhooks (business-initiated calls only): RINGING / ACCEPTED / REJECTED. */
    public function onCallStatus(array $status): void
    {
        $id = $status['id'] ?? '';
        $s = strtolower($status['status'] ?? '');
        $call = WaCall::where('wa_call_id', $id)->first();
        if (! $call || $call->ended_at) {
            return;
        }
        if ($s === 'accepted') {
            $call->update(['status' => 'accepted', 'answered_at' => now()]);
        } elseif ($s === 'rejected') {
            $call->update(['status' => 'rejected']);
        }
        if ($call->user_id) {
            Realtime::toUser($call->user_id, 'call.status', ['callId' => $id, 'status' => $s]);
        }
    }

    private function onTerminate(array $call, array $value): void
    {
        $row = WaCall::where('wa_call_id', $call['id'])->first();
        if (! $row) {
            return;
        }
        if ($row->ended_at) { // already closed by our own hang-up: keep Meta's exact duration
            if (isset($call['duration'])) {
                $row->update(['duration' => (int) $call['duration']]);
            }

            return;
        }
        $err = $value['errors'][0] ?? null;
        $status = match (true) {
            strtoupper($call['status'] ?? '') === 'FAILED' => 'failed',
            ! empty($call['duration']) || $row->status === 'accepted' => 'completed',
            $row->direction === 'in' => 'missed',
            $row->status === 'rejected' => 'rejected',
            default => 'no_answer',
        };
        $this->finish($row, $status, isset($call['duration']) ? (int) $call['duration'] : null, $err ? trim(($err['code'] ?? '').' '.($err['message'] ?? '')) : null);
    }

    /** Marks a call as over (once), tells every page, and writes a line into the chat. */
    public function finish(WaCall $call, string $status, ?int $duration = null, ?string $reason = null): void
    {
        $closed = WaCall::whereKey($call->id)->whereNull('ended_at')
            ->update(['status' => $status, 'ended_at' => now(), 'duration' => $duration, 'end_reason' => $reason]);
        if (! $closed) {
            return; // someone else closed it first
        }
        $call->refresh()->load('user:id,username');
        // The device sends "finished" itself; this is the safety net when the call ends from Meta's side.
        if ($call->recording_status === 'recording') {
            FinishRecording::dispatch($call->id)->delay(now()->addSeconds(60));
        }
        $channels = ['calls', ...($call->user_id ? ["App.Models.User.{$call->user_id}"] : [])];
        Realtime::send($channels, 'call.ended', ['callId' => $call->wa_call_id, 'status' => $status]);

        $label = match ($status) {
            'completed' => ($call->direction === 'in' ? 'Incoming' : 'Outgoing').' call'.($duration ? sprintf(' %d:%02d', intdiv($duration, 60), $duration % 60) : '')
                .($call->user ? " ({$call->user->username})" : ''),
            'missed' => 'Missed call', 'rejected' => 'Call declined', 'no_answer' => 'Call not answered',
            'failed' => 'Call failed'.($reason ? ": {$reason}" : ''),
            default => "Call {$status}",
        };
        $this->inbox->conversation($call->wa_id);
        $line = $this->inbox->addMessage(['wa_id' => $call->wa_id, 'direction' => 'system', 'type' => 'call', 'body' => $label, 'user_id' => $call->user_id]);
        Realtime::send('inbox', 'wa.message', ['waId' => $call->wa_id, 'message' => $line]);

        if ($call->direction === 'in') {
            $conv = WaConversation::find($call->wa_id);
            Push::notify($this->receivers(), ['title' => $status === 'missed' ? 'Missed WhatsApp call' : 'Call ended', 'body' => $conv ? $this->displayName($conv) : '+'.$call->wa_id,
                'url' => "/inbox?wa={$call->wa_id}", 'tag' => "call-{$call->wa_call_id}", 'data' => ['kind' => 'call-ended', 'callId' => $call->wa_call_id, 'status' => $status], 'urgent' => true,
                'ttl' => $status === 'missed' ? 3600 : 30]);
        }
        Audit::log('call.ended', ['wa', $call->wa_id], ['callId' => $call->wa_call_id, 'status' => $status, 'duration' => $duration, 'reason' => $reason], asSystem: true);
    }

    /* ---------- agent actions ---------- */

    /** The customer's offer, so the answering device can build its SDP answer. */
    public function offerFor(string $callId): array
    {
        $call = WaCall::where('wa_call_id', $callId)->where('direction', 'in')->where('status', 'ringing')->first();
        if (! $call) {
            throw new WhatsAppException('This call is no longer ringing.');
        }
        $conv = WaConversation::find($call->wa_id);

        return ['callId' => $callId, 'waId' => $call->wa_id, 'sdp' => $call->offer_sdp, 'name' => $conv ? $this->displayName($conv) : '+'.$call->wa_id];
    }

    /**
     * Step 1 of answering: take the call (first to get here wins, one atomic UPDATE) and get the customer's offer.
     * Everyone else stops ringing at once and sees who took it, so a second agent who tapped Answer a moment later
     * finds out in milliseconds instead of after setting up the microphone.
     */
    public function claim(User $user, string $callId): array
    {
        $claimed = WaCall::where('wa_call_id', $callId)->where('direction', 'in')->where('status', 'ringing')
            ->update(['status' => 'connecting', 'user_id' => $user->id]);
        if (! $claimed) {
            $call = WaCall::with('user:id,username')->where('wa_call_id', $callId)->first();
            $by = $call?->user_id && $call->user_id !== $user->id ? $call->user?->username : null;
            throw new WhatsAppException($by ? "Answered by {$by}." : 'This call is no longer ringing.');
        }
        $call = WaCall::where('wa_call_id', $callId)->first();
        $conv = WaConversation::find($call->wa_id);
        $who = $conv ? $this->displayName($conv) : '+'.$call->wa_id;
        // Everyone else stops ringing and sees who took it; a locked phone's notification is replaced too.
        Realtime::send('calls', 'call.claimed', ['callId' => $callId, 'by' => $user->username, 'userId' => $user->id, 'name' => $who]);
        Push::notify(array_diff($this->receivers(), [$user->id]), ['title' => "Answered by {$user->username}", 'body' => $who,
            'url' => "/inbox?wa={$call->wa_id}", 'tag' => "call-{$callId}", 'data' => ['kind' => 'call-claimed', 'callId' => $callId, 'by' => $user->username], 'urgent' => true, 'ttl' => 60]);

        return ['callId' => $callId, 'waId' => $call->wa_id, 'sdp' => $call->offer_sdp, 'name' => $who];
    }

    /** The claiming agent could not take the call after all (e.g. no microphone): it rings for everyone again. */
    public function release(User $user, string $callId): void
    {
        $released = WaCall::where('wa_call_id', $callId)->where('direction', 'in')->where('status', 'connecting')
            ->where('user_id', $user->id)->whereNull('answered_at')->update(['status' => 'ringing', 'user_id' => null]);
        if (! $released) {
            return;
        }
        $call = WaCall::where('wa_call_id', $callId)->first();
        if ($call->created_at->lt(now()->subSeconds(config('whatsapp.ring_seconds')))) {
            $this->finish($call, 'missed', reason: 'Not answered (timeout)');

            return;
        }
        $conv = WaConversation::find($call->wa_id);
        $who = $conv ? $this->displayName($conv) : '+'.$call->wa_id;
        Realtime::send('calls', 'call.incoming', ['callId' => $callId, 'waId' => $call->wa_id, 'name' => $who, 'businessId' => $conv?->business_id]);
        Push::notify(array_diff($this->receivers(), [$user->id]), ['title' => 'Incoming WhatsApp call', 'body' => $who, 'url' => "/inbox?wa={$call->wa_id}&call=".urlencode($callId),
            'tag' => "call-{$callId}", 'data' => ['kind' => 'call', 'callId' => $callId, 'waId' => $call->wa_id, 'name' => $who], 'urgent' => true, 'ttl' => 30]);
    }

    /** Step 2: the claiming agent's SDP answer. Only the agent who claimed the call can complete it. */
    public function answer(User $user, string $callId, string $sdp): void
    {
        if (! str_starts_with($sdp, 'v=0')) {
            throw new WhatsAppException('Invalid SDP answer.');
        }
        $call = WaCall::where('wa_call_id', $callId)->where('direction', 'in')->first();
        if ($call && $call->status === 'ringing') { // a client that skipped the separate claim step
            $this->claim($user, $callId);
            $call->refresh();
        }
        if (! $call || $call->ended_at || $call->status !== 'connecting' || $call->user_id !== $user->id) {
            throw new WhatsAppException($call && $call->user_id && $call->user_id !== $user->id
                ? 'Someone else already answered this call.' : 'This call is no longer ringing.');
        }
        try {
            $this->action($callId, 'pre_accept', $sdp);
            $this->action($callId, 'accept', $sdp); // must be the same SDP as pre_accept
        } catch (WhatsAppException $e) {
            $this->finish($call, 'failed', reason: $e->getMessage());
            throw $e;
        }
        $call->update(['status' => 'accepted', 'answered_at' => now()]);
        Audit::log('call.answer', ['wa', $call->wa_id], ['callId' => $callId]);
    }

    public function reject(User $user, string $callId): void
    {
        $claimed = WaCall::where('wa_call_id', $callId)->where('direction', 'in')->where('status', 'ringing')
            ->update(['status' => 'connecting', 'user_id' => $user->id]);
        if (! $claimed) {
            throw new WhatsAppException('This call is no longer ringing.');
        }
        $call = WaCall::where('wa_call_id', $callId)->first();
        rescue(fn () => $this->action($callId, 'reject'), report: false);
        $this->finish($call, 'rejected', reason: "Rejected by {$user->username}");
        Audit::log('call.reject', ['wa', $call->wa_id], ['callId' => $callId]);
    }

    public function hangup(User $user, string $callId): void
    {
        $call = WaCall::where('wa_call_id', $callId)->first();
        if (! $call) {
            throw new WhatsAppException('Call not found.');
        }
        // Only the agent on the call (a colleague who lost the race to answer must never end it, admin or not).
        if ($call->user_id !== $user->id) {
            abort(403, 'Only the agent on this call can end it.');
        }
        rescue(fn () => $this->action($callId, 'terminate'), report: false); // always tell Meta (billing)
        if (! $call->ended_at) {
            // Meta also sends a terminate webhook with the exact duration; close now so the page updates at once.
            $secs = $call->status === 'accepted' && $call->answered_at ? (int) $call->answered_at->diffInSeconds(now()) : null;
            $status = $call->status === 'accepted' ? 'completed' : ($call->direction === 'out' ? 'no_answer' : 'missed');
            $this->finish($call, $status, $secs, "Ended by {$user->username}");
        }
        Audit::log('call.hangup', ['wa', $call->wa_id], ['callId' => $callId]);
    }

    public function start(User $user, string $waId, string $sdp): string
    {
        if (! str_starts_with($sdp, 'v=0')) {
            throw new WhatsAppException('Invalid SDP offer.');
        }
        if (WaCall::where('user_id', $user->id)->whereNull('ended_at')->whereIn('status', ['ringing', 'connecting', 'accepted'])
            ->where('created_at', '>', now()->subHours(3))->exists()) {
            throw new WhatsAppException('You are already on a call.');
        }
        $this->inbox->ensureNotBlocked($user, $this->inbox->conversation($waId));
        $perm = $this->permission($waId);
        if (! $perm['canCall']) {
            abort(response()->json(['message' => 'This customer has not allowed WhatsApp calls from you yet. Ask for call permission first.',
                'needPermission' => true, 'permission' => $perm], 409));
        }
        $res = $this->wa->phone('calls', ['to' => $waId, 'action' => 'connect', 'session' => ['sdp_type' => 'offer', 'sdp' => $sdp],
            'biz_opaque_callback_data' => "u:{$user->id}"]);
        $id = $res['calls'][0]['id'] ?? null;
        if (! $id) {
            throw new WhatsAppException('WhatsApp did not return a call id.');
        }
        $this->inbox->conversation($waId);
        WaCall::firstOrCreate(['wa_call_id' => $id], ['direction' => 'out', 'wa_id' => $waId, 'status' => 'ringing', 'user_id' => $user->id]);
        ExpireCall::dispatch($id)->delay(now()->addSeconds(config('whatsapp.ring_seconds') + 20));
        if ($early = Cache::pull("call-answer:{$id}")) { // Meta answered before our request returned
            Realtime::toUser($user->id, 'call.remote-sdp', ['callId' => $id, 'sdp' => $early]);
        }
        Audit::log('call.start', ['wa', $waId], ['callId' => $id]);

        return $id;
    }

    /* ---------- call permission (business-initiated calls) ---------- */

    /** Asks Meta whether we may call this number now; remembers the answer on the conversation. */
    public function permission(string $waId): array
    {
        $this->inbox->conversation($waId);
        $json = $this->wa->phone('call_permissions?user_wa_id='.urlencode($waId), null, 'GET');
        $p = $json['permission'] ?? [];
        WaConversation::where('wa_id', $waId)->update(['call_permission' => $p['status'] ?? null, 'call_permission_expires' => $p['expiration_time'] ?? $p['expiration'] ?? null]);
        $action = fn ($name) => collect($json['actions'] ?? [])->firstWhere('action_name', $name);

        return [
            'status' => $p['status'] ?? 'no_permission',
            'expiresAt' => $p['expiration_time'] ?? $p['expiration'] ?? null,
            'canCall' => $action('start_call')['can_perform_action'] ?? (($p['status'] ?? 'no_permission') !== 'no_permission'),
            'canRequest' => $action('send_call_permission_request')['can_perform_action'] ?? true,
        ];
    }

    /** Sends the customer a "May we call you?" button (free-form: same rule as a normal message). */
    public function requestPermission(User $user, string $waId, ?string $text = null)
    {
        $conv = $this->inbox->conversation($waId);
        $this->inbox->ensureNotBlocked($user, $conv);
        if (! $conv->canSendFreeForm()) {
            throw new WhatsAppException('The 24-hour window is closed. Use an approved template with a call-permission button instead.');
        }
        $body = mb_substr(trim($text ?: 'May we call you on WhatsApp?'), 0, 1024);
        $res = $this->wa->phone('messages', ['recipient_type' => 'individual', 'to' => $waId, 'type' => 'interactive',
            'interactive' => ['type' => 'call_permission_request', 'action' => ['name' => 'call_permission_request'], 'body' => ['text' => $body]]]);

        return $this->inbox->addMessage(['wa_id' => $waId, 'direction' => 'out', 'type' => 'call_permission_request', 'body' => "Asked for call permission: {$body}",
            'wa_message_id' => $res['messages'][0]['id'] ?? null, 'status' => 'sent', 'user_id' => $user->id]);
    }

    /* ---------- helpers ---------- */

    public function ringing(): array
    {
        return WaCall::where('direction', 'in')->where('status', 'ringing')->where('created_at', '>', now()->subSeconds(config('whatsapp.ring_seconds')))
            ->get()->map(fn ($c) => ['callId' => $c->wa_call_id, 'waId' => $c->wa_id,
                'name' => ($conv = WaConversation::find($c->wa_id)) ? $this->displayName($conv) : '+'.$c->wa_id])->all();
    }

    private function action(string $callId, string $action, ?string $sdp = null): void
    {
        $this->wa->phone('calls', ['call_id' => $callId, 'action' => $action] + ($sdp ? ['session' => ['sdp_type' => 'answer', 'sdp' => $sdp]] : []));
    }

    private function receivers(): array
    {
        return User::all()->filter(fn (User $u) => $u->hasPermission('calls.receive'))->pluck('id')->all();
    }

    private function displayName(WaConversation $c): string
    {
        return $c->business?->name ?? $c->name ?? '+'.$c->wa_id;
    }
}
