<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only health check of the WhatsApp Cloud API setup. Sends no messages and changes nothing at Meta.
 * With --url it also tests our own webhook endpoint at that address (verify handshake + a signed, empty POST).
 */
class WhatsAppCheck extends Command
{
    protected $signature = 'crm:whatsapp-check {--url= : Public base URL of this app to test the webhook (e.g. https://crm.example.com)}';

    protected $description = 'Check the WhatsApp API token, number, templates, webhook and calling settings (read-only)';

    private int $failures = 0;

    public function handle(): int
    {
        $c = config('whatsapp');
        $base = 'https://graph.facebook.com/'.$c['api_version'].'/';
        $get = fn (string $path, array $query = [], ?string $token = null) => Http::withToken($token ?? (string) $c['token'])
            ->acceptJson()->timeout(20)->get($base.$path, $query);

        $this->line('<options=bold>1. .env</>');
        foreach (['token' => 'WHATSAPP_TOKEN', 'phone_number_id' => 'WHATSAPP_PHONE_NUMBER_ID', 'business_account_id' => 'WHATSAPP_BUSINESS_ACCOUNT_ID',
            'verify_token' => 'WHATSAPP_VERIFY_TOKEN', 'app_secret' => 'WHATSAPP_APP_SECRET'] as $key => $env) {
            $this->result(filled($c[$key]), $env, filled($c[$key]) ? 'set' : 'EMPTY');
        }
        if (! filled($c['token']) || ! filled($c['phone_number_id'])) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line('<options=bold>2. Token</>');
        $app = $this->try(fn () => $get('app')->throw()->json());
        $this->result((bool) $app, 'Token accepted by Meta', $app ? "app: {$app['name']} ({$app['id']})" : '');
        $appToken = $app && filled($c['app_secret']) ? $app['id'].'|'.$c['app_secret'] : null;
        if ($appToken) {
            $dbg = $this->try(fn () => $get('debug_token', ['input_token' => $c['token']], $appToken)->throw()->json('data'));
            $this->result((bool) $dbg, 'WHATSAPP_APP_SECRET belongs to this app', $dbg ? '' : 'wrong secret: webhooks would be rejected (401)');
            if ($dbg) {
                $expires = ($dbg['expires_at'] ?? 0) ? gmdate('Y-m-d H:i', $dbg['expires_at']).' UTC' : 'never';
                $this->result($dbg['is_valid'] ?? false, 'Token valid', "type: {$dbg['type']}, expires: {$expires}");
                if (($dbg['expires_at'] ?? 0) > 0) {
                    $this->warn('   A temporary token stops working soon: use a System User token that never expires.');
                }
                $scopes = $dbg['scopes'] ?? [];
                foreach (['whatsapp_business_messaging', 'whatsapp_business_management'] as $s) {
                    $this->result(in_array($s, $scopes, true), "Permission {$s}");
                }
            }
        }

        $this->newLine();
        $this->line('<options=bold>3. Phone number</>');
        $num = $this->try(fn () => $get($c['phone_number_id'], ['fields' => 'display_phone_number,verified_name,quality_rating,status,name_status,code_verification_status,messaging_limit_tier,platform_type,account_mode'])->throw()->json());
        $this->result((bool) $num, 'WHATSAPP_PHONE_NUMBER_ID found');
        if ($num) {
            foreach (['display_phone_number' => 'Number', 'verified_name' => 'Name', 'status' => 'Status', 'name_status' => 'Name approval',
                'quality_rating' => 'Quality', 'messaging_limit_tier' => 'Daily limit', 'platform_type' => 'Platform', 'account_mode' => 'Mode'] as $k => $label) {
                $this->line(sprintf('   %-14s %s', $label, $num[$k] ?? '-'));
            }
            $this->result(($num['platform_type'] ?? '') === 'CLOUD_API', 'Registered on the Cloud API', $num['platform_type'] ?? '');
            if (($num['quality_rating'] ?? '') === 'RED') {
                $this->warn('   Quality is RED: Meta may limit sending.');
            }
        }

        $this->newLine();
        $this->line('<options=bold>4. Business account, templates, webhook subscription</>');
        if (filled($c['business_account_id'])) {
            $waba = $this->try(fn () => $get($c['business_account_id'], ['fields' => 'name,account_review_status'])->throw()->json());
            $this->result((bool) $waba, 'WHATSAPP_BUSINESS_ACCOUNT_ID found', $waba ? "{$waba['name']}, review: ".($waba['account_review_status'] ?? '-') : '');
            $tpl = $this->try(fn () => $get($c['business_account_id'].'/message_templates', ['fields' => 'name,status,language', 'limit' => 200])->throw()->json('data'));
            if (is_array($tpl)) {
                $by = collect($tpl)->countBy('status')->map(fn ($n, $s) => "{$s} {$n}")->join(', ');
                $this->result(true, 'Templates readable', count($tpl).' total'.($by ? ": {$by}" : ''));
            } else {
                $this->result(false, 'Templates readable');
            }
            $subs = $this->try(fn () => $get($c['business_account_id'].'/subscribed_apps')->throw()->json('data'));
            $ids = collect($subs ?? [])->map(fn ($s) => $s['whatsapp_business_api_data']['id'] ?? null)->filter()->all();
            $ok = $app && in_array($app['id'], $ids, true);
            $others = collect($subs ?? [])->pluck('whatsapp_business_api_data.name')->filter()->join(', ');
            $this->result($ok, 'App subscribed to the business account', $ok ? '' : 'Meta sends this app no webhooks. Subscribed: '.($others ?: 'none'));
        }

        if ($app && $appToken) {
            $cfg = $this->try(fn () => collect($get($app['id'].'/subscriptions', [], $appToken)->throw()->json('data'))->firstWhere('object', 'whatsapp_business_account'));
            $this->result((bool) $cfg, 'Webhook configured in the Meta app');
            if ($cfg) {
                $fields = collect($cfg['fields'] ?? [])->pluck('name')->all();
                $this->line('   Callback URL   '.($cfg['callback_url'] ?? '-'));
                $this->result($cfg['active'] ?? false, 'Webhook active');
                $this->result(in_array('messages', $fields, true), 'Field "messages" subscribed');
                $this->result(in_array('calls', $fields, true), 'Field "calls" subscribed', 'needed for incoming calls');
            }
        }

        $this->newLine();
        $this->line('<options=bold>5. Calling</>');
        $settings = $this->try(fn () => $get($c['phone_number_id'].'/settings')->throw()->json());
        $calling = $settings['calling'] ?? null;
        $this->result(($calling['status'] ?? '') === 'ENABLED', 'Calling enabled on the number',
            $calling ? 'status: '.($calling['status'] ?? '-').', call icon: '.($calling['call_icon_visibility'] ?? '-') : 'not available (Inbox → Calls → "Enable calling")');

        if ($url = rtrim((string) $this->option('url'), '/')) {
            $this->newLine();
            $this->line("<options=bold>6. Our webhook at {$url}/webhooks/whatsapp</>");
            $res = $this->try(fn () => Http::timeout(15)->get($url.'/webhooks/whatsapp', ['hub.mode' => 'subscribe', 'hub.verify_token' => $c['verify_token'], 'hub.challenge' => 'check123']));
            $this->result($res && $res->body() === 'check123', 'Verify handshake (what Meta does when you save the URL)', $res ? 'HTTP '.$res->status() : 'unreachable');
            $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => []]);
            $res = $this->try(fn () => Http::timeout(15)->withHeaders(['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, (string) $c['app_secret'])])
                ->withBody($body, 'application/json')->post($url.'/webhooks/whatsapp'));
            $this->result($res && $res->status() === 200, 'Signed POST accepted (empty, changes nothing)', $res ? 'HTTP '.$res->status() : 'unreachable');
        }

        $this->newLine();
        $this->failures ? $this->error("{$this->failures} check(s) failed.") : $this->info('All checks passed.');

        return $this->failures ? self::FAILURE : self::SUCCESS;
    }

    private function result(bool $ok, string $label, string $detail = ''): void
    {
        $this->failures += $ok ? 0 : 1;
        $this->line(($ok ? '   <fg=green>✓</> ' : '   <fg=red>✗</> ').$label.($detail !== '' ? "  <fg=gray>{$detail}</>" : ''));
    }

    /** Runs a Meta request; on failure prints Meta's error message and returns null. */
    private function try(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            $msg = method_exists($e, 'response') && $e->response ? ($e->response->json('error.message') ?? $e->getMessage()) : $e->getMessage();
            $this->line('   <fg=yellow>Meta: '.str($msg)->limit(160).'</>');

            return null;
        }
    }
}
