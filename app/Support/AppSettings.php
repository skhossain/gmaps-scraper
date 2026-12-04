<?php

namespace App\Support;

use App\Models\Setting;

/** Typed access to the key/value settings (same keys as the old app, so imported values keep working). */
class AppSettings
{
    public const WHATSAPP_MODES = ['app', 'web'];
    public const DEFAULT_MIN_DELAY = 20;
    public const MIN_DELAY_RANGE = [10, 600];

    public static function all(): array
    {
        $s = Setting::allValues();
        $mode = $s['whatsappMode'] ?? 'web';

        return [
            'whatsappMode' => in_array($mode, self::WHATSAPP_MODES, true) ? $mode : 'web',
            'minDelay' => self::minDelay($s),
            'company' => $s['company'] ?? '',  // {company} in templates
            'contact' => $s['contact'] ?? '',  // {contact} in templates
            'freeEntryWindow' => self::freeEntryWindow($s),
        ];
    }

    /**
     * Meta's "free entry point" window: a customer who messaged us from a Click-to-WhatsApp ad and got our reply within
     * 24 hours can be sent templates free for up to 7 days. Admin on/off (default on).
     */
    public static function freeEntryWindow(?array $s = null): bool
    {
        return (($s ?? Setting::allValues())['freeEntryWindow'] ?? '1') !== '0';
    }

    /** Smallest delay allowed between two Maps listings (admin setting, default 20 s). */
    public static function minDelay(?array $s = null): int
    {
        $n = (int) (($s ?? Setting::allValues())['minDelay'] ?? self::DEFAULT_MIN_DELAY);

        return $n >= self::MIN_DELAY_RANGE[0] && $n <= self::MIN_DELAY_RANGE[1] ? $n : self::DEFAULT_MIN_DELAY;
    }

    /** The template a user sent with last stays selected for them. */
    public static function lastTemplateId(int $userId): ?int
    {
        $v = (int) Setting::get("lastTemplate:{$userId}");

        return $v ?: null;
    }
}
