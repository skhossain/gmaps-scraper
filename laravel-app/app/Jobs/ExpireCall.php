<?php

namespace App\Jobs;

use App\Models\WaCall;
use App\Services\WhatsApp\Calls;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Closes a call that is still ringing after the answer window (in case Meta's terminate webhook never comes). */
class ExpireCall implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $callId) {}

    public function handle(Calls $calls, WhatsAppClient $wa): void
    {
        $call = WaCall::where('wa_call_id', $this->callId)->whereNull('ended_at')->where('status', 'ringing')->first();
        if (! $call) {
            return;
        }
        if ($call->direction === 'out') {
            rescue(fn () => $wa->phone('calls', ['call_id' => $this->callId, 'action' => 'terminate']), report: false);
        }
        $calls->finish($call, $call->direction === 'in' ? 'missed' : 'no_answer', reason: 'Not answered (timeout)');
    }
}
