<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\WhatsApp\MeetSlots;
use App\Support\AppSettings;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{
    /** WhatsApp mode, company and contact: templates.manage or settings.manage. Minimum delay: settings.manage. */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        [$lo, $hi] = AppSettings::MIN_DELAY_RANGE;
        $data = $request->validate([
            'whatsappMode' => ['sometimes', Rule::in(AppSettings::WHATSAPP_MODES)],
            'company' => ['sometimes', 'nullable', 'string', 'max:100'],
            'contact' => ['sometimes', 'nullable', 'string', 'max:300'],
            'minDelay' => ['sometimes', 'integer', "between:{$lo},{$hi}"],
            'freeEntryWindow' => ['sometimes', 'boolean'],
            'aiReply' => ['sometimes', 'boolean'],
            'aiMedia' => ['sometimes', 'boolean'],
            'aiPricing' => ['sometimes', 'boolean'],
            'geminiKey' => ['sometimes', 'nullable', 'string', 'max:200'], // empty: forget the saved key (.env is used again)
            'geminiModel' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-z0-9.\-]+$/'],
            'aiLinks' => ['sometimes', 'array'],
            'aiLinks.*' => ['array:demo,video'],
            'aiLinks.*.*' => ['nullable', 'url:http,https', 'max:500'],
            'meetSlots' => ['sometimes', 'array', 'max:'.MeetSlots::MAX],
            'meetSlots.*.at' => ['required', 'date_format:'.MeetSlots::FORMAT],
            'meetSlots.*.free' => ['sometimes', 'boolean'],
        ], [
            'minDelay.between' => "Minimum delay must be between {$lo} and {$hi} seconds.",
            'aiLinks.*.*.url' => 'Each demo / video link must be a full link starting with https://',
            'meetSlots.max' => 'At most '.MeetSlots::MAX.' Meet times.',
        ]);

        if (array_intersect_key($data, array_flip(['whatsappMode', 'company', 'contact']))) {
            abort_unless($user->hasPermission('templates.manage', 'settings.manage'), 403, 'You do not have permission to change these settings.');
        }
        if (array_key_exists('minDelay', $data)) {
            abort_unless($user->hasPermission('settings.manage'), 403, 'You do not have permission to change the minimum delay.');
        }
        if (array_key_exists('freeEntryWindow', $data)) {
            abort_unless($user->hasPermission('settings.manage'), 403, 'Only an admin can change the free entry-point window.');
            $data['freeEntryWindow'] = $data['freeEntryWindow'] ? '1' : '0';
        }
        if (array_intersect_key($data, array_flip(['aiReply', 'aiMedia', 'aiPricing', 'geminiKey', 'geminiModel', 'aiLinks', 'meetSlots']))) {
            abort_unless($user->hasPermission('settings.manage'), 403, 'Only an admin can change the AI reply settings.');
        }
        foreach (['aiReply', 'aiMedia', 'aiPricing'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $data[$flag] ? '1' : '0';
            }
        }
        $audit = [];
        if (array_key_exists('meetSlots', $data)) {
            MeetSlots::replace($data['meetSlots']);
            $audit['meetSlots'] = array_column($data['meetSlots'], 'at');
            unset($data['meetSlots']);
        }
        if (array_key_exists('aiLinks', $data)) {
            $data['aiLinks'] = json_encode($this->links($data['aiLinks']), JSON_UNESCAPED_SLASHES);
        }
        $audit = [...$data, ...$audit];
        if (array_key_exists('geminiKey', $data)) {
            $key = trim((string) $data['geminiKey']);
            $data['geminiKey'] = $key === '' ? '' : Crypt::encryptString($key);
            $audit['geminiKey'] = $key === '' ? 'removed' : 'changed'; // the key never goes into the log
        }
        foreach ($data as $key => $value) {
            Setting::put($key, trim((string) $value));
        }
        if ($audit) {
            Audit::log('settings.update', details: $audit);
        }

        return response()->json(['ok' => true, 'settings' => AppSettings::all()]);
    }

    /**
     * The demo / video links per business type, without the empty ones.
     *
     * @param  array<string, array{demo?: ?string, video?: ?string}>  $links
     * @return array<string, array{demo?: string, video?: string}>
     */
    private function links(array $links): array
    {
        return collect($links)->filter(fn ($v, $type) => preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $type))
            ->map(fn (array $pair) => array_filter(array_map(fn ($url) => trim((string) $url), $pair)))
            ->filter()->all();
    }
}
