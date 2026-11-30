<?php

namespace App\Jobs;

use App\Models\WaCall;
use App\Services\WhatsApp\Recordings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/** Moves a finished call recording from this server to R2, then deletes the local file. */
class UploadRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;
    public array $backoff = [60, 300, 900, 3600];
    public int $timeout = 600;

    public function __construct(public int $callId) {}

    public function handle(Recordings $recordings): void
    {
        $call = WaCall::find($this->callId);
        if (! $call || $call->recording_status !== 'local' || ! config('backup.configured')) {
            return; // without R2 it stays on the server; crm:recordings uploads it once R2 is set up
        }
        $local = Storage::disk('local');
        $path = Recordings::localPath($call);
        if (! $local->exists($path)) {
            $call->update(['recording_status' => 'failed']);

            return;
        }
        $key = $recordings->r2Key($call);
        $stream = $local->readStream($path);
        Storage::disk('r2')->writeStream($key, $stream, ['ContentType' => $call->recording_mime ?: 'audio/webm']);
        if (is_resource($stream)) {
            fclose($stream);
        }
        $call->update(['recording_status' => 'uploaded', 'recording_path' => $key, 'recording_updated_at' => now()]);
        $local->delete($path);
    }
}
