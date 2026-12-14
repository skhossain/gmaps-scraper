<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\WaCall;
use App\Models\WaConversation;
use App\Services\WhatsApp\Calls;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\Recordings;
use App\Services\WhatsApp\WhatsAppClient;
use App\Support\Audit;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** WhatsApp calls: answering, rejecting, hanging up, calling out, call permission, calling on/off. */
class CallController extends Controller
{
    public function __construct(private Calls $calls) {}

    public function config(WhatsAppClient $wa): JsonResponse
    {
        return response()->json(['iceServers' => config('whatsapp.ice_servers'), 'configured' => $wa->configured(), 'recording' => Recordings::enabled()]);
    }

    /* ---------- recordings ---------- */

    /** One 10-second piece of the recording, sent by the agent's device during the call (raw audio body). */
    public function recordingChunk(Request $request, Recordings $recordings, string $callId): JsonResponse
    {
        $call = WaCall::where('wa_call_id', $callId)->firstOrFail();
        $recordings->appendChunk($request->user(), $call, $request->integer('seq'), $request->getContent(), $request->header('Content-Type'));

        return response()->json(['ok' => true]);
    }

    public function recordingFinish(Request $request, Recordings $recordings, string $callId): JsonResponse
    {
        $call = WaCall::where('wa_call_id', $callId)->firstOrFail();
        abort_unless($call->user_id === $request->user()->id, 403);
        $recordings->finish($call);

        return response()->json(['ok' => true]);
    }

    /**
     * Plays a recording (from this server while it is still here, otherwise from R2). Served as a real file so the
     * browser/app can ask for byte ranges (HTTP 206): the Android WebView will not play an audio file that cannot
     * be ranged, while desktop Chrome plays a plain 200 stream.
     */
    public function recording(Request $request, WaCall $call)
    {
        abort_if($call->recording_status === 'failed', 404, 'The recording of this call could not be saved.');
        abort_unless(in_array($call->recording_status, ['recording', 'local', 'uploaded'], true), 404, 'No recording for this call.');
        $range = (string) $request->header('Range');
        if ($range === '' || str_starts_with($range, 'bytes=0-')) { // players send several range requests per play
            Audit::log('call.recording_play', ['wa', $call->wa_id], ['callId' => $call->wa_call_id]);
        }
        $file = $this->recordingFile($call);

        return response()->file($file, [
            'Content-Type' => $call->recording_mime ?: 'audio/webm',
            'Content-Disposition' => 'inline; filename="call-'.$call->id.'.webm"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Absolute path of the recording on this server; a recording that lives in R2 is fetched once into a small cache. */
    private function recordingFile(WaCall $call): string
    {
        if ($call->recording_status !== 'uploaded') {
            $local = Storage::disk('local');
            abort_unless($local->exists(Recordings::localPath($call)), 404, 'The recording file is missing.');

            return $local->path(Recordings::localPath($call));
        }
        $dir = storage_path('app/private/recording-cache');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        foreach (glob($dir.'/*.webm') ?: [] as $old) { // keep the cache small
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $file = "{$dir}/{$call->id}.webm";
        if (! is_file($file)) {
            $r2 = Storage::disk('r2');
            abort_unless($r2->exists($call->recording_path), 404, 'The recording file is missing.');
            $in = $r2->readStream($call->recording_path);
            $out = fopen($file.'.part', 'wb');
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            rename($file.'.part', $file);
        }

        return $file;
    }

    public function setRecording(Request $request): JsonResponse
    {
        Setting::put('callRecording', $request->boolean('enabled') ? '1' : '0');
        Audit::log('settings.update', details: ['callRecording' => $request->boolean('enabled')]);

        return response()->json(['ok' => true, 'recording' => Recordings::enabled()]);
    }

    public function history(Request $request): JsonResponse
    {
        $q = WaCall::with(['user:id,username'])->orderByDesc('id')->limit(min(200, $request->integer('limit', 50) ?: 50));
        if ($w = $request->query('waId')) {
            $q->where('wa_id', Inbox::waId($w));
        }
        $total = $q->toBase()->getCountForPagination(); // every call, not just this page: the list loads page by page
        if ($before = $request->integer('before')) {
            $q->where('id', '<', $before);
        }
        $calls = $q->get(['id', 'wa_call_id', 'direction', 'wa_id', 'status', 'user_id', 'created_at', 'answered_at', 'ended_at', 'duration', 'end_reason', 'recording_status']);
        $names = WaConversation::with('business:id,name')->whereIn('wa_id', $calls->pluck('wa_id')->unique())->get()
            ->mapWithKeys(fn ($c) => [$c->wa_id => $c->business?->name ?? $c->name]);

        return response()->json(['calls' => $calls->map(fn ($c) => $c->toArray() + ['name' => $names[$c->wa_id] ?? null]), 'total' => $total]);
    }

    public function ringing(): JsonResponse
    {
        return response()->json(['calls' => $this->calls->ringing()]);
    }

    public function offer(string $callId): JsonResponse
    {
        return response()->json($this->calls->offerFor($callId));
    }

    public function claim(Request $request, string $callId): JsonResponse
    {
        return response()->json($this->calls->claim($request->user(), $callId));
    }

    public function release(Request $request, string $callId): JsonResponse
    {
        $this->calls->release($request->user(), $callId);

        return response()->json(['ok' => true]);
    }

    public function answer(Request $request, string $callId): JsonResponse
    {
        $this->calls->answer($request->user(), $callId, (string) $request->validate(['sdp' => ['required', 'string', 'max:20000']])['sdp']);

        return response()->json(['ok' => true]);
    }

    public function reject(Request $request, string $callId): JsonResponse
    {
        $this->calls->reject($request->user(), $callId);

        return response()->json(['ok' => true]);
    }

    public function hangup(Request $request, string $callId): JsonResponse
    {
        $this->calls->hangup($request->user(), $callId);

        return response()->json(['ok' => true]);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate(['waId' => ['required', 'string', 'max:20'], 'sdp' => ['required', 'string', 'max:20000']]);

        return response()->json(['callId' => $this->calls->start($request->user(), Inbox::waId($data['waId']), $data['sdp'])]);
    }

    public function permission(string $waId): JsonResponse
    {
        return response()->json($this->calls->permission(Inbox::waId($waId)));
    }

    public function requestPermission(Request $request, string $waId): JsonResponse
    {
        $waId = Inbox::waId($waId);
        $m = $this->calls->requestPermission($request->user(), $waId, $request->input('text'));
        Realtime::send('inbox', 'wa.message', ['waId' => $waId, 'message' => $m]);
        Audit::log('wa.call_permission_request', ['wa', $waId]);

        return response()->json(['ok' => true, 'message' => $m]);
    }

    /** Calling on the business number (Meta: /{phone-number-id}/settings). */
    public function settings(WhatsAppClient $wa): JsonResponse
    {
        return response()->json(['calling' => $wa->phone('settings', null, 'GET')['calling'] ?? null]);
    }

    public function updateSettings(Request $request, WhatsAppClient $wa): JsonResponse
    {
        $status = $request->boolean('enabled') ? 'ENABLED' : 'DISABLED';
        $wa->phone('settings', ['calling' => ['status' => $status, 'call_icon_visibility' => 'DEFAULT']], 'POST', raw: true);
        Audit::log('settings.calling', details: ['status' => $status]);

        return response()->json(['ok' => true, 'status' => $status]);
    }
}
