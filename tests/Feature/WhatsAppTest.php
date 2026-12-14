<?php

namespace Tests\Feature;

use App\Exceptions\WhatsAppException;
use App\Models\AdSource;
use App\Models\AuditLog;
use App\Models\BulkRun;
use App\Models\Business;
use App\Models\ContactNote;
use App\Models\Message;
use App\Models\Project;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use App\Models\WaChatMessage;
use App\Models\WaConversation;
use App\Services\WhatsApp\MetaTemplates;
use Database\Seeders\StarterTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
        config(['backup.configured' => false]); // chat files are not copied to the real R2 bucket in tests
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

    /* ---------- reply and forward ---------- */

    public function test_replying_quotes_a_message_of_the_same_chat(): void
    {
        Http::fake(['graph.facebook.com/*/PNID/messages' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.R1']]])]);
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'price?'));
        $this->webhook($this->incoming('8801811111111', 'wamid.other', 'hello'));
        $agent = $this->user(['inbox.view', 'inbox.send']);
        $asked = WaChatMessage::where('wa_message_id', 'wamid.in1')->first();
        $other = WaChatMessage::where('wa_message_id', 'wamid.other')->first();

        $this->actingAs($agent)->postJson('/api/inbox/8801712345678/messages', ['text' => 'no', 'reply_to' => $other->id])->assertStatus(422);
        $this->actingAs($agent)->postJson('/api/inbox/8801712345678/messages', ['text' => '500 tk', 'reply_to' => $asked->id])
            ->assertOk()->assertJsonPath('message.reply_to.body', 'price?');
        Http::assertSent(fn (HttpRequest $r) => $r['context']['message_id'] === 'wamid.in1' && $r['text']['body'] === '500 tk');
        Http::assertSentCount(1);

        // The customer's own reply is linked to what they quoted.
        $value = $this->incoming('8801712345678', 'wamid.in2', 'ok');
        $value['messages'][0]['context'] = ['id' => 'wamid.R1'];
        $this->webhook($value);
        $this->assertSame('500 tk', WaChatMessage::where('wa_message_id', 'wamid.in2')->first()->replyTo->body);
    }

    public function test_forwarding_sends_the_text_or_file_again_to_a_chat_with_an_open_window(): void
    {
        Http::fake([
            'graph.facebook.com/*/PNID/media' => Http::response(['id' => 'MEDIA2']),
            'graph.facebook.com/*/PNID/messages' => Http::sequence()->push(['messages' => [['id' => 'wamid.W1']]])->push(['messages' => [['id' => 'wamid.W2']]]),
            'graph.facebook.com/*/MEDIA1' => Http::response(['url' => 'https://files.test/1', 'mime_type' => 'image/jpeg']),
            'files.test/*' => Http::response('JPEG'),
        ]);
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'our address'));
        $this->webhook($this->incoming('8801811111111', 'wamid.in2', 'hi'));
        $this->webhook(['messages' => [['from' => '8801712345678', 'id' => 'wamid.in3', 'timestamp' => (string) time(), 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'poster']]]]);
        $text = WaChatMessage::where('wa_message_id', 'wamid.in1')->first();
        $image = WaChatMessage::where('wa_message_id', 'wamid.in3')->first();

        $this->actingAs($this->user(['inbox.view']))->postJson("/api/inbox/messages/{$text->id}/forward", ['to' => '8801811111111'])->assertForbidden();
        $agent = $this->user(['inbox.view', 'inbox.send']);
        $this->actingAs($agent)->postJson("/api/inbox/messages/{$text->id}/forward", ['to' => '8801999999999'])->assertStatus(400); // never wrote to us

        $this->actingAs($agent)->postJson("/api/inbox/messages/{$text->id}/forward", ['to' => '8801811111111'])
            ->assertOk()->assertJsonPath('message.body', 'our address')->assertJsonPath('message.forwarded', true)->assertJsonPath('message.wa_id', '8801811111111');
        $this->actingAs($agent)->postJson("/api/inbox/messages/{$image->id}/forward", ['to' => '8801811111111'])
            ->assertOk()->assertJsonPath('message.type', 'image')->assertJsonPath('message.media_id', 'MEDIA2')->assertJsonPath('message.body', 'poster');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages') && $r['type'] === 'image' && $r['image']['id'] === 'MEDIA2' && $r['image']['caption'] === 'poster');
    }

    /* ---------- customer status ---------- */

    public function test_chats_get_a_status_and_are_filtered_by_type_and_status(): void
    {
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'hi'));
        $this->webhook($this->incoming('8801811111111', 'wamid.in2', 'hi'));
        WaConversation::query()->update(['category' => 'school']);
        $agent = $this->user(['inbox.view', 'inbox.tag']);

        $this->actingAs($this->user(['inbox.view']))->putJson('/api/inbox/8801712345678/status', ['status' => 'interested'])->assertForbidden();
        $this->actingAs($agent)->putJson('/api/inbox/8801712345678/status', ['status' => 'nonsense'])->assertStatus(422);
        $this->actingAs($agent)->putJson('/api/inbox/8801712345678/status', ['status' => 'most_interested'])
            ->assertOk()->assertJsonPath('conversation.lead_status', 'most_interested')->assertJsonPath('conversation.tag_manual', false);

        $list = fn (string $query) => $this->actingAs($agent)->getJson('/api/inbox/conversations?'.$query)->assertOk()->json('conversations.*.wa_id');
        $this->assertSame(['8801712345678'], $list('category=school&status=most_interested'));
        $this->assertSame(['8801811111111'], $list('status=none'));
        $this->assertSame([], $list('category=hospital&status=most_interested'));

        $this->actingAs($agent)->putJson('/api/inbox/8801712345678/status', ['status' => null])->assertOk()->assertJsonPath('conversation.lead_status', null);
    }

    public function test_chats_can_be_searched_by_a_word_or_sentence_from_their_messages(): void
    {
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'Do you have School ERP pricing?'));
        $this->webhook($this->incoming('8801811111111', 'wamid.in2', 'hello'));
        $deleted = WaChatMessage::query()->create(['wa_id' => '8801811111111', 'direction' => 'in', 'type' => 'text', 'body' => 'secret offer']);
        $deleted->delete();
        $agent = $this->user(['inbox.view']);

        $list = fn (string $search) => $this->actingAs($agent)->getJson('/api/inbox/conversations?search='.urlencode($search))->assertOk()->json('conversations.*.wa_id');
        $this->assertSame(['8801712345678'], $list('school erp'));
        $this->assertSame(['8801712345678'], $list('ERP pricing'));
        $this->assertSame([], $list('secret offer')); // deleted messages stay hidden
    }

    public function test_chats_are_filtered_by_the_team_member_who_wrote_and_a_time_range(): void
    {
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'hi'));
        $this->webhook($this->incoming('8801811111111', 'wamid.in2', 'hi'));
        $rahim = $this->user(['inbox.view']);
        $karim = $this->user(['inbox.view']);
        WaChatMessage::query()->create(['wa_id' => '8801712345678', 'direction' => 'out', 'type' => 'text', 'body' => 'Hello', 'user_id' => $rahim->id, 'created_at' => '2026-12-01 10:00:00+00']);
        WaChatMessage::query()->create(['wa_id' => '8801811111111', 'direction' => 'out', 'type' => 'text', 'body' => 'Hello', 'user_id' => $karim->id, 'created_at' => '2026-12-05 10:00:00+00']);

        $list = fn (string $query) => $this->actingAs($rahim)->getJson('/api/inbox/conversations?'.$query)->assertOk()->json('conversations.*.wa_id');
        $this->assertSame(['8801712345678'], $list("user={$rahim->id}"));
        $this->assertSame(['8801811111111'], $list('from=2026-12-04T00:00:00Z&to=2026-12-06T00:00:00Z'));
        $this->assertSame([], $list("user={$rahim->id}&from=2026-12-04T00:00:00Z")); // both together: his message in that range
        $this->actingAs($rahim)->getJson('/api/inbox/conversations?from=nonsense')->assertStatus(422);
    }

    public function test_only_admins_or_permitted_users_message_a_not_interested_customer(): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            return Http::response(['messages' => [['id' => 'wamid.OUT'.++$n]]]);
        }]);
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'hi'));
        $this->webhook($this->incoming('8801811111111', 'wamid.in2', 'hi'));
        WaConversation::where('wa_id', '8801712345678')->update(['lead_status' => 'not_interested']);
        $agent = $this->user(['inbox.view', 'inbox.send', 'whatsapp.paid']);
        $url = '/api/inbox/8801712345678/messages';

        $this->actingAs($agent)->postJson($url, ['text' => 'hello'])->assertForbidden();
        $this->actingAs($agent)->postJson($url, ['template' => ['name' => 'offer_1', 'language' => 'en']])->assertForbidden();
        $other = WaChatMessage::where('wa_message_id', 'wamid.in2')->first();
        $this->actingAs($agent)->postJson("/api/inbox/messages/{$other->id}/forward", ['to' => '8801712345678'])->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($this->user(['inbox.view', 'inbox.send', 'inbox.not_interested']))->postJson($url, ['text' => 'hello'])->assertOk();
        $this->actingAs($this->user([], 'admin'))->postJson($url, ['text' => 'hello again'])->assertOk();
        $this->actingAs($agent)->postJson('/api/inbox/8801811111111/messages', ['text' => 'hello'])->assertOk(); // other customers are not affected
    }

    public function test_bulk_skips_not_interested_customers_unless_the_sender_may_message_them(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
        $this->biz(['name' => 'A', 'phone' => '01712345678']);
        $this->biz(['name' => 'B']);
        WaConversation::create(['wa_id' => '8801712345678', 'lead_status' => 'not_interested']);

        $this->actingAs($this->user(['bulk.send', 'whatsapp.paid']))->postJson('/api/bulk/start', ['mode' => 'text', 'text' => 'Hello {name}', 'delayMs' => 300])->assertOk();
        $this->assertSame([1, 1], [BulkRun::first()->sent, BulkRun::first()->skipped]);
    }

    /* ---------- notes ---------- */

    public function test_the_team_keeps_several_notes_per_number(): void
    {
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'hi'));
        $writer = $this->user(['inbox.view']);
        $other = $this->user(['inbox.view']);
        $url = '/api/inbox/8801712345678/notes';

        $this->actingAs($this->user([]))->postJson($url, ['note' => 'x'])->assertForbidden();
        $this->actingAs($writer)->postJson($url, ['note' => '   '])->assertStatus(422);
        $first = $this->actingAs($writer)->postJson($url, ['note' => 'Has 300 students'])->assertOk()->json('note.id');
        $this->actingAs($writer)->postJson($url, ['note' => 'Call again Sunday'])->assertOk()->assertJsonPath('conversation.notes_count', 2);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('notes.0.note', 'Call again Sunday')->assertJsonPath('notes.1.user.username', $writer->username);
        $this->actingAs($other)->getJson('/api/inbox/conversations')->assertJsonPath('conversations.0.notes_count', 2);

        $this->actingAs($other)->deleteJson("/api/inbox/notes/{$first}")->assertForbidden();
        $this->actingAs($writer)->deleteJson("/api/inbox/notes/{$first}")->assertOk()->assertJsonPath('conversation.notes_count', 1);
    }

    /* ---------- files and deleting ---------- */

    public function test_agent_sends_a_file_and_it_is_deleted_from_the_crm_only_with_permission(): void
    {
        Http::fake([
            'graph.facebook.com/*/PNID/media' => Http::response(['id' => 'MEDIA1']),
            'graph.facebook.com/*/PNID/messages' => Http::response(['messages' => [['id' => 'wamid.F1']]]),
        ]);
        $this->webhook($this->incoming('8801712345678', 'wamid.in1', 'hi')); // opens the 24-hour window
        $agent = $this->user(['inbox.view', 'inbox.send']);

        $file = UploadedFile::fake()->create('price-list.pdf', 20, 'application/pdf');
        $res = $this->actingAs($agent)->post('/api/inbox/8801712345678/messages', ['file' => $file, 'text' => 'Our prices'], ['Accept' => 'application/json'])->assertOk();
        $res->assertJsonPath('message.type', 'document')->assertJsonPath('message.media_id', 'MEDIA1')->assertJsonPath('message.body', 'Our prices');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages') && $r['type'] === 'document'
            && $r['document']['id'] === 'MEDIA1' && $r['document']['filename'] === 'price-list.pdf' && $r['document']['caption'] === 'Our prices');

        // A picture bigger than WhatsApp's 5 MB limit is refused before anything is uploaded.
        $big = UploadedFile::fake()->create('big.jpg', 6000, 'image/jpeg');
        $this->actingAs($agent)->post('/api/inbox/8801712345678/messages', ['file' => $big], ['Accept' => 'application/json'])->assertStatus(400);

        // Delete: its own permission; the row stays (soft delete), the preview falls back to the previous message.
        $m = WaChatMessage::where('media_id', 'MEDIA1')->first();
        $this->actingAs($agent)->deleteJson("/api/inbox/messages/{$m->id}")->assertForbidden();
        $mgr = $this->user(['inbox.view', 'inbox.delete']);
        $this->actingAs($mgr)->deleteJson("/api/inbox/messages/{$m->id}")->assertOk();
        $this->assertNull(WaChatMessage::find($m->id));
        $this->assertNotNull(WaChatMessage::withTrashed()->find($m->id)?->deleted_at);
        $this->assertSame('hi', WaConversation::find('8801712345678')->last_preview);
        $this->assertTrue(AuditLog::where('action', 'wa.delete_message')->exists());
        $this->actingAs($mgr)->getJson('/api/inbox/8801712345678')->assertJsonMissing(['media_id' => 'MEDIA1']);
    }

    /* ---------- projects and ads ---------- */

    public function test_click_to_whatsapp_ad_files_the_customer_under_its_project_and_category(): void
    {
        $admin = $this->user([], 'admin');
        $shop = Project::create(['name' => 'School ERP']);

        // First customer from an ad nobody mapped yet: the ad is remembered, the chat is unassigned.
        $in = $this->incoming('8801711111111', 'wamid.a1', 'price?');
        $in['messages'][0]['referral'] = ['source_id' => 'AD-77', 'source_type' => 'ad', 'headline' => 'School software offer', 'source_url' => 'https://fb.me/x'];
        $this->webhook($in)->assertOk();
        $ad = AdSource::first();
        $this->assertSame(['AD-77', 'School software offer'], [$ad->source_id, $ad->headline]);
        $this->assertNull(WaConversation::find('8801711111111')->project_id);

        // The admin maps the ad once: the waiting chat is filed, and so is the next customer.
        $this->actingAs($admin)->putJson("/api/ad-sources/{$ad->id}", ['project_id' => $shop->id, 'category' => 'school'])->assertOk()->assertJsonPath('conversations', 1);
        $this->assertSame([$shop->id, 'school'], [WaConversation::find('8801711111111')->project_id, WaConversation::find('8801711111111')->category]);
        $in2 = $this->incoming('8801722222222', 'wamid.a2', 'hello');
        $in2['messages'][0]['referral'] = ['source_id' => 'AD-77', 'source_type' => 'ad'];
        $this->webhook($in2)->assertOk();
        $this->assertSame('school', WaConversation::find('8801722222222')->category);
        $this->assertSame(1, AdSource::count());

        // The inbox can filter by project, and an agent can re-tag by hand.
        $agent = $this->user(['inbox.view', 'inbox.send', 'inbox.tag']);
        $this->actingAs($agent)->getJson("/api/inbox/conversations?project={$shop->id}")->assertJsonCount(2, 'conversations')->assertJsonPath('conversations.0.project_name', 'School ERP');
        $this->actingAs($agent)->putJson('/api/inbox/8801722222222/tag', ['project_id' => null, 'category' => 'tiles', 'source' => 'website'])->assertOk()
            ->assertJsonPath('conversation.category', 'tiles')->assertJsonPath('conversation.source', 'website')->assertJsonPath('conversation.tag_manual', true);
        // A hand-set tag is not overridden when the same customer writes again from the ad.
        $again = $this->incoming('8801722222222', 'wamid.a3', 'again');
        $again['messages'][0]['referral'] = ['source_id' => 'AD-77', 'source_type' => 'ad'];
        $this->webhook($again)->assertOk();
        $this->assertSame(['tiles', null, 'website'], [WaConversation::find('8801722222222')->category, WaConversation::find('8801722222222')->project_id, WaConversation::find('8801722222222')->source]);
        // Tagging works before the customer has ever written (a lead from the website or a phone call).
        $this->actingAs($agent)->putJson('/api/inbox/8801733333333/tag', ['project_id' => $shop->id, 'source' => 'phone'])->assertOk()->assertJsonPath('conversation.project_name', 'School ERP');
        $viewer = $this->user(['inbox.view', 'inbox.send']);
        $this->actingAs($viewer)->putJson('/api/inbox/8801722222222/tag', ['category' => 'school'])->assertForbidden(); // needs inbox.tag
        $this->actingAs($agent)->getJson('/api/inbox/conversations?project=none')->assertJsonCount(1, 'conversations'); // 8801722222222 lost its project (the 8801733333333 chat has no messages yet)
        $this->actingAs($agent)->putJson("/api/ad-sources/{$ad->id}", ['category' => 'school'])->assertForbidden(); // settings.manage only
        $this->actingAs($agent)->putJson('/api/inbox/8801722222222/tag', ['category' => 'nonsense'])->assertStatus(422);
    }

    public function test_free_entry_window_opens_when_we_reply_to_an_ad_customer_in_time(): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            return Http::response(['messages' => [['id' => 'wamid.out'.++$n]]]);
        }]);
        $agent = $this->user(['inbox.view', 'inbox.send']); // no paid permission
        $tpl = ['template' => ['name' => 'hello_x', 'language' => 'bn', 'params' => [], 'preview' => 'Hello']];

        // Customer from an ad; we answer within 24 h: templates become free for 7 days.
        $in = $this->incoming('8801711111111', 'wamid.e1', 'price?', time() - 5 * 3600);
        $in['messages'][0]['referral'] = ['source_id' => 'AD-1', 'source_type' => 'ad'];
        $this->webhook($in)->assertOk();
        $this->assertFalse(WaConversation::find('8801711111111')->entryWindowOpen()); // not before we reply
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', ['text' => 'Hello'])->assertOk()
            ->assertJsonPath('conversation.entry_window_open', true);
        $until = WaConversation::find('8801711111111')->entry_window_until;
        $this->assertTrue($until->equalTo(WaConversation::find('8801711111111')->ad_entry_at->addDays(7))); // from their message, not from our reply

        // Three days later the normal 24 h window is long closed, but the template is still free (no paid permission needed).
        $this->travel(3)->days();
        $this->assertFalse(WaConversation::find('8801711111111')->windowOpen());
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', $tpl)->assertOk();
        // Normal text is allowed too while the ad window is open.
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', ['text' => 'day three'])->assertOk()
            ->assertJsonPath('conversation.can_send', true);
        // Option off: only the 24 h window counts.
        $this->actingAs($this->user([], 'admin'))->putJson('/api/settings', ['freeEntryWindow' => false])->assertOk();
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', ['text' => 'off'])->assertStatus(400);
        $this->actingAs($this->user([], 'admin'))->putJson('/api/settings', ['freeEntryWindow' => true])->assertOk();
        // After 7 days it is over.
        $this->travel(5)->days();
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', $tpl)->assertForbidden();
        $this->actingAs($agent)->postJson('/api/inbox/8801711111111/messages', ['text' => 'too late'])->assertStatus(400);
        $this->travelBack();

        // A customer who did not come from an ad never gets the window.
        $this->webhook($this->incoming('8801722222222', 'wamid.e2', 'hi'))->assertOk();
        $this->actingAs($agent)->postJson('/api/inbox/8801722222222/messages', ['text' => 'Hello'])->assertOk();
        $this->assertNull(WaConversation::find('8801722222222')->entry_window_until);

        // We replied too late (more than 24 h after the ad message): no window.
        $late = $this->incoming('8801733333333', 'wamid.e3', 'hello', time() - 30 * 3600);
        $late['messages'][0]['referral'] = ['source_id' => 'AD-1', 'source_type' => 'ad'];
        $this->webhook($late)->assertOk();
        $this->actingAs($this->user(['inbox.view', 'inbox.send', 'whatsapp.paid']))->postJson('/api/inbox/8801733333333/messages', $tpl)->assertOk();
        $this->assertNull(WaConversation::find('8801733333333')->entry_window_until);

        // Admin switch: off = no new windows and the open one stops counting.
        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->putJson('/api/settings', ['freeEntryWindow' => false])->assertOk()->assertJsonPath('settings.freeEntryWindow', false);
        $this->assertFalse(WaConversation::find('8801711111111')->entryWindowOpen());
        $this->actingAs($agent)->putJson('/api/settings', ['freeEntryWindow' => true])->assertForbidden(); // admin only
    }

    public function test_a_new_ad_click_inside_an_open_window_starts_seven_new_days(): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            return Http::response(['messages' => [['id' => 'wamid.again'.++$n]]]);
        }]);
        $agent = $this->user(['inbox.view', 'inbox.send']);
        $click = function (string $id) {
            $in = $this->incoming('8801755555555', $id, 'hi', now()->timestamp);
            $in['messages'][0]['referral'] = ['source_id' => 'AD-1', 'source_type' => 'ad'];
            $this->webhook($in)->assertOk();
        };
        $reply = fn () => $this->actingAs($agent)->postJson('/api/inbox/8801755555555/messages', ['text' => 'Hello'])->assertOk();
        $conv = fn () => WaConversation::find('8801755555555');

        $click('wamid.a1');
        $reply();
        $first = $conv()->entry_window_until;

        $this->travel(5)->days();
        $click('wamid.a2');
        $this->assertTrue($conv()->entry_window_until->equalTo($first)); // not before we reply
        $reply();
        $this->assertTrue($conv()->entry_window_until->equalTo($conv()->ad_entry_at->addDays(7)));
        $this->assertTrue($conv()->entry_window_until->gt($first));
    }

    public function test_meta_pricing_confirms_or_closes_the_ad_window(): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            return Http::response(['messages' => [['id' => 'wamid.p'.++$n]]]);
        }]);
        $agent = $this->user(['inbox.view', 'inbox.send']);
        $in = $this->incoming('8801766666666', 'wamid.ad', 'hi');
        $in['messages'][0]['referral'] = ['source_id' => 'AD-1', 'source_type' => 'ad'];
        $this->webhook($in)->assertOk();
        $reply = fn () => $this->actingAs($agent)->postJson('/api/inbox/8801766666666/messages', ['text' => 'Hello'])->assertOk();
        $price = fn (string $id, string $type) => $this->webhook(['statuses' => [['id' => $id, 'status' => 'sent', 'recipient_id' => '8801766666666', 'pricing' => ['type' => $type]]]])->assertOk();
        $conv = fn () => WaConversation::find('8801766666666');

        $reply();
        $price('wamid.p1', 'free_entry_point');
        $this->assertSame('free_entry_point', $conv()->meta_pricing);
        $this->assertSame('free_entry_point', WaChatMessage::where('wa_message_id', 'wamid.p1')->value('pricing_type'));
        $this->assertTrue($conv()->entryWindowOpen());

        $reply();
        $price('wamid.p2', 'regular');
        $this->assertSame('regular', $conv()->meta_pricing);
        $this->assertFalse($conv()->entryWindowOpen());

        $reply(); // still within 24 h of the ad click, but Meta has said no
        $this->assertFalse($conv()->entryWindowOpen());
    }

    public function test_ad_customers_can_be_filtered_and_are_counted_per_ad(): void
    {
        foreach (['8801711111111' => 'AD-1', '8801722222222' => 'AD-1', '8801733333333' => 'AD-2', '8801744444444' => null] as $from => $adId) {
            $in = $this->incoming((string) $from, "wamid.{$from}", 'hi');
            if ($adId) {
                $in['messages'][0]['referral'] = ['source_id' => $adId, 'source_type' => 'ad'];
            }
            $this->webhook($in)->assertOk();
        }
        WaConversation::find('8801711111111')->update(['lead_status' => 'customer']);
        $first = AdSource::where('source_id', 'AD-1')->value('id');
        $admin = $this->user([], 'admin');

        $this->actingAs($admin)->getJson('/api/inbox/conversations?ad=any')->assertJsonPath('total', 3);
        $this->actingAs($admin)->getJson("/api/inbox/conversations?ad={$first}")->assertJsonPath('total', 2);
        $this->actingAs($admin)->getJson('/api/inbox/conversations?ad=unknown')->assertJsonPath('total', 0);
        $this->actingAs($admin)->get('/templates')->assertInertia(fn ($page) => $page
            ->has('adReport', 2)
            ->where('adReport.0.id', $first)
            ->where('adReport.0.total', 2)
            ->where('adReport.0.statuses.customer', 1)
            ->where('adReport.0.statuses.none', 1));
        $this->actingAs($this->user(['templates.manage']))->get('/templates')->assertInertia(fn ($page) => $page->has('adReport', 0));
    }

    public function test_templates_carry_a_category_and_the_starter_set_exists(): void
    {
        $this->seed(StarterTemplatesSeeder::class);
        $this->seed(StarterTemplatesSeeder::class); // safe to run twice
        $this->assertSame(10, Template::count());
        $this->assertTrue(Template::where('category', 'school')->exists() && Template::where('category', 'tiles')->exists());
        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->postJson('/api/templates', ['title' => 'Clinic hello', 'body' => 'Hi {name}', 'category' => 'doctor'])->assertOk();
        $this->assertSame('doctor', Template::where('title', 'Clinic hello')->value('category'));
        $this->actingAs($admin)->postJson('/api/templates', ['title' => 'x', 'body' => 'y', 'category' => 'bogus'])->assertStatus(422);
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
            ->assertStatus(422)->assertJsonPath('message', 'Invalid OAuth access token');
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

    public function test_media_stored_in_r2_redirects_to_a_signed_link_without_fetching_it(): void
    {
        Http::fake();
        Storage::fake('r2');
        Storage::disk('r2')->buildTemporaryUrlsUsing(fn (string $path, $expiration, array $options) => "https://r2.example/{$path}?type=".urlencode($options['ResponseContentType']));
        config(['backup.configured' => true]);
        WaConversation::create(['wa_id' => '8801712345678']);
        $m = WaChatMessage::create(['wa_id' => '8801712345678', 'direction' => 'in', 'type' => 'image', 'media_id' => 'MEDIA1',
            'media_status' => 'stored', 'media_path' => 'chat-media/1', 'media_mime' => 'image/jpeg']);

        $this->actingAs($this->user(['inbox.view']))->get("/api/inbox/media/{$m->id}")
            ->assertRedirect('https://r2.example/chat-media/1?type=image%2Fjpeg');
        Http::assertNothingSent(); // neither Meta nor R2 is called while a PHP worker waits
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
