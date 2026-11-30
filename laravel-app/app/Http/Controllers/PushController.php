<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\Push;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A device registers here to get push notifications (web push or the mobile app's FCM token). */
class PushController extends Controller
{
    public function config(): JsonResponse
    {
        return response()->json(['publicKey' => Push::vapid()['publicKey'], 'fcm' => Push::fcmEnabled()]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['web', 'fcm'])],
            'endpoint' => ['required', 'string', 'max:2000'],
            'keys.p256dh' => ['required_if:kind,web', 'nullable', 'string', 'max:200'],
            'keys.auth' => ['required_if:kind,web', 'nullable', 'string', 'max:100'],
        ]);
        if ($data['kind'] === 'web' && ! str_starts_with($data['endpoint'], 'https://')) {
            abort(422, 'Invalid web push subscription.');
        }
        // One row per device; signing in as someone else on the same device moves it to them.
        PushSubscription::updateOrCreate(['endpoint' => $data['endpoint']], [
            'user_id' => $request->user()->id, 'kind' => $data['kind'],
            'keys' => $data['kind'] === 'web' ? ['p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth']] : null,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 300),
        ]);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint', (string) $request->input('endpoint'))->delete();

        return response()->json(['ok' => true]);
    }
}
