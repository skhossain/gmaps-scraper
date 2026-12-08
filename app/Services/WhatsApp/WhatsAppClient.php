<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Thin client for the WhatsApp Cloud API (graph.facebook.com). */
class WhatsAppClient
{
    public function configured(): bool
    {
        return filled(config('whatsapp.token')) && filled(config('whatsapp.phone_number_id'));
    }

    /**
     * Calls an edge of the sending phone number: phone('messages', [...]), phone('settings', null, 'GET').
     * `messaging_product` is added unless $raw (the settings endpoint does not take it).
     */
    public function phone(string $edge, ?array $payload = null, string $method = 'POST', bool $raw = false): array
    {
        if (! $this->configured()) {
            throw new WhatsAppException('WhatsApp API is not configured (set WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID in .env).');
        }

        return $this->call($method, config('whatsapp.phone_number_id').'/'.$edge, $payload === null ? null : ($raw ? $payload : ['messaging_product' => 'whatsapp'] + $payload));
    }

    /** Calls an edge of the WhatsApp Business Account (templates). */
    public function waba(string $edge, ?array $payload = null, string $method = 'GET'): array
    {
        if (! filled(config('whatsapp.business_account_id'))) {
            throw new WhatsAppException('Set WHATSAPP_BUSINESS_ACCOUNT_ID in .env first.');
        }

        return $this->call($method, config('whatsapp.business_account_id').'/'.$edge, $payload);
    }

    /** @return string|null the WhatsApp message id */
    public function sendText(string $to, string $text, ?string $replyTo = null): ?string
    {
        return $this->phone('messages', ['recipient_type' => 'individual', 'to' => $to, 'type' => 'text', 'text' => ['body' => $text, 'preview_url' => true]] + $this->quoting($replyTo))['messages'][0]['id'] ?? null;
    }

    /** @param  string[]  $params  values for {{1}}, {{2}}, ... of the template body */
    public function sendTemplate(string $to, string $name, string $language, array $params): ?string
    {
        $components = $params ? [['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p !== '' ? $p : '-'], $params)]] : [];

        return $this->phone('messages', ['to' => $to, 'type' => 'template', 'template' => ['name' => $name, 'language' => ['code' => $language], 'components' => $components]])['messages'][0]['id'] ?? null;
    }

    /** Uploads a file to Meta and returns its media id (valid 30 days), to send with sendMedia(). */
    public function uploadMedia(string $path, string $mime, string $filename): string
    {
        if (! $this->configured()) {
            throw new WhatsAppException('WhatsApp API is not configured (set WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID in .env).');
        }
        $url = 'https://graph.facebook.com/'.config('whatsapp.api_version').'/'.config('whatsapp.phone_number_id').'/media';
        try {
            $res = $this->http()->timeout(120)->attach('file', fopen($path, 'r'), $filename, ['Content-Type' => $mime])
                ->post($url, ['messaging_product' => 'whatsapp', 'type' => $mime]);
        } catch (ConnectionException $e) {
            throw new WhatsAppException('Could not reach WhatsApp: '.$e->getMessage(), httpStatus: 0);
        }
        if ($res->failed() || ! $res->json('id')) {
            $e = $res->json('error') ?? [];
            throw new WhatsAppException($e['error_user_msg'] ?? $e['error_data']['details'] ?? $e['message'] ?? 'Upload failed: HTTP '.$res->status(),
                isset($e['code']) ? (int) $e['code'] : null, $res->status());
        }

        return (string) $res->json('id');
    }

    /** @param  string  $type  image | video | audio | document | sticker (a caption is not allowed on audio) */
    public function sendMedia(string $to, string $type, string $mediaId, ?string $caption, ?string $filename, ?string $replyTo = null): ?string
    {
        $media = ['id' => $mediaId]
            + ($caption !== null && $caption !== '' && $type !== 'audio' ? ['caption' => $caption] : [])
            + ($type === 'document' && $filename ? ['filename' => $filename] : []);

        return $this->phone('messages', ['recipient_type' => 'individual', 'to' => $to, 'type' => $type, $type => $media] + $this->quoting($replyTo))['messages'][0]['id'] ?? null;
    }

    /** Downloads a received media file. Meta's download links expire after a few minutes, so fetch on demand. */
    public function downloadMedia(string $mediaId): array
    {
        $meta = $this->call('GET', rawurlencode($mediaId));
        if (empty($meta['url'])) {
            throw new WhatsAppException('Media not found (it may have expired).', httpStatus: 404);
        }
        $file = $this->http()->timeout(60)->get($meta['url']);
        if ($file->failed()) {
            throw new WhatsAppException('Media download failed: HTTP '.$file->status(), httpStatus: $file->status());
        }

        return ['body' => $file->body(), 'mime' => $meta['mime_type'] ?? $file->header('Content-Type') ?: 'application/octet-stream'];
    }

    /** Makes the message a reply: the customer sees the quoted message above it. */
    private function quoting(?string $wamid): array
    {
        return $wamid ? ['context' => ['message_id' => $wamid]] : [];
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) config('whatsapp.token'))->acceptJson()->timeout(20);
    }

    private function call(string $method, string $path, ?array $payload = null): array
    {
        $url = 'https://graph.facebook.com/'.config('whatsapp.api_version').'/'.$path;
        try {
            $res = $payload === null ? $this->http()->send($method, $url) : $this->http()->send($method, $url, ['json' => $payload]);
        } catch (ConnectionException $e) {
            throw new WhatsAppException('Could not reach WhatsApp: '.$e->getMessage(), httpStatus: 0);
        }
        if ($res->failed()) {
            $e = $res->json('error') ?? [];
            throw new WhatsAppException(
                $e['error_user_msg'] ?? $e['error_data']['details'] ?? $e['message'] ?? 'HTTP '.$res->status(),
                isset($e['code']) ? (int) $e['code'] : null,
                $res->status(),
            );
        }

        return $res->json() ?? [];
    }
}
