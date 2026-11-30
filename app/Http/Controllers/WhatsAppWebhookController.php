<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWhatsAppWebhook;
use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Callback URL for Meta: https://<your-domain>/webhooks/whatsapp (public, no login, no CSRF).
 * Every POST must carry Meta's X-Hub-Signature-256 over the exact bytes sent, checked with WHATSAPP_APP_SECRET.
 */
class WhatsAppWebhookController extends Controller
{
    /** Meta checks the URL once: GET ?hub.mode=subscribe&hub.verify_token=...&hub.challenge=... */
    public function verify(Request $request): Response
    {
        $expected = (string) config('whatsapp.verify_token');
        $token = (string) $request->query('hub_verify_token', '');
        if ($expected !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($expected, $token)) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('', 403);
    }

    public function receive(Request $request, WebhookHandler $handler): Response
    {
        $secret = (string) config('whatsapp.app_secret');
        if ($secret === '') {
            return response('', 500); // refuse unsigned data while not configured
        }
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256', ''))) {
            return response('', 401);
        }
        $payload = json_decode($request->getContent(), true);
        if (is_array($payload)) {
            // A ringing call cannot wait for the queue (Meta gives 30-60 s to answer): handle call events now.
            if (WebhookHandler::hasCallEvents($payload)) {
                $handler->handleCalls($payload);
            }
            ProcessWhatsAppWebhook::dispatch($payload); // messages and delivery statuses
        }

        return response('', 200); // answer fast; Meta retries when it does not get a 200 quickly
    }
}
