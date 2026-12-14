<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use App\Models\WaNote;
use App\Services\WhatsApp\ChatMedia;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\KnowledgeBase;
use App\Services\WhatsApp\WhatsAppClient;
use App\Support\Audit;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** WhatsApp inbox: conversations, messages, sending, received media. */
class InboxController extends Controller
{
    public function __construct(private Inbox $inbox, private WhatsAppClient $wa) {}

    public function page(Request $request): Response
    {
        return Inertia::render('Inbox/Index', [
            'configured' => $this->wa->configured(),
            'open' => $request->query('wa') ? preg_replace('/\D/', '', (string) $request->query('wa')) : null,
            'ad' => preg_match('/^(any|unknown|\d{1,18})$/', (string) $request->query('ad')) ? (string) $request->query('ad') : '', // a link from the ad report
            'users' => User::query()->orderBy('username')->get(['id', 'username']),
            // For ⭐ "teach the AI": the business types of the knowledge file, and the one a chat's category means.
            'aiTypes' => $request->user()->hasPermission('ai.teach') && is_file(config('whatsapp.ai_reply.knowledge_file')) ? KnowledgeBase::load()->labels() : [],
            'categoryAiTypes' => config('crm.category_ai_types'),
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $q = WaConversation::query()->with('business:id,name', 'project:id,name', 'adSource:id,headline')->withCount('notes')->whereNotNull('last_message_at')
            ->orderByDesc('last_message_at')->limit(min(200, $request->integer('limit', 50) ?: 50));
        if ($s = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $digits = preg_replace('/\D/', '', $s);
            $q->where(fn ($w) => $w->where('name', 'ilike', $like)
                ->orWhereHas('business', fn ($b) => $b->where('name', 'ilike', $like))
                ->orWhereHas('messages', fn ($m) => $m->where('body', 'ilike', $like)) // a word or sentence from the chat
                ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('wa_id', 'like', '%'.ltrim(preg_replace('/^880/', '', $digits), '0').'%')));
        }
        $request->validate(['user' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $userId = $request->integer('user') ?: null;
        $from = $request->filled('from') ? Carbon::parse($request->query('from')) : null;
        $to = $request->filled('to') ? Carbon::parse($request->query('to')) : null;
        if ($userId || $from || $to) { // chats with a message in the time range (sent by that staff member, when one is picked)
            $q->whereHas('messages', fn ($m) => $m
                ->when($userId, fn ($m) => $m->where('user_id', $userId))
                ->when($from, fn ($m) => $m->where('created_at', '>=', $from))
                ->when($to, fn ($m) => $m->where('created_at', '<=', $to)));
        }
        if ($p = $request->query('project')) { // a project id, or 'none' for chats without one
            $p === 'none' ? $q->whereNull('project_id') : $q->where('project_id', (int) $p);
        }
        foreach (['category' => 'category', 'status' => 'lead_status'] as $param => $column) { // a key, or 'none' for chats without one
            if (($v = (string) $request->query($param, '')) !== '') {
                $v === 'none' ? $q->whereNull($column) : $q->where($column, $v);
            }
        }
        // 'any' = every ad customer, 'unknown' = marked as one but Meta sent no ad, or an ad's id
        match ($ad = (string) $request->query('ad', '')) {
            '' => null,
            'any' => $q->where(fn ($w) => $w->whereNotNull('ad_source_id')->orWhere('source', 'ad')),
            'unknown' => $q->whereNull('ad_source_id')->where('source', 'ad'),
            default => $q->where('ad_source_id', (int) $ad),
        };
        $total = (clone $q)->limit(null)->toBase()->getCountForPagination();
        if ($before = $request->query('before')) {
            $q->where('last_message_at', '<', $before);
        }

        return response()->json(['conversations' => $q->get()->map(fn ($c) => Inbox::present($c)), 'total' => $total, 'unread' => $this->unreadTotal()]);
    }

    public function unread(): JsonResponse
    {
        return response()->json(['unread' => $this->unreadTotal()]);
    }

    /** One conversation. ?before=<id> = older page, ?after=<id> = only newer messages (polling). */
    public function show(Request $request, string $waId): JsonResponse
    {
        $waId = Inbox::waId($waId);
        $conv = WaConversation::find($waId) ?? new WaConversation(['wa_id' => $waId]);
        $q = WaChatMessage::with('user:id,username', 'replyTo')->where('wa_id', $waId);
        if ($after = $request->integer('after')) {
            // Polling: newer messages, plus the delivery status of recent outgoing ones (for the ticks).
            return response()->json([
                'conversation' => Inbox::present($conv),
                'messages' => $q->where('id', '>', $after)->orderBy('id')->limit(200)->get(),
                'statuses' => WaChatMessage::where('wa_id', $waId)->where('direction', 'out')->orderByDesc('id')->limit(50)
                    ->get(['id', 'status', 'error', 'pricing_type'])->keyBy('id'),
            ]);
        } else {
            $messages = $q->when($request->integer('before'), fn ($w, $b) => $w->where('id', '<', $b))
                ->orderByDesc('id')->limit(50)->get()->reverse()->values();
        }

        return response()->json(['conversation' => Inbox::present($conv), 'messages' => $messages]);
    }

    /**
     * Sets or changes the project, business type and source of a chat by hand: for customers who came from the
     * website, a Facebook page, a phone call..., or to correct what an ad set. Works before the customer has written.
     * From now on ads leave this chat's tag alone.
     */
    public function tag(Request $request, string $waId): JsonResponse
    {
        $d = $request->validate(['project_id' => ['nullable', 'integer', 'exists:projects,id'], 'category' => ['nullable', 'string', Rule::in(array_keys(config('crm.categories')))],
            'source' => ['nullable', 'string', Rule::in(array_keys(config('crm.sources')))]]);
        $conv = $this->inbox->conversation(Inbox::waId($waId));
        $before = $conv->only(['project_id', 'category', 'source']);
        $conv->update(['project_id' => $d['project_id'] ?? null, 'category' => $d['category'] ?? null, 'source' => $d['source'] ?? null, 'tag_manual' => true]);
        Audit::log('wa.tag', ['wa', $conv->wa_id], ['from' => $before, 'to' => $conv->only(['project_id', 'category', 'source'])]);
        $conversation = Inbox::present($conv->fresh());
        Realtime::send('inbox', 'wa.message', ['waId' => $conv->wa_id, 'conversation' => $conversation]);

        return response()->json(['ok' => true, 'conversation' => $conversation]);
    }

    /**
     * For a customer an agent knows came from an ad (Meta sent no ad data, so the app could not tell): opens the free
     * entry window by hand, counted 7 days from the customer's FIRST message. `enabled: false` takes it away again.
     */
    public function entryWindow(Request $request, string $waId): JsonResponse
    {
        $enabled = $request->boolean('enabled', true);
        $conv = $this->inbox->conversation(Inbox::waId($waId));
        if ($enabled) {
            $first = WaChatMessage::where('wa_id', $conv->wa_id)->where('direction', 'in')->orderBy('created_at')->value('created_at');
            abort_unless($first, 422, 'This customer has not written yet.');
            $first = Carbon::parse($first);
            $until = $first->copy()->addDays(7);
            abort_if($until->isPast(), 422, 'The 7 days from their first message ('.$first->format('M j, Y H:i').') are already over.');
            $conv->update(['ad_entry_at' => $first, 'entry_window_until' => $until, 'entry_denied_at' => null] + ($conv->source ? [] : ['source' => 'ad']));
        } else {
            $conv->update(['entry_window_until' => null]);
        }
        Audit::log('wa.entry_window', ['wa', $conv->wa_id], ['enabled' => $enabled, 'until' => $conv->entry_window_until?->toIso8601String()]);
        $conversation = Inbox::present($conv->fresh());
        Realtime::send('inbox', 'wa.message', ['waId' => $conv->wa_id, 'conversation' => $conversation]);

        return response()->json(['ok' => true, 'conversation' => $conversation]);
    }

    /** The team's notes about a number, newest first. */
    public function notes(string $waId): JsonResponse
    {
        return response()->json(['notes' => WaNote::with('user:id,username')->where('wa_id', Inbox::waId($waId))->orderByDesc('id')->get()]);
    }

    public function storeNote(Request $request, string $waId): JsonResponse
    {
        $text = trim($request->validate(['note' => ['required', 'string', 'max:4000']])['note']);
        $conv = $this->inbox->conversation(Inbox::waId($waId));
        $note = WaNote::create(['wa_id' => $conv->wa_id, 'note' => $text, 'user_id' => $request->user()->id]);
        Audit::log('wa.note', ['wa', $conv->wa_id], ['noteId' => $note->id, 'text' => mb_substr($text, 0, 300)]);

        return $this->noteResponse($conv->wa_id, ['note' => $note->refresh()->load('user:id,username')]);
    }

    /** Only the writer of a note, or an admin, can delete it. */
    public function destroyNote(Request $request, WaNote $note): JsonResponse
    {
        abort_unless($note->user_id === $request->user()->id || $request->user()->isAdmin(), 403, 'Only the person who wrote this note (or an admin) can delete it.');
        $note->delete();
        Audit::log('wa.delete_note', ['wa', $note->wa_id], ['noteId' => $note->id, 'text' => mb_substr($note->note, 0, 300)]);

        return $this->noteResponse($note->wa_id);
    }

    /** The chat with its new note count, also pushed to the other agents' screens. */
    private function noteResponse(string $waId, array $extra = []): JsonResponse
    {
        $conversation = Inbox::present(WaConversation::findOrFail($waId));
        Realtime::send('inbox', 'wa.message', ['waId' => $waId, 'conversation' => $conversation]);

        return response()->json(['ok' => true, 'conversation' => $conversation] + $extra);
    }

    /** Sets how far a customer is. Separate from tag(): it does not stop ads from setting the project and type. */
    public function status(Request $request, string $waId): JsonResponse
    {
        $status = $request->validate(['status' => ['present', 'nullable', 'string', Rule::in(array_keys(config('crm.statuses')))]])['status'];
        $conv = $this->inbox->conversation(Inbox::waId($waId));
        $before = $conv->lead_status;
        $conv->update(['lead_status' => $status]);
        Audit::log('wa.status', ['wa', $conv->wa_id], ['from' => $before, 'to' => $status]);
        $conversation = Inbox::present($conv->fresh());
        Realtime::send('inbox', 'wa.message', ['waId' => $conv->wa_id, 'conversation' => $conversation]);

        return response()->json(['ok' => true, 'conversation' => $conversation]);
    }

    public function markRead(string $waId): JsonResponse
    {
        WaConversation::where('wa_id', Inbox::waId($waId))->update(['unread' => 0]);

        return response()->json(['ok' => true]);
    }

    public function send(Request $request, string $waId): JsonResponse
    {
        $waId = Inbox::waId($waId);
        $data = $request->validate([
            'text' => ['required_without_all:template,file', 'nullable', 'string', 'max:4096'],
            'file' => ['nullable', 'file', 'max:16384'], // KB: nginx client_max_body_size must allow it too
            'template' => ['nullable', 'array'],
            'template.name' => ['required_with:template', 'regex:/^[a-z0-9_]{1,512}$/'],
            'template.language' => ['required_with:template', 'regex:/^[a-zA-Z_]{2,10}$/'],
            'template.params' => ['array', 'max:20'],
            'template.params.*' => ['nullable', 'string', 'max:1000'],
            'template.preview' => ['nullable', 'string', 'max:4000'],
            'reply_to' => ['nullable', 'integer'],
        ]);
        $replyTo = null;
        if (! empty($data['reply_to'])) { // only a message of this same chat can be quoted
            $replyTo = WaChatMessage::where('wa_id', $waId)->whereNotNull('wa_message_id')->find($data['reply_to']);
            abort_unless($replyTo, 422, 'The message you are replying to is no longer in this chat.');
        }
        if (! empty($data['template'])) {
            // Templates are what Meta charges for; a text reply inside the 24-hour window is free (checked in Inbox).
            // Free inside Meta's free entry point window (a customer from an ad that we answered in time): no paid permission needed.
            abort_unless($request->user()->hasPermission('whatsapp.paid') || WaConversation::find($waId)?->entryWindowOpen(), 403, 'Sending a template is a paid message: you do not have permission for paid WhatsApp messages. Ask an admin.');
            $t = $data['template'];
            $m = $this->inbox->sendTemplate($request->user(), $waId, $t['name'], $t['language'], $t['params'] ?? [], $t['preview'] ?? null);
            Audit::log('wa.template', ['wa', $waId], ['template' => $t['name'], 'messageId' => $m->id]);
        } elseif ($request->hasFile('file')) {
            $m = $this->inbox->sendFile($request->user(), $waId, $request->file('file'), $data['text'] ?? null, $request->boolean('voice'), $replyTo);
            Audit::log('wa.send_file', ['wa', $waId], ['messageId' => $m->id, 'type' => $m->type, 'name' => mb_substr((string) $m->body, 0, 200)]);
        } else {
            $m = $this->inbox->sendText($request->user(), $waId, trim($data['text']), $replyTo);
            Audit::log('wa.send', ['wa', $waId], ['messageId' => $m->id, 'text' => mb_substr($m->body, 0, 300)]);
        }

        $conversation = Inbox::present(WaConversation::find($waId));
        Realtime::send('inbox', 'wa.message', ['waId' => $waId, 'message' => $m, 'conversation' => $conversation]); // other agents' screens

        return response()->json(['ok' => true, 'message' => $m, 'conversation' => $conversation]);
    }

    /** Sends one message again to another chat. */
    public function forward(Request $request, WaChatMessage $message): JsonResponse
    {
        $waId = Inbox::waId($request->validate(['to' => ['required', 'string', 'max:20']])['to']);
        $m = $this->inbox->forward($request->user(), $message, $waId);
        Audit::log('wa.forward', ['wa', $waId], ['messageId' => $m->id, 'fromMessageId' => $message->id, 'from' => $message->wa_id, 'text' => mb_substr((string) $m->body, 0, 300)]);
        $conversation = Inbox::present(WaConversation::find($waId));
        Realtime::send('inbox', 'wa.message', ['waId' => $waId, 'message' => $m, 'conversation' => $conversation]);

        return response()->json(['ok' => true, 'message' => $m, 'conversation' => $conversation]);
    }

    /** Removes one message from the CRM inbox (not from the customer's WhatsApp: that is not possible). */
    public function destroy(WaChatMessage $message): JsonResponse
    {
        $this->inbox->deleteMessage($message);
        Audit::log('wa.delete_message', ['wa', $message->wa_id], ['messageId' => $message->id, 'direction' => $message->direction, 'type' => $message->type,
            'text' => mb_substr((string) $message->body, 0, 300)]);
        Realtime::send('inbox', 'wa.deleted', ['waId' => $message->wa_id, 'id' => $message->id, 'conversation' => Inbox::present(WaConversation::find($message->wa_id))]);

        return response()->json(['ok' => true, 'conversation' => Inbox::present(WaConversation::find($message->wa_id))]);
    }

    /** Media the customer sent (photo, voice note, document), fetched from Meta on demand. */
    public function media(WaChatMessage $message)
    {
        abort_unless($message->media_id, 404);
        $media = app(ChatMedia::class);
        if ($url = $media->signedUrl($message)) {
            // The browser keeps this redirect for less time than the link lives (2 hours), so a cached one never points at an expired link.
            return redirect()->away($url)->header('Cache-Control', 'private, max-age=3600');
        }
        ['body' => $body, 'mime' => $mime] = $media->fetch($message);
        $inline = (bool) preg_match('#^(image|audio|video)/#', $mime);
        $name = ChatMedia::filename($message, $mime);

        return response($body, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            // A file a customer sent must never run as a page in our site.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'",
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, preg_replace('/[^\x20-\x7e]/', '_', $name)),
        ]);
    }

    /** Admin: how much chat media is kept in R2, and how much falls in a date range (?from=&to=, both inclusive). */
    public function mediaStats(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $all = $this->storedMedia()->selectRaw('count(*) as n, coalesce(sum(media_size),0) as bytes')->first();
        $out = ['configured' => ChatMedia::configured(), 'count' => (int) $all->n, 'bytes' => (int) $all->bytes,
            'pending' => WaChatMessage::withTrashed()->whereNotNull('media_id')->whereNull('media_status')->count()];
        if ($request->filled('from') && $request->filled('to')) {
            $r = $this->storedMedia($request)->selectRaw('count(*) as n, coalesce(sum(media_size),0) as bytes')->first();
            $out['range'] = ['count' => (int) $r->n, 'bytes' => (int) $r->bytes];
        }

        return response()->json($out);
    }

    /** Admin: deletes our R2 copies of chat files received/sent in a date range. The chat messages stay. */
    public function purgeMedia(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);
        $r2 = Storage::disk('r2');
        $n = 0;
        $bytes = 0;
        $this->storedMedia($request)->select(['id', 'media_path', 'media_size'])->chunkById(200, function ($rows) use ($r2, &$n, &$bytes) {
            foreach ($rows as $m) {
                if ($m->media_path) {
                    $r2->delete($m->media_path);
                }
                $n++;
                $bytes += (int) $m->media_size;
            }
            WaChatMessage::withTrashed()->whereIn('id', $rows->pluck('id'))->update(['media_path' => null, 'media_size' => null, 'media_status' => 'purged']);
        });
        Audit::log('wa.media_purge', details: ['from' => $request->from, 'to' => $request->to, 'files' => $n, 'bytes' => $bytes]);

        return response()->json(['ok' => true, 'deleted' => $n, 'bytes' => $bytes]);
    }

    private function storedMedia(?Request $range = null)
    {
        $q = WaChatMessage::withTrashed()->where('media_status', 'stored');
        if ($range && $range->filled('from') && $range->filled('to')) {
            $q->where('created_at', '>=', Carbon::parse($range->from)->startOfDay())->where('created_at', '<=', Carbon::parse($range->to)->endOfDay());
        }

        return $q;
    }

    private function unreadTotal(): int
    {
        return (int) WaConversation::sum('unread');
    }
}
