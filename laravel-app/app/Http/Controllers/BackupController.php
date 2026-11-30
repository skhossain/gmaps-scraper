<?php

namespace App\Http\Controllers;

use App\Jobs\RunBackup;
use App\Services\Backup;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;

class BackupController extends Controller
{
    public function status(Backup $backup): JsonResponse
    {
        return response()->json($backup->status());
    }

    public function run(Backup $backup): JsonResponse
    {
        abort_unless($backup->configured(), 422, 'R2 is not configured.');
        RunBackup::dispatch();
        Audit::log('backup.requested');

        return response()->json(['ok' => true]);
    }
}
