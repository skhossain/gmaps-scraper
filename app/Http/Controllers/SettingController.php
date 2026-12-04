<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\AppSettings;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        ], ['minDelay.between' => "Minimum delay must be between {$lo} and {$hi} seconds."]);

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
        foreach ($data as $key => $value) {
            Setting::put($key, trim((string) $value));
        }
        if ($data) {
            Audit::log('settings.update', details: $data);
        }

        return response()->json(['ok' => true, 'settings' => AppSettings::all()]);
    }
}
