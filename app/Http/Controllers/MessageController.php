<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Message;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The CRM message log. Opening WhatsApp/SMS from the app saves a "draft"; someone marks it "sent" once it
 * really went out. A sent message is part of the record: only an admin can take it back or delete it.
 */
class MessageController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'businessId' => ['required', 'integer', Rule::exists(Business::class, 'id')],
            'channel' => ['required', Rule::in(['whatsapp', 'sms'])],
            'body' => ['required', 'string', 'max:4000'],
        ]);
        $m = Message::create(['business_id' => $data['businessId'], 'channel' => $data['channel'], 'body' => trim($data['body']), 'user_id' => $request->user()->id]);
        Audit::log('message.log', ['business', $m->business_id], ['channel' => $m->channel, 'messageId' => $m->id]);

        return response()->json(['ok' => true, 'id' => $m->id]);
    }

    public function updateStatus(Request $request, Message $message): JsonResponse
    {
        $status = $request->validate(['status' => ['required', Rule::in(['draft', 'sent'])]])['status'];
        if ($message->status === 'sent' && $status === 'draft') {
            abort_unless($request->user()->isAdmin(), 403, 'Only an admin can turn a sent message back into a draft.');
        }
        $from = $message->status;
        $message->update(['status' => $status, 'sent_at' => $status === 'sent' ? now() : null]);
        Audit::log('message.status', ['business', $message->business_id], ['messageId' => $message->id, 'from' => $from, 'to' => $status]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, Message $message): JsonResponse
    {
        if ($message->status === 'sent') {
            abort_unless($request->user()->isAdmin(), 403, 'Only an admin can delete a sent message.');
        }
        $message->delete();
        Audit::log('message.delete', ['business', $message->business_id], [
            'messageId' => $message->id, 'status' => $message->status, 'channel' => $message->channel, 'body' => mb_substr($message->body, 0, 300),
        ]);

        return response()->json(['ok' => true]);
    }
}
