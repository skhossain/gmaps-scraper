<?php

namespace App\Jobs;

use App\Models\WaCall;
use App\Services\WhatsApp\Recordings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A minute after a call ended, finish its recording if the device has not done so (closed app, lost network). */
class FinishRecording implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $callId) {}

    public function handle(Recordings $recordings): void
    {
        if ($call = WaCall::find($this->callId)) {
            $recordings->finish($call);
        }
    }
}
