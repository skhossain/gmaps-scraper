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

    /** The file of a message: our own copy if we have one, otherwise from Meta (and copied on the way). */
    public function fetch(WaChatMessage $m): array
    {
        $mime = $m->media_mime ?: 'application/octet-stream';
        $r2 = self::configured() && $m->media_status === 'stored' ? Storage::disk('r2') : null;
        if ($r2 && $m->media_path && $r2->exists($m->media_path)) {
            return ['body' => $r2->get($m->media_path), 'mime' => $mime]; // works long after Meta dropped the file
        }
        $file = $this->wa->downloadMedia($m->media_id);
        if (self::configured() && ! $m->media_status) { // first view of a file we had not copied yet
            try {
                $this->put($m, $file['body'], $file['mime']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $file;
    }

    /** Phones need a real file name with an extension to save a download; the URL alone ("/media/5") gives none. */
    public static function filename(WaChatMessage $m, string $mime): string
    {
        $ext = [
            'application/pdf' => 'pdf', 'application/msword' => 'doc', 'text/plain' => 'txt', 'text/csv' => 'csv', 'application/zip' => 'zip',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        ][strtolower(trim(explode(';', $mime)[0]))] ?? null;
        $name = trim((string) preg_replace('#[\\\\/\r\n"]+#', '_', (string) $m->body));

        return ($m->type === 'document' && preg_match('/^[^.].{0,150}\.[A-Za-z0-9]{1,6}$/u', $name)) ? $name : "{$m->type}-{$m->id}".($ext ? ".{$ext}" : '');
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
