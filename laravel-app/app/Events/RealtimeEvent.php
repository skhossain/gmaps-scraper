<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One message to the browsers/app through Reverb, sent immediately (not queued: a ringing call cannot wait).
 * The page listens with echo.private(channel).listen('.' + name).
 */
class RealtimeEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param  string[]  $channels  private channel names: 'calls', 'inbox', 'App.Models.User.5' */
    public function __construct(public array $channels, public string $name, public array $data = []) {}

    public function broadcastOn(): array
    {
        return array_map(fn ($c) => new PrivateChannel($c), $this->channels);
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    public function broadcastWith(): array
    {
        return $this->data;
    }
}
