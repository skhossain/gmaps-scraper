<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\WaConversation;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\KnowledgeBase;
use App\Services\WhatsApp\MeetSlots;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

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
            'aiReply' => self::aiReplyEnabled($s),
            'aiMedia' => self::aiMediaEnabled($s),
            'aiPricing' => self::aiPricingEnabled($s),
            'geminiKeyHint' => ($key = self::geminiKey($s)) ? '…'.substr($key, -4) : null, // never the key itself
            'geminiModel' => self::geminiModel($s),
            'aiKnowledgeFound' => $found = is_file(config('whatsapp.ai_reply.knowledge_file')),
            'aiBusinessTypes' => $found ? KnowledgeBase::load()->labels() : [],
            'aiLinks' => self::aiLinks($s),
            'meetSlots' => self::meetSlots(),
        ];
    }

    /**
     * The demo and video presentation links per business type, for the AI to send.
     *
     * @return array<string, array{demo?: string, video?: string}>
     */
    public static function aiLinks(?array $s = null): array
    {
        $links = json_decode(($s ?? Setting::allValues())['aiLinks'] ?? '', true);

        return is_array($links) ? $links : [];
    }

    /**
     * The Google Meet times for the settings page, with who booked them.
     *
     * @return list<array{at: string, wa_id: ?string, name: ?string, past: bool}>
     */
    private static function meetSlots(): array
    {
        $slots = MeetSlots::all();
        $names = WaConversation::whereIn('wa_id', array_filter(array_column($slots, 'wa_id')))->get()
            ->mapWithKeys(fn (WaConversation $c) => [$c->wa_id => Inbox::present($c)['business_name'] ?? $c->name]);

        return array_map(fn (array $slot) => [...$slot, 'name' => $names[$slot['wa_id']] ?? null, 'past' => MeetSlots::time($slot['at'])->isPast()], $slots);
    }

    /** AI replies on/off: the admin's switch, or AI_REPLY_ENABLED until it was used. */
    public static function aiReplyEnabled(?array $s = null): bool
    {
        $v = ($s ?? Setting::allValues())['aiReply'] ?? null;

        return $v === null ? (bool) config('whatsapp.ai_reply.enabled') : $v === '1';
    }

    /** Whether the AI also gets customers' voice notes, photos and PDFs (admin on/off, default on). */
    public static function aiMediaEnabled(?array $s = null): bool
    {
        return (($s ?? Setting::allValues())['aiMedia'] ?? '1') !== '0';
    }

    /** Whether the AI tells prices and bargains (admin on/off, default on); off: price questions go to the team. */
    public static function aiPricingEnabled(?array $s = null): bool
    {
        return (($s ?? Setting::allValues())['aiPricing'] ?? '1') !== '0';
    }

    /** The Google AI Studio key saved from the settings page (stored encrypted), else GEMINI_API_KEY. */
    public static function geminiKey(?array $s = null): ?string
    {
        $stored = ($s ?? Setting::allValues())['geminiKey'] ?? '';
        if ($stored !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (DecryptException) {
                // APP_KEY changed: fall back to .env
            }
        }

        return config('services.gemini.key') ?: null;
    }

    public static function geminiModel(?array $s = null): string
    {
        return (($s ?? Setting::allValues())['geminiModel'] ?? '') ?: config('services.gemini.model');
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
