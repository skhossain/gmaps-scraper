<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\BulkRun;
use App\Models\ContactNote;
use App\Models\Message;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use App\Services\WhatsApp\MetaTemplates;
use App\Exceptions\WhatsAppException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Everything Meta-facing is faked with Http::fake(); nothing is sent to WhatsApp. */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.token' => 'TOKEN', 'whatsapp.phone_number_id' => 'PNID', 'whatsapp.business_account_id' => 'WABA',
            'whatsapp.verify_token' => 'verify-me', 'whatsapp.app_secret' => self::SECRET]);
        Sleep::fake();
    }

    private function user(array $perms, string $role = 'user'): User
    {
        static $n = 0;

        return User::create(['username' => 'w'.++$n, 'password' => 'Secret-123', 'role' => $role, 'permissions' => $perms]);
    }

    private function biz(array $a = []): Business
    {
        static $n = 0;
        $n++;

        return Business::create(['name' => "Shop {$n}", 'phone' => '0171'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'map_url' => "https://m/{$n}", ...$a]);
    }

    private function webhook(array $value, ?string $secret = self::SECRET)
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);
        $headers = ['Content-Type' => 'application/json'] + ($secret ? ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret)] : []);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function incoming(string $from, string $id, string $text, ?int $ts = null): array
    {
        return ['contacts' => [['profile' => ['name' => 'Rahim'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) ($ts ?? time()), 'type' => 'text', 'text' => ['body' => $text]]]];
    }

    /* ---------- webhook ---------- */

    public function test_webhook_verification(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();
    }

    public function test_webhook_rejects_bad_signatures(): void
    {
        $this->webhook($this->incoming('8801712345678', 'wamid.1', 'hi'), 'wrong-secret')->assertStatus(401);
        $this->webhook($this->incoming('8801712345678', 'wamid.1', 'hi'), null)->assertStatus(401);
        config(['whatsapp.app_secret' => '']);
        $this->webhook($this->incoming('8801712345678', 'wamid.1', 'hi'))->assertStatus(500);
        $this->assertSame(0, WaChatMessage::count());
    }

    public function test_incoming_message_lands_in_inbox_and_crm_once(): void
    {
        $b = $this->biz(['phone' => '01712-345678']); // saved in local format
        $this->webhook($this->incoming('8801712345678', 'wamid.A', 'Price koto?'))->assertOk();
        $this->webhook($this->incoming('8801712345678', 'wamid.A', 'Price koto?'))->assertOk(); // Meta retry

        $conv = WaConversation::find('8801712345678');
        $this->assertSame($b->id, $conv->business_id);
        $this->assertSame('Rahim', $conv->name);
        $this->assertSame(1, $conv->unread);
        $this->assertTrue($conv->windowOpen());
        $this->assertSame(1, WaChatMessage::count());
        $this->assertSame('Reply from Rahim: Price koto?', ContactNote::first()->note);
        $this->assertNotNull($b->fresh()->last_activity);
    }

    public function test_old_message_does_not_open_the_window(): void
    {
        $this->webhook($this->incoming('8801812345678', 'wamid.old', 'hello', time() - 2 * 86400));
        $this->assertFalse(WaConversation::find('8801812345678')->windowOpen());
    }

    public function test_delivery_statuses(): void
    {
        $b = $this->biz(['no_whatsapp' => true]);
        $m = Message::create(['business_id' => $b->id, 'channel' => 'whatsapp', 'body' => 'x', 'status' => 'sent', 'sent_at' => now(), 'wa_message_id' => 'wamid.S']);
        $this->webhook(['statuses' => [['id' => 'wamid.S', 'status' => 'delivered', 'recipient_id' => '1']]]);
        $this->assertFalse($b->fresh()->no_whatsapp); // proof the number has WhatsApp

        $this->webhook(['statuses' => [['id' => 'wamid.S', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Undeliverable']]]]]);
        $this->assertTrue($b->fresh()->no_whatsapp);
        $this->assertSame('draft', $m->fresh()->status);
        $this->assertStringContainsString('marked as no WhatsApp', ContactNote::first()->note);
    }

    /* ---------- inbox ---------- */

    public function test_free_text_needs_the_24_hour_window(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
        $agent = $this->user(['inbox.view', 'inbox.send']);
        $this->actingAs($agent)->postJson('/api/inbox/01712345678/messages', ['text' => 'Hi'])->assertStatus(400)->assertJsonPath('message', fn ($m) => str_contains($m, '24-hour'));
        Http::assertNothingSent();

        $b = $this->biz(['phone' => '01712345678']);
        $this->webhook($this->incoming('8801712345678', 'wamid.IN', 'hello'));
        $this->actingAs($agent)->postJson('/api/inbox/01712345678/messages', ['text' => 'Hi, here is our price'])
            ->assertOk()->assertJsonPath('message.status', 'sent')->assertJsonPath('message.user.username', $agent->username);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.facebook.com/v26.0/PNID/messages'
            && $r['to'] === '8801712345678' && $r['text']['body'] === 'Hi, here is our price' && $r->hasHeader('Authorization', 'Bearer TOKEN'));
        $this->assertSame('wamid.OUT', Message::where('business_id', $b->id)->value('wa_message_id')); // CRM log too
        $this->assertTrue(AuditLog::where('action', 'wa.send')->exists());
    }

    public function test_template_send_and_permissions(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.T']]])]);
        $viewer = $this->user(['inbox.view']);
        $this->actingAs($viewer)->postJson('/api/inbox/8801712345678/messages', ['text' => 'x'])->assertForbidden();

        // Free replies only: a template is a paid message.
        $free = $this->user(['inbox.view', 'inbox.send']);
        $this->actingAs($free)->postJson('/api/inbox/8801712345678/messages', ['template' => ['name' => 'offer_1', 'language' => 'bn']])
            ->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'paid'));
        $this->actingAs($free)->getJson('/api/whatsapp/templates')->assertForbidden();
        Http::assertNothingSent();

        $agent = $this->user(['inbox.view', 'inbox.send', 'whatsapp.paid']);
        $this->actingAs($agent)->postJson('/api/inbox/8801712345678/messages', ['template' => ['name' => 'offer_1', 'language' => 'bn', 'params' => ["Rahim\nTiles"], 'preview' => 'Hello Rahim Tiles']])
            ->assertOk()->assertJsonPath('message.body', 'Hello Rahim Tiles');
        Http::assertSent(fn (HttpRequest $r) => $r['template']['name'] === 'offer_1' && $r['template']['components'][0]['parameters'][0]['text'] === 'Rahim Tiles');

        $this->actingAs($agent)->getJson('/api/inbox/conversations')->assertJsonPath('conversations.0.last_preview', 'You: Hello Rahim Tiles');
        $this->actingAs($agent)->getJson('/api/inbox/8801712345678?after=0')->assertJsonCount(1, 'messages');
    }

    public function test_meta_errors_are_shown(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]], 401)]);
        $this->actingAs($this->user(['inbox.view', 'inbox.send', 'whatsapp.paid']))
            ->postJson('/api/inbox/8801712345678/messages', ['template' => ['name' => 'x', 'language' => 'en']])
            ->assertStatus(502)->assertJsonPath('message', 'Invalid OAuth access token');
    }

    public function test_media_is_proxied_safely(): void
    {
        Http::fake([
            'graph.facebook.com/v26.0/MEDIA1' => Http::response(['url' => 'https://lookaside.example/file', 'mime_type' => 'image/jpeg']),
            'lookaside.example/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        WaConversation::create(['wa_id' => '8801712345678']);
        $m = WaChatMessage::create(['wa_id' => '8801712345678', 'direction' => 'in', 'type' => 'image', 'media_id' => 'MEDIA1']);
        $res = $this->actingAs($this->user(['inbox.view']))->get("/api/inbox/media/{$m->id}");
        $res->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('JPEGDATA', $res->getContent());
        $this->assertStringContainsString("default-src 'none'", $res->headers->get('Content-Security-Policy'));
    }

    /* ---------- bulk ---------- */

    public function test_bulk_sends_skips_and_logs(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.1']]])
            ->push(['error' => ['message' => 'Undeliverable', 'code' => 131026]], 400)
            ->push(['messages' => [['id' => 'wamid.3']]])]);
        Setting::put('company', 'Probal');
        $a = $this->biz(['name' => 'A']);
        $b = $this->biz(['name' => 'B']);
        $c = $this->biz(['name' => 'C']);
        $this->biz(['name' => 'NoWa', 'no_whatsapp' => true]);
        $this->biz(['name' => 'Off', 'active' => false]);
        $done = $this->biz(['name' => 'AlreadySent']);
        Message::create(['business_id' => $done->id, 'channel' => 'whatsapp', 'body' => 'x', 'status' => 'sent']);

        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->postJson('/api/bulk/preview', ['filters' => [], 'skipSent' => true])->assertJsonPath('total', 3);
        $this->actingAs($admin)->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hello {name} from {company}', 'skipSent' => true, 'delayMs' => 300])
            ->assertOk()->assertJsonPath('total', 3);

        $run = BulkRun::first(); // the queue runs synchronously in tests
        $this->assertSame(['done', 2, 1], [$run->status, $run->sent, $run->failed]);
        $this->assertTrue($b->fresh()->no_whatsapp); // 131026 marks the number
        $this->assertSame('Hello C from Probal', Message::where('business_id', $c->id)->value('body')); // newest first
        Http::assertSentCount(3);
        Sleep::assertSlept(fn ($d) => (int) $d->totalMilliseconds === 300, 2); // the gap between the 3 messages
    }

    public function test_bulk_stops_on_fatal_error_and_one_at_a_time(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Token expired', 'code' => 190]], 401)]);
        foreach (range(1, 3) as $i) {
            $this->biz();
        }
        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->postJson('/api/bulk/start', ['mode' => 'template', 'template' => ['name' => 'offer', 'language' => 'en', 'params' => ['name']]])->assertOk();
        $run = BulkRun::first();
        $this->assertSame('failed', $run->status);
        $this->assertSame('Stopped: Token expired', $run->stop_reason);
        Http::assertSentCount(1); // did not burn through the list

        BulkRun::create(['mode' => 'text', 'text' => 'x', 'filters' => [], 'delay_ms' => 300, 'settings' => [], 'recipient_ids' => [1], 'total' => 1, 'status' => 'running']);
        $this->actingAs($admin)->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hi'])->assertJsonValidationErrors('mode');
        $this->actingAs($this->user(['inbox.send']))->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hi'])->assertForbidden();
        // bulk alone is not enough: mass sending is paid
        $this->actingAs($this->user(['bulk.send']))->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hi'])->assertForbidden();
    }

    public function test_long_bulk_runs_continue_in_slices(): void
    {
        config(['whatsapp.bulk.run_seconds' => 0]); // every slice sends one message, then queues the next
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.x']]])]);
        foreach (range(1, 4) as $i) {
            $this->biz();
        }
        $this->actingAs($this->user([], 'admin'))->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hi {name}'])->assertOk();
        $this->assertSame(['done', 4, 4], [BulkRun::first()->status, BulkRun::first()->sent, BulkRun::first()->position]);
        Http::assertSentCount(4); // nobody got a second message
    }

    /* ---------- Meta templates ---------- */

    public function test_meta_template_conversion_rules(): void
    {
        $r = MetaTemplates::toMetaBody('Hello {name}, call {contact} today');
        $this->assertSame('Hello {{1}}, call {{2}} today', $r['text']);
        $this->assertSame(['name', 'contact'], $r['fields']);
        foreach (['{name} hello', 'hello {name}', 'Hi {name}{phone} x', 'Hi {unknown} x'] as $bad) {
            try {
                MetaTemplates::toMetaBody($bad);
                $this->fail("Accepted: {$bad}");
            } catch (WhatsAppException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_submit_to_meta_remembers_the_fields(): void
    {
        Http::fake([
            'graph.facebook.com/v26.0/WABA/message_templates' => Http::response(['id' => '99', 'status' => 'PENDING']),
            'graph.facebook.com/v26.0/WABA/message_templates?*' => Http::response(['data' => [
                ['name' => 'shop_offer', 'language' => 'bn', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}} from {{2}}.']]],
            ]]),
        ]);
        $t = Template::create(['title' => 'Offer', 'body' => 'Hi {name} from {company}.']);
        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->postJson("/api/templates/{$t->id}/submit-meta", ['name' => 'shop_offer', 'language' => 'bn', 'category' => 'MARKETING'])
            ->assertOk()->assertJsonPath('status', 'PENDING');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r['components'][0]['text'] === 'Hi {{1}} from {{2}}.'
            && $r['components'][0]['example']['body_text'][0] === ['Rahman Tiles', 'Example Ltd']);
        $this->actingAs($admin)->getJson('/api/whatsapp/templates')->assertJsonPath('templates.0.params', ['name', 'company'])->assertJsonPath('templates.0.variables', 2);
    }
}
