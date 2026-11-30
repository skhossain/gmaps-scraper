<?php

namespace App\Jobs;

use App\Services\Push;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public array $userIds, public array $msg) {}

    public function handle(Push $push): void
    {
        $push->deliver($this->userIds, $this->msg);
    }
}
