<?php

namespace App\Support;

use App\Events\RealtimeEvent;
use Illuminate\Support\Facades\Log;

/** Sends realtime events; never throws, so a stopped Reverb server cannot break a webhook or a call. */
class Realtime
{
    public static function send(array|string $channels, string $name, array $data = []): void
    {
        try {
            event(new RealtimeEvent((array) $channels, $name, $data));
        } catch (\Throwable $e) {
            Log::warning("Realtime event {$name} not sent: ".$e->getMessage());
        }
    }

    public static function toUser(int $userId, string $name, array $data = []): void
    {
        self::send("App.Models.User.{$userId}", $name, $data);
    }
}
