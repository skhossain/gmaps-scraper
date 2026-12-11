<?php

namespace App\Http\Controllers;

use App\Models\AiAlert;
use App\Services\WhatsApp\AiReplier;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\MeetSlots;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The AI alerts page: deals the AI closed and chats it could not handle, newest first, kept until someone opens them. */
class AiAlertController extends Controller
{
    private const PAGE = 200;

    public function index(): Response
    {
        $alerts = AiAlert::with('conversation.business:id,name')->latest('id')->limit(self::PAGE)->get()
            ->map(fn (AiAlert $a) => [
                'id' => $a->id, 'wa_id' => $a->wa_id, 'kind' => $a->kind, 'type' => $a->type, 'note' => $a->note, 'details' => $a->details, 'created_at' => $a->created_at, 'read_at' => $a->read_at,
                'name' => $a->conversation ? (Inbox::present($a->conversation)['business_name'] ?? $a->conversation->name) : null,
            ]);

        return Inertia::render('AiAlerts/Index', ['alerts' => $alerts, 'noFreeMeetTime' => AiReplier::enabled() && ! MeetSlots::free()]);
    }

    public function unread(): JsonResponse
    {
        return response()->json(['unread' => AiAlert::whereNull('read_at')->count()]);
    }

    public function markRead(Request $request, AiAlert $alert): JsonResponse
    {
        if (! $alert->read_at) {
            $alert->update(['read_at' => now(), 'read_by' => $request->user()->id]);
        }

        return response()->json(['ok' => true]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        AiAlert::whereNull('read_at')->update(['read_at' => now(), 'read_by' => $request->user()->id]);

        return response()->json(['ok' => true]);
    }
}
