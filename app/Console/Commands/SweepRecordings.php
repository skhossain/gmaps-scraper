<?php

namespace App\Console\Commands;

use App\Jobs\UploadRecording;
use App\Models\WaCall;
use App\Services\WhatsApp\Recordings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Scheduled housekeeping for call recordings:
 *  - a recording whose device never said "finished" (app closed, phone died) is finished after 15 minutes;
 *  - recordings still on this server are uploaded to R2 (e.g. once R2 has been configured);
 *  - a recording marked failed that is in R2 after all (two uploads of it ran at once) is playable again, and one
 *    still on this server (the upload could not read it) is uploaded again;
 *  - with RECORDINGS_KEEP_DAYS set, older recordings are deleted from R2.
 */
class SweepRecordings extends Command
{
    protected $signature = 'crm:recordings';

    protected $description = 'Finish abandoned call recordings, upload pending ones to R2, apply retention';

    public function handle(Recordings $recordings): int
    {
        WaCall::where('recording_status', 'recording')->where('recording_updated_at', '<', now()->subMinutes(15))
            ->get()->each(fn ($c) => $recordings->finish($c));

        if (config('backup.configured')) {
            WaCall::where('recording_status', 'local')->where('recording_updated_at', '<', now()->subMinutes(10))
                ->pluck('id')->each(fn ($id) => UploadRecording::dispatch($id));

            WaCall::where('recording_status', 'failed')->get()->each(function (WaCall $c) use ($recordings) {
                $key = $c->recording_path ?: $recordings->legacyR2Key($c);
                if (Storage::disk('r2')->exists($key)) {
                    $c->update(['recording_status' => 'uploaded', 'recording_path' => $key]);
                } elseif (Storage::disk('local')->exists(Recordings::localPath($c))) {
                    $c->update(['recording_status' => 'local']);
                    UploadRecording::dispatch($c->id);
                }
            });

            if ($days = config('backup.recordings_keep_days')) {
                WaCall::where('recording_status', 'uploaded')->where('created_at', '<', now()->subDays($days))->get()
                    ->each(function ($c) {
                        Storage::disk('r2')->delete($c->recording_path);
                        $c->update(['recording_status' => null, 'recording_path' => null]);
                    });
            }
        }

        return self::SUCCESS;
    }
}
