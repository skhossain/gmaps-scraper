<?php

namespace App\Services\WhatsApp;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Google Meet times the team sets in advance (Bangladesh time) for the AI to offer customers. Each time is for
 * one customer: once a customer picks it, it is not offered again. A time is offered only until shortly before it
 * starts; with no time left the AI asks for the customer's preferred time and alerts the team instead.
 */
class MeetSlots
{
    public const KEY = 'meetSlots';

    public const MAX = 20;

    /** The format the times are stored and sent to Gemini in: Bangladesh time, to the minute. */
    public const FORMAT = 'Y-m-d\TH:i';

    /**
     * Every time set, soonest first.
     *
     * @return list<array{at: string, wa_id: ?string}>
     */
    public static function all(): array
    {
        return self::decode(Setting::get(self::KEY));
    }

    /**
     * The times the AI may offer now: not taken and not starting too soon.
     *
     * @return list<array{at: string, wa_id: null}>
     */
    public static function free(): array
    {
        return self::freeOf(self::all());
    }

    /**
     * The upcoming time(s) this customer has booked.
     *
     * @return list<string>
     */
    public static function bookedBy(string $waId): array
    {
        return array_values(array_map(fn (array $slot) => $slot['at'], array_filter(self::all(), fn (array $slot) => $slot['wa_id'] === $waId && self::time($slot['at'])->isFuture())));
    }

    /**
     * Gives the time to this customer, if it is still free. Another upcoming time they booked earlier is freed
     * (they changed the time). Returns the earlier time(s) given back.
     *
     * @return list<string>|null null when the time is gone (taken meanwhile, removed, or starting too soon)
     */
    public static function book(string $at, string $waId): ?array
    {
        return DB::transaction(function () use ($at, $waId) {
            $slots = self::decode(Setting::whereKey(self::KEY)->lockForUpdate()->value('value'));
            if (! in_array($at, array_column(self::freeOf($slots), 'at'), true)) {
                return null;
            }
            $released = [];
            foreach ($slots as &$slot) {
                if ($slot['at'] === $at) {
                    $slot['wa_id'] = $waId;
                } elseif ($slot['wa_id'] === $waId && self::time($slot['at'])->isFuture()) {
                    $slot['wa_id'] = null;
                    $released[] = $slot['at'];
                }
            }
            unset($slot);
            Setting::put(self::KEY, json_encode($slots));

            return $released;
        });
    }

    /**
     * Saves the list from the settings page. A time keeps the customer who booked it (even one booked after the page
     * was opened) unless the admin freed it; past times are dropped after a week.
     *
     * @param  list<array{at: string, free?: bool}>  $input
     */
    public static function replace(array $input): void
    {
        DB::transaction(function () use ($input) {
            $booked = collect(self::decode(Setting::whereKey(self::KEY)->lockForUpdate()->value('value')))->pluck('wa_id', 'at');
            $slots = collect($input)->map(fn (array $slot) => [
                'at' => self::time($slot['at'])->format(self::FORMAT),
                'free' => (bool) ($slot['free'] ?? false),
            ])->unique('at')->reject(fn (array $slot) => self::time($slot['at'])->lt(now()->subWeek()))
                ->map(fn (array $slot) => ['at' => $slot['at'], 'wa_id' => $slot['free'] ? null : ($booked[$slot['at']] ?? null)]);
            Setting::put(self::KEY, json_encode(self::sorted($slots->all())));
        });
    }

    /** "Thursday 17 December 2026, 4:00 PM" (Bangladesh time). */
    public static function label(string $at): string
    {
        return self::time($at)->format('l j F Y, g:i A');
    }

    public static function time(string $at): Carbon
    {
        return Carbon::parse($at, config('app.display_timezone'));
    }

    /**
     * @param  list<array{at: string, wa_id: ?string}>  $slots
     * @return list<array{at: string, wa_id: ?string}>
     */
    private static function freeOf(array $slots): array
    {
        $cutoff = now()->addMinutes((int) config('whatsapp.ai_reply.meet_notice_minutes'));

        return array_values(array_filter($slots, fn (array $slot) => $slot['wa_id'] === null && self::time($slot['at'])->gt($cutoff)));
    }

    /** @return list<array{at: string, wa_id: ?string}> */
    private static function decode(?string $json): array
    {
        $slots = collect(json_decode((string) $json, true) ?: [])
            ->filter(fn ($slot) => is_array($slot) && is_string($slot['at'] ?? null))
            ->map(fn (array $slot) => ['at' => $slot['at'], 'wa_id' => isset($slot['wa_id']) ? (string) $slot['wa_id'] : null]);

        return self::sorted($slots->all());
    }

    /**
     * @param  array<int, array{at: string, wa_id: ?string}>  $slots
     * @return list<array{at: string, wa_id: ?string}>
     */
    private static function sorted(array $slots): array
    {
        usort($slots, fn (array $a, array $b) => strcmp($a['at'], $b['at']));

        return array_values($slots);
    }
}
