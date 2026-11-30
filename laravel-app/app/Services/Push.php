<?php

namespace App\Services;

use App\Jobs\SendPush;
use App\Models\PushSubscription;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Minishlink\WebPush\Subscription;

/**
 * Push notifications, so a phone rings for an incoming call even when the app is closed.
 *  - Web Push (VAPID): browsers and the installed PWA. Keys from VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY, or created
 *    once and kept in settings (the same keys as the old app, so existing subscriptions keep working).
 *  - FCM: the Capacitor mobile app (config/push.php: fcm_service_account_file).
 */
class Push
{
    /** Push kinds the Android app handles itself (full-screen incoming call screen). */
    public const CALL_KINDS = ['call', 'call-claimed', 'call-ended'];

    public static function vapid(): array
    {
        if (config('push.vapid_public_key') && config('push.vapid_private_key')) {
            return ['publicKey' => config('push.vapid_public_key'), 'privateKey' => config('push.vapid_private_key')];
        }
        $pub = Setting::get('vapidPublicKey');
        $priv = Setting::get('vapidPrivateKey');
        if (! $pub || ! $priv) {
            ['publicKey' => $pub, 'privateKey' => $priv] = VAPID::createVapidKeys();
            Setting::put('vapidPublicKey', $pub);
            Setting::put('vapidPrivateKey', $priv);
        }

        return ['publicKey' => $pub, 'privateKey' => $priv];
    }

    public static function fcmEnabled(): bool
    {
        return (bool) self::serviceAccount();
    }

    /**
     * Notifies these users on every device they registered (queued, so the caller is never slowed down).
     * $msg: title, body, url, tag (a later push with the same tag replaces it), data, urgent, ttl (seconds).
     */
    public static function notify(array $userIds, array $msg): void
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds && PushSubscription::whereIn('user_id', $userIds)->exists()) {
            SendPush::dispatch($userIds, $msg);
        }
    }

    /** Runs inside the SendPush job. */
    public function deliver(array $userIds, array $msg): void
    {
        $subs = PushSubscription::whereIn('user_id', $userIds)->get();
        $web = $subs->where('kind', 'web');
        if ($web->isNotEmpty()) {
            $this->sendWeb($web, $msg);
        }
        foreach ($subs->where('kind', 'fcm') as $s) {
            $this->sendFcm($s, $msg);
        }
    }

    private function sendWeb($subs, array $msg): void
    {
        $keys = self::vapid();
        $push = new WebPush(['VAPID' => ['subject' => config('push.vapid_subject'), 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]]);
        $payload = json_encode(['title' => $msg['title'], 'body' => $msg['body'] ?? '', 'url' => $msg['url'] ?? '/', 'tag' => $msg['tag'] ?? null,
            'data' => $msg['data'] ?? [], 'urgent' => ! empty($msg['urgent'])]);
        $topic = isset($msg['tag']) ? substr(preg_replace('/[^A-Za-z0-9_-]/', '', $msg['tag']), 0, 32) : null;
        foreach ($subs as $s) {
            $push->queueNotification(
                Subscription::create(['endpoint' => $s->endpoint, 'keys' => $s->keys]),
                $payload,
                array_filter(['TTL' => $msg['ttl'] ?? 60, 'urgency' => ! empty($msg['urgent']) ? 'high' : 'normal', 'topic' => $topic]),
            );
        }
        foreach ($push->flush() as $report) {
            if ($report->isSubscriptionExpired()) {
                PushSubscription::where('endpoint', $report->getEndpoint())->delete(); // the browser unsubscribed
            } elseif (! $report->isSuccess()) {
                Log::warning('Web push failed: '.$report->getReason());
            }
        }
    }

    private function sendFcm(PushSubscription $s, array $msg): void
    {
        $sa = self::serviceAccount();
        if (! $sa) {
            return;
        }
        $urgent = ! empty($msg['urgent']);
        // FCM data values must be strings
        $data = array_map('strval', ($msg['data'] ?? []) + ['url' => $msg['url'] ?? '/', 'tag' => $msg['tag'] ?? '',
            'title' => $msg['title'], 'body' => $msg['body'] ?? '']);
        $message = ['token' => $s->endpoint, 'data' => $data];
        if (in_array($data['kind'] ?? '', self::CALL_KINDS, true)) {
            // Calls on Android: data only, so the app's own code (CallMessagingService) gets it even when the app is
            // closed, and shows the full-screen ringing screen / stops it. iPhone gets a normal visible alert.
            $message['android'] = ['priority' => 'high', 'ttl' => ($msg['ttl'] ?? 60).'s'];
            $message['apns'] = ['headers' => ['apns-priority' => '10'],
                'payload' => ['aps' => ['alert' => ['title' => $msg['title'], 'body' => $msg['body'] ?? ''], 'sound' => 'default']]];
        } else {
            $message['notification'] = ['title' => $msg['title'], 'body' => $msg['body'] ?? ''];
            $message['android'] = ['priority' => $urgent ? 'high' : 'normal', 'ttl' => ($msg['ttl'] ?? 60).'s',
                'notification' => array_filter(['channel_id' => 'messages', 'sound' => 'default', 'tag' => $msg['tag'] ?? null])];
            $message['apns'] = ['headers' => ['apns-priority' => $urgent ? '10' : '5'], 'payload' => ['aps' => ['sound' => 'default']]];
        }
        $res = Http::withToken($this->fcmToken($sa))->timeout(15)->post("https://fcm.googleapis.com/v1/projects/{$sa['project_id']}/messages:send", ['message' => $message]);
        if ($res->failed()) {
            $status = $res->json('error.status');
            if (in_array($status, ['NOT_FOUND', 'UNREGISTERED'], true)) {
                $s->delete(); // app uninstalled
            } else {
                Log::warning('FCM push failed: '.($res->json('error.message') ?? $res->status()));
            }
        }
    }

    /** OAuth token for FCM, from the service account (signed JWT), cached for its lifetime. */
    private function fcmToken(array $sa): string
    {
        return Cache::remember('fcm_token', 3000, function () use ($sa) {
            $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            $now = time();
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
                'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            openssl_sign($unsigned, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256);
            $res = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$b64($sig),
            ])->throw();

            return $res->json('access_token');
        });
    }

    private static function serviceAccount(): ?array
    {
        $file = config('push.fcm_service_account_file');
        if (! $file || ! is_readable($file)) {
            return null;
        }

        return json_decode(file_get_contents($file), true) ?: null;
    }
}
