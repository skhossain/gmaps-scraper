<?php

namespace App\Jobs;

use App\Models\WaCall;
use App\Services\WhatsApp\Recordings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Moves a finished call recording from this server to R2, then deletes the local file.
 * Unique per call: the device, the safety-net job and the sweeper can all queue it, and a second copy running at the
 * same time used to find the local file already moved and mark a recording that was safely in R2 as failed.
 */
class UploadRecording implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 3600];

    public int $timeout = 600;

    public int $uniqueFor = 3600;

    public function __construct(public int $callId) {}

    public function uniqueId(): string
    {
        return (string) $this->callId;
    }

    public function handle(Recordings $recordings): void
    {
        $call = WaCall::find($this->callId);
        if (! $call || $call->recording_status !== 'local' || ! config('backup.configured')) {
            return; // without R2 it stays on the server; crm:recordings uploads it once R2 is set up
        }
        $local = Storage::disk('local');
        $path = Recordings::localPath($call);
        if (! $local->exists($path)) {
            $dir = dirname($local->path($path));
            if (is_dir($dir) && ! is_readable($dir)) {
                // php-fpm (www-data) made the folder 0700 and this worker runs as another user: the file is there but
                // hidden. Fail loudly (failed_jobs, log) and keep the recording, instead of calling it lost.
                throw new RuntimeException("Cannot read {$dir} as user ".(function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? posix_geteuid()) : '?')
                    .': run the queue worker as the web server user, or give it access to storage/.');
            }
            $key = $call->recording_path ?: $recordings->legacyR2Key($call);
            $call->update(Storage::disk('r2')->exists($key) // already moved by an earlier run
                ? ['recording_status' => 'uploaded', 'recording_path' => $key, 'recording_updated_at' => now()]
                : ['recording_status' => 'failed']);

            return;
        }
        $key = $call->recording_path ?: $recordings->r2Key($call);
        $call->update(['recording_path' => $key]); // fixed before the upload: a second run finds the same file
        $stream = $local->readStream($path);
        Storage::disk('r2')->writeStream($key, $stream, ['ContentType' => $call->recording_mime ?: 'audio/webm']);
        if (is_resource($stream)) {
            fclose($stream);
        }
        $call->update(['recording_status' => 'uploaded', 'recording_path' => $key, 'recording_updated_at' => now()]);
        $local->delete($path);
    }
}
