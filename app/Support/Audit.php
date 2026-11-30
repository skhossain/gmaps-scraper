<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Writes one line to the activity log. Never throws: a failed log line must not break the action itself.
 *
 *   Audit::log('user.create', target: ['user', $user->id], details: ['username' => $user->username]);
 */
class Audit
{
    /**
     * @param  array{0: string, 1: int|string}|null  $target  [type, id], e.g. ['business', 123] or ['wa', '8801...']
     * @param  User|null  $user  defaults to the signed-in user; pass $asSystem = true for webhook/system events
     */
    public static function log(string $action, ?array $target = null, ?array $details = null, ?User $user = null,
        ?string $username = null, bool $asSystem = false): void
    {
        try {
            $user ??= $asSystem ? null : auth()->user();
            AuditLog::create([
                'user_id' => $user?->id,
                'username' => $user?->username ?? $username,
                'action' => $action,
                'target_type' => $target[0] ?? null,
                'target_id' => isset($target[1]) ? (string) $target[1] : null,
                'details' => $details,
                'ip' => $asSystem ? null : request()?->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit log write failed: '.$e->getMessage());
        }
    }
}
