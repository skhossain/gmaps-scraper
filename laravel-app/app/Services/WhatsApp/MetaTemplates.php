<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\Setting;

/**
 * Templates approved by Meta (the only messages allowed outside the 24-hour window).
 * Our templates use {name}; Meta's use {{1}}. When we submit one, we remember which field each {{n}} is
 * (setting "metaTpl:<name>:<language>"), so bulk sending and the inbox can fill them in.
 */
class MetaTemplates
{
    /** Fields a template may use, with sample values Meta requires for review. */
    public const SAMPLE = [
        'name' => 'Rahman Tiles', 'phone' => '01712345678', 'address' => 'House 12, Road 4, Dhanmondi', 'business_type' => 'Tiles showroom',
        'district' => 'Dhaka', 'thana' => 'Dhanmondi', 'map_url' => 'https://maps.google.com/example', 'company' => 'Example Ltd', 'contact' => '01700000000',
    ];

    public function __construct(private WhatsAppClient $client) {}

    /** "Hello {name}, from {company}" -> ['text' => 'Hello {{1}}, from {{2}}', 'fields' => ['name', 'company'], 'examples' => [...]] */
    public static function toMetaBody(string $body): array
    {
        $fields = [];
        $text = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$fields) {
            if (! array_key_exists($m[1], self::SAMPLE)) {
                throw new WhatsAppException("Unknown placeholder {{$m[1]}}. Allowed: ".implode(', ', array_keys(self::SAMPLE)).'.');
            }
            $fields[] = $m[1];

            return '{{'.count($fields).'}}';
        }, $body);
        if (preg_match('/^\s*\{\{/', $text) || preg_match('/\}\}\s*$/', $text)) {
            throw new WhatsAppException('Meta does not allow a variable at the very start or end of the message. Add some text before/after it.');
        }
        if (preg_match('/\}\}\s*\{\{/', $text)) {
            throw new WhatsAppException('Meta does not allow two variables right next to each other. Put text between them.');
        }
        if (mb_strlen($text) > 1024) {
            throw new WhatsAppException('Meta allows at most 1024 characters.');
        }

        return ['text' => $text, 'fields' => $fields, 'examples' => array_map(fn ($f) => self::SAMPLE[$f], $fields)];
    }

    public function submit(string $name, string $language, string $category, string $body): array
    {
        ['text' => $text, 'fields' => $fields, 'examples' => $examples] = self::toMetaBody($body);
        $component = ['type' => 'BODY', 'text' => $text] + ($fields ? ['example' => ['body_text' => [$examples]]] : []);
        $res = $this->client->waba('message_templates', ['name' => $name, 'language' => $language, 'category' => $category, 'components' => [$component]], 'POST');
        Setting::put("metaTpl:{$name}:{$language}", json_encode($fields));

        return ['id' => $res['id'] ?? null, 'status' => $res['status'] ?? null, 'fields' => $fields];
    }

    /** All templates in the WhatsApp Business Account, with our field mapping where we know it. */
    public function list(): array
    {
        $res = $this->client->waba('message_templates?fields=name,language,status,category,components&limit=200');
        $settings = Setting::allValues();

        return array_map(function ($t) use ($settings) {
            $components = $t['components'] ?? [];
            $body = collect($components)->firstWhere('type', 'BODY')['text'] ?? '';

            return [
                'name' => $t['name'], 'language' => $t['language'], 'status' => $t['status'], 'category' => $t['category'] ?? null,
                'body' => $body,
                'variables' => preg_match_all('/\{\{\d+\}\}/', $body),
                'params' => json_decode($settings["metaTpl:{$t['name']}:{$t['language']}"] ?? 'null', true),
                // Media headers and buttons need extra parameters this app does not send yet.
                'hasMedia' => collect($components)->contains(fn ($c) => ($c['type'] === 'HEADER' && ($c['format'] ?? 'TEXT') !== 'TEXT') || $c['type'] === 'BUTTONS'),
            ];
        }, $res['data'] ?? []);
    }
}
