<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\WaChatMessage;
use Illuminate\Support\Facades\Storage;

/** Our own copy of every photo / voice note / video / document in R2, so chats keep working after Meta drops the file. */
class ChatMedia
{
    public function __construct(private WhatsAppClient $wa) {}

    public static function configured(): bool
    {
        return (bool) config('backup.configured');
    }

    /** Queues the copy of one message's file. Never lets a storage problem break sending or receiving a message. */
    public static function queue(WaChatMessage $m): void
    {
        if (! $m->media_id || ! self::configured()) {
            return;
        }
        try {
            \App\Jobs\CopyChatMedia::dispatch($m->id)->afterCommit();
        } catch (\Throwable $e) {
            report($e); // crm:chat-media picks it up later
        }
    }

    public static function key(WaChatMessage $m): string
    {
        $when = ($m->created_at ?? now())->utc();

        return rtrim(config('backup.prefix'), '/')."/chat-media/{$when->format('Y/m')}/{$m->id}";
    }

    /** Puts a downloaded file in R2 and records it. */
    public function put(WaChatMessage $m, string $body, string $mime): void
    {
        $key = self::key($m);
        Storage::disk('r2')->put($key, $body, ['ContentType' => $mime]);
        $m->forceFill(['media_path' => $key, 'media_size' => strlen($body), 'media_mime' => $mime, 'media_status' => 'stored'])->saveQuietly();
    }

    /** Downloads the file from Meta into R2. A file Meta no longer has is marked "missing" so it is not retried forever. */
    public function copy(WaChatMessage $m): void
    {
        if (! self::configured() || ! $m->media_id || $m->media_status) {
            return;
        }
        try {
            ['body' => $body, 'mime' => $mime] = $this->wa->downloadMedia($m->media_id);
        } catch (WhatsAppException $e) {
            if (in_array($e->httpStatus, [400, 404, 410], true)) {
                $m->forceFill(['media_status' => 'missing'])->saveQuietly();

                return;
            }
            throw $e; // temporary problem: the job retries
        }
        $this->put($m, $body, $mime);
    }
}
