<?php

namespace Tests\Feature;

use App\Events\RealtimeEvent;
use App\Jobs\ExpireCall;
use App\Jobs\SendPush;
use App\Models\PushSubscription;
use App\Models\Setting;
use App\Models\User;
use App\Models\WaCall;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use App\Services\Push;
use App\Services\WhatsApp\Calls;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** WhatsApp calling. Meta is faked (Http::fake), realtime events are captured (Event::fake). */
class CallsTest extends TestCase
{
    use RefreshDatabase;

    private const SDP = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.token' => 'TOKEN', 'whatsapp.phone_number_id' => 'PNID', 'whatsapp.app_secret' => 'secret']);
        Event::fake([RealtimeEvent::class]);
        Queue::fake(); // keeps the delayed ExpireCall job from running at once
    }

    private function user(array $perms, string $name): User
    {
        return User::create(['username' => $name, 'password' => 'Secret-123', 'role' => 'user', 'permissions' => $perms]);
    }

    private function webhook(array $value)
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'calls', 'value' => $value]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret')]), $body);
    }

    private function ring(string $id = 'wacid.1'): void
    {
        $this->webhook(['contacts' => [['profile' => ['name' => 'Rahim'], 'wa_id' => '8801712345678']],
            'calls' => [['id' => $id, 'from' => '8801712345678', 'to' => '880100', 'event' => 'connect', 'direction' => 'USER_INITIATED',
                'session' => ['sdp_type' => 'offer', 'sdp' => self::SDP]]]])->assertOk();
    }

    private function sent(string $name, ?string $channel = null): bool
    {
        return Event::dispatched(RealtimeEvent::class, fn ($e) => $e->name === $name && (! $channel || in_array($channel, $e->channels, true)))->isNotEmpty();
    }

    public function test_incoming_call_rings_and_first_answer_wins(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $a = $this->user(['calls.receive'], 'agent_a');
        $b = $this->user(['calls.receive'], 'agent_b');
        PushSubscription::create(['user_id' => $a->id, 'kind' => 'fcm', 'endpoint' => 'token-a']);

        $this->ring();
        $this->assertSame('ringing', WaCall::first()->status);
        $this->assertTrue($this->sent('call.incoming', 'calls'));
        Queue::assertPushed(ExpireCall::class);
        Queue::assertPushed(SendPush::class, fn ($j) => $j->msg['urgent'] && $j->msg['title'] === 'Incoming WhatsApp call');

        $this->actingAs($a)->getJson('/api/calls/ringing')->assertJsonPath('calls.0.name', 'Rahim');
        $this->actingAs($a)->getJson('/api/calls/wacid.1/offer')->assertJsonPath('sdp', self::SDP);
        $this->actingAs($a)->postJson('/api/calls/wacid.1/answer', ['sdp' => 'v=0 answer'])->assertOk();
        $this->actingAs($b)->postJson('/api/calls/wacid.1/answer', ['sdp' => 'v=0 answer'])->assertStatus(400); // too late

        $actions = Http::recorded()->map(fn ($r) => $r[0]['action'])->all();
        $this->assertSame(['pre_accept', 'accept'], $actions); // only agent A reached Meta
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'accept' && $r['session']['sdp'] === 'v=0 answer');
        $this->assertSame(['accepted', $a->id], [WaCall::first()->status, WaCall::first()->user_id]);
        $this->assertTrue($this->sent('call.claimed'));

        // Meta ends the call with the real duration; a chat line is written.
        $this->webhook(['calls' => [['id' => 'wacid.1', 'from' => '8801712345678', 'event' => 'terminate', 'status' => 'COMPLETED', 'duration' => 95]]]);
        $this->assertSame(['completed', 95], [WaCall::first()->status, WaCall::first()->duration]);
        $this->assertSame('Incoming call 1:35 (agent_a)', WaChatMessage::where('direction', 'system')->value('body'));
    }

    public function test_claim_first_loser_is_told_who_and_cannot_end_the_call_even_as_admin(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $a = $this->user(['calls.receive'], 'agent_a');
        $b = $this->user(['calls.receive'], 'agent_b');
        $this->ring();

        $this->actingAs($a)->postJson('/api/calls/wacid.1/claim')->assertOk()->assertJsonPath('sdp', self::SDP);
        $this->assertTrue($this->sent('call.claimed', 'calls'));
        $this->actingAs($b)->postJson('/api/calls/wacid.1/claim')->assertStatus(400)->assertJsonPath('message', 'Answered by agent_a.');
        $this->actingAs($b)->postJson('/api/calls/wacid.1/answer', ['sdp' => 'v=0 x'])->assertStatus(400);
        $this->actingAs($a)->postJson('/api/calls/wacid.1/answer', ['sdp' => 'v=0 answer'])->assertOk();
        $this->assertSame('accepted', WaCall::first()->status);

        $this->actingAs($b)->postJson('/api/calls/wacid.1/hangup')->assertForbidden(); // the loser can never cut it
        $this->assertNull(WaCall::first()->ended_at);
    }

    public function test_release_makes_a_claimed_call_ring_again(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $a = $this->user(['calls.receive'], 'agent_a');
        $b = $this->user(['calls.receive'], 'agent_b');
        $this->ring();
        $this->actingAs($a)->postJson('/api/calls/wacid.1/claim')->assertOk();
        $this->actingAs($b)->postJson('/api/calls/wacid.1/release')->assertOk(); // not b's claim: nothing happens
        $this->assertSame('connecting', WaCall::first()->status);
        $this->actingAs($a)->postJson('/api/calls/wacid.1/release')->assertOk();
        $this->assertSame(['ringing', null], [WaCall::first()->status, WaCall::first()->user_id]);
        $this->actingAs($b)->postJson('/api/calls/wacid.1/claim')->assertOk();
    }

    public function test_reject_and_permissions(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $this->ring();
        $this->actingAs($this->user(['inbox.view'], 'viewer'))->postJson('/api/calls/wacid.1/answer', ['sdp' => 'v=0'])->assertForbidden();
        $this->actingAs($this->user(['calls.receive'], 'agent'))->postJson('/api/calls/wacid.1/reject')->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'reject');
        $this->assertSame('rejected', WaCall::first()->status);
        $this->assertTrue($this->sent('call.ended', 'calls'));
    }

    public function test_unanswered_call_becomes_missed(): void
    {
        $this->ring();
        (new ExpireCall('wacid.1'))->handle(app(Calls::class), app(WhatsAppClient::class));
        $this->assertSame('missed', WaCall::first()->status);
        $this->assertSame('Missed call', WaChatMessage::where('direction', 'system')->value('body'));
        // A late terminate webhook does not change it again.
        $this->webhook(['calls' => [['id' => 'wacid.1', 'event' => 'terminate', 'status' => 'COMPLETED']]]);
        $this->assertSame(1, WaChatMessage::where('direction', 'system')->count());
    }

    public function test_outgoing_call_needs_permission_then_connects(): void
    {
        $caller = $this->user(['calls.make'], 'caller');
        Http::fake(['graph.facebook.com/v26.0/PNID/call_permissions*' => Http::response(['permission' => ['status' => 'no_permission'],
            'actions' => [['action_name' => 'start_call', 'can_perform_action' => false], ['action_name' => 'send_call_permission_request', 'can_perform_action' => true]]])]);
        $this->actingAs($caller)->postJson('/api/calls', ['waId' => '01712345678', 'sdp' => self::SDP])
            ->assertStatus(409)->assertJsonPath('needPermission', true)->assertJsonPath('permission.canRequest', true);
        $this->assertSame('no_permission', WaConversation::find('8801712345678')->call_permission);
    }

    public function test_a_not_interested_customer_is_called_only_by_admins_or_permitted_users(): void
    {
        Http::fake(['graph.facebook.com/v26.0/PNID/call_permissions*' => Http::response(['permission' => ['status' => 'no_permission'],
            'actions' => [['action_name' => 'start_call', 'can_perform_action' => false]]])]);
        WaConversation::create(['wa_id' => '8801712345678', 'lead_status' => 'not_interested']);
        $caller = $this->user(['calls.make'], 'caller');

        $this->actingAs($caller)->postJson('/api/calls', ['waId' => '01712345678', 'sdp' => self::SDP])->assertForbidden();
        $this->actingAs($caller)->postJson('/api/inbox/8801712345678/call-permission')->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($this->user(['calls.make', 'inbox.not_interested'], 'allowed'))->postJson('/api/calls', ['waId' => '01712345678', 'sdp' => self::SDP])
            ->assertStatus(409); // past the block: Meta's own call permission is checked next
    }

    public function test_outgoing_call_relays_metas_answer_even_if_it_comes_early(): void
    {
        $caller = $this->user(['calls.make'], 'caller');
        // Meta's answer webhook arrives before our connect request has returned.
        $this->webhook(['calls' => [['id' => 'wacid.OUT', 'to' => '8801712345678', 'event' => 'connect', 'direction' => 'BUSINESS_INITIATED',
            'biz_opaque_callback_data' => "u:{$caller->id}", 'session' => ['sdp_type' => 'answer', 'sdp' => 'v=0 meta-answer']]]]);
        $this->assertTrue($this->sent('call.remote-sdp', "App.Models.User.{$caller->id}"));

        Event::fake([RealtimeEvent::class]); // reset
        Http::fake([
            'graph.facebook.com/v26.0/PNID/call_permissions*' => Http::response(['permission' => ['status' => 'temporary'], 'actions' => [['action_name' => 'start_call', 'can_perform_action' => true]]]),
            'graph.facebook.com/v26.0/PNID/calls' => Http::response(['calls' => [['id' => 'wacid.OUT']]]),
        ]);
        $this->actingAs($caller)->postJson('/api/calls', ['waId' => '8801712345678', 'sdp' => self::SDP])->assertOk()->assertJsonPath('callId', 'wacid.OUT');
        Http::assertSent(fn (HttpRequest $r) => ($r['action'] ?? null) === 'connect' && $r['biz_opaque_callback_data'] === "u:{$caller->id}");
        $this->assertTrue($this->sent('call.remote-sdp', "App.Models.User.{$caller->id}")); // delivered again from the cache

        $this->webhook(['statuses' => [['id' => 'wacid.OUT', 'type' => 'call', 'status' => 'ACCEPTED']]]);
        $this->assertSame('accepted', WaCall::first()->status);
        $this->actingAs($this->user(['calls.make'], 'other'))->postJson('/api/calls/wacid.OUT/hangup')->assertForbidden(); // not their call
        $this->actingAs($caller)->postJson('/api/calls/wacid.OUT/hangup')->assertOk();
        $this->assertSame('completed', WaCall::first()->status);
    }

    /** Android: call pushes are data-only so the app's own code shows the full-screen ringing screen. */
    public function test_call_history_loads_page_by_page_with_the_full_count(): void
    {
        foreach (range(1, 12) as $i) {
            WaCall::create(['wa_call_id' => "wacid.{$i}", 'direction' => 'in', 'wa_id' => '8801712345678', 'status' => 'completed']);
        }
        $viewer = $this->user(['inbox.view'], 'viewer');

        $first = $this->actingAs($viewer)->getJson('/api/calls?limit=10')->assertOk()->assertJsonCount(10, 'calls')->assertJsonPath('total', 12);
        $last = $first->json('calls.9.id');
        $this->actingAs($viewer)->getJson("/api/calls?limit=10&before={$last}")
            ->assertJsonCount(2, 'calls')->assertJsonPath('total', 12)->assertJsonPath('calls.1.wa_call_id', 'wacid.1'); // the oldest, last
    }

    public function test_fcm_call_pushes_are_data_only_other_pushes_are_notifications(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $file = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($file, json_encode(['project_id' => 'crm-test', 'client_email' => 'x@crm-test.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['push.fcm_service_account_file' => $file]);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);
        $u = $this->user([], 'phone_owner');
        PushSubscription::create(['user_id' => $u->id, 'kind' => 'fcm', 'endpoint' => 'device-token']);

        $push = app(Push::class);
        $push->deliver([$u->id], ['title' => 'Incoming WhatsApp call', 'body' => 'Rahim', 'urgent' => true,
            'data' => ['kind' => 'call', 'callId' => 'wacid.9', 'waId' => '8801712345678', 'name' => 'Rahim']]);
        $push->deliver([$u->id], ['title' => 'Rahim', 'body' => 'Hello', 'url' => '/inbox?wa=1']);
        @unlink($file);

        $sent = Http::recorded()->map(fn ($r) => $r[0])->filter(fn ($r) => str_contains($r->url(), 'fcm.googleapis.com'))->values();
        $this->assertCount(2, $sent);
        $call = $sent[0]['message'];
        $this->assertArrayNotHasKey('notification', $call); // nothing for Android to show by itself
        $this->assertSame(['call', 'wacid.9', 'Rahim', 'high'], [$call['data']['kind'], $call['data']['callId'], $call['data']['name'], $call['android']['priority']]);
        $this->assertSame('Bearer tok', $sent[0]->header('Authorization')[0]);
        $this->assertSame('Hello', $sent[1]['message']['notification']['body']); // ordinary push: a normal notification
    }

    public function test_push_subscription_uses_the_imported_keys(): void
    {
        Setting::put('vapidPublicKey', 'BImportedPublicKey');
        Setting::put('vapidPrivateKey', 'imported-private');
        $u = $this->user([], 'someone');
        $this->actingAs($u)->getJson('/api/push/config')->assertJsonPath('publicKey', 'BImportedPublicKey');
        $this->actingAs($u)->postJson('/api/push/subscribe', ['kind' => 'web', 'endpoint' => 'https://push.example/abc', 'keys' => ['p256dh' => 'p', 'auth' => 'a']])->assertOk();
        $this->actingAs($u)->postJson('/api/push/subscribe', ['kind' => 'web', 'endpoint' => 'http://insecure'])->assertStatus(422);
        $this->assertSame(1, PushSubscription::count());
        $this->actingAs($u)->postJson('/api/push/unsubscribe', ['endpoint' => 'https://push.example/abc'])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }
}
