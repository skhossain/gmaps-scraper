<?php

namespace App\Services\WhatsApp;

use App\Jobs\UploadRecording;
use App\Models\Setting;
use App\Models\User;
use App\Models\WaCall;
use Illuminate\Support\Facades\Storage;

/**
 * Call recordings. The agent's device records both voices (its microphone + the customer's audio) and sends
 * 10-second pieces during the call; they are appended to a file on this server. When the call is over the
 * file is uploaded to R2 (queue job) and the local copy is deleted.
 */
class Recordings
{
    public const MAX_CHUNK_BYTES = 5 * 1024 * 1024;

    public static function enabled(): bool
    {
        return Setting::get('callRecording', '1') === '1'; // on unless an admin turned it off
    }

    public static function localPath(WaCall $call): string
    {
        return "recordings/{$call->id}.webm";
    }

    /** Appends piece number $seq. Pieces must arrive in order; a repeated piece (network retry) is ignored. */
    public function appendChunk(User $user, WaCall $call, int $seq, string $bytes, ?string $mime): void
    {
        abort_unless($call->user_id === $user->id, 403, 'Only the agent on this call can record it.');
        abort_if(in_array($call->recording_status, ['local', 'uploaded'], true), 409, 'This recording is already finished.');
        abort_if(strlen($bytes) === 0 || strlen($bytes) > self::MAX_CHUNK_BYTES, 422, 'Invalid recording piece.');
        if ($seq < $call->recording_chunks) {
            return; // already have it
        }
        abort_if($seq > $call->recording_chunks, 409, "Expected piece {$call->recording_chunks}.");

        $disk = Storage::disk('local');
        if ($seq === 0) {
            $disk->put(self::localPath($call), $bytes);
        } else {
            // A real append (Storage::append() would read and rewrite the whole file every 10 seconds).
            file_put_contents($disk->path(self::localPath($call)), $bytes, FILE_APPEND | LOCK_EX);
        }
        $call->update([
            'recording_status' => 'recording',
            'recording_chunks' => $seq + 1,
            'recording_mime' => $call->recording_mime ?? ($mime ? mb_substr(strtok($mime, ';'), 0, 60) : 'audio/webm'),
            'recording_size' => $disk->size(self::localPath($call)),
            'recording_updated_at' => now(),
        ]);
    }

    /** The call is over: hand the file to the upload job. */
    public function finish(WaCall $call): void
    {
        if ($call->recording_status !== 'recording') {
            return;
        }
        $call->update(['recording_status' => 'local', 'recording_updated_at' => now()]);
        UploadRecording::dispatch($call->id);
    }

    /**
     * Where a recording goes in R2: one "recording" folder, the file named after the customer, e.g.
     *   crm/recording/Rahim-Tiles_8801712345678_20261211-113500_call-42.webm   (time in Asia/Dhaka)
     * The key is saved on the call before the upload, so a later rename of the customer does not lose the file.
     */
    public function r2Key(WaCall $call): string
    {
        $when = ($call->created_at ?? now())->copy()->setTimezone(config('app.display_timezone')); // Dhaka time in the name
        $conv = $call->conversation()->with('business:id,name')->first();
        $name = trim((string) ($conv?->business?->name ?: $conv?->name));
        // Keep letters of any language (Bangla too); drop what is awkward in a file name or a URL.
        $name = trim(preg_replace(['/[\/\\\\:*?"<>|#%{}^~\[\]`\x00-\x1f]+/u', '/[\s_.-]+/u'], [' ', '-'], $name), '-');
        $name = mb_substr($name, 0, 60) ?: 'unknown';

        return rtrim(config('backup.prefix'), '/')."/recording/{$name}_{$call->wa_id}_{$when->format('Ymd-His')}_call-{$call->id}.webm";
    }

    /** Where recordings went before they were named after the customer (still checked when repairing old calls). */
    public function legacyR2Key(WaCall $call): string
    {
        $when = ($call->created_at ?? now())->utc();

        return rtrim(config('backup.prefix'), '/')."/recordings/{$when->format('Y/m')}/call-{$call->id}-{$when->format('Ymd-His')}.webm";
    }
}
