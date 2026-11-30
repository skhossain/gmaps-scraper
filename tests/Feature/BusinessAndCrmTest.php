<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\ContactNote;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessAndCrmTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $perms, string $role = 'user'): User
    {
        static $n = 0;

        return User::create(['username' => 'u'.++$n, 'password' => 'Secret-123', 'role' => $role, 'permissions' => $perms]);
    }

    private function biz(array $a = []): Business
    {
        static $n = 0;
        $n++;

        return Business::create(['name' => "Shop {$n}", 'phone' => '0171'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'map_url' => "https://maps/{$n}",
            'business_type' => 'Tiles', 'district' => 'Dhaka', 'thana' => 'Mirpur', 'address' => 'Road '.$n, ...$a]);
    }

    public function test_list_filters_search_and_paginates(): void
    {
        $viewer = $this->user(['businesses.view']);
        $a = $this->biz(['name' => 'Rahim Tiles', 'phone' => '01712-345678']);
        $this->biz(['name' => 'Karim Paint', 'business_type' => 'Paint', 'district' => 'Khulna']);
        $this->biz(['name' => 'Old Shop', 'active' => false]);

        $this->actingAs($viewer)->getJson('/api/businesses')->assertJsonPath('total', 2); // active only by default
        $this->actingAs($viewer)->getJson('/api/businesses?status=all')->assertJsonPath('total', 3);
        $this->actingAs($viewer)->getJson('/api/businesses?type=Paint')->assertJsonPath('rows.0.name', 'Karim Paint');
        $this->actingAs($viewer)->getJson('/api/businesses?search=rahim')->assertJsonPath('rows.0.id', $a->id);
        // A number typed differently still matches.
        $this->actingAs($viewer)->getJson('/api/businesses?search='.urlencode('+880 1712 345678'))->assertJsonPath('total', 1);
        $this->actingAs($viewer)->getJson('/api/businesses?page=99')->assertJsonPath('page', 1); // clamped
        $this->actingAs($viewer)->getJson('/api/businesses')->assertJsonPath('types', ['Paint', 'Tiles']);

        $this->actingAs($this->user(['crm.view']))->getJson('/api/businesses')->assertForbidden();
    }

    public function test_manual_add_rejects_duplicates_in_any_phone_format(): void
    {
        $editor = $this->user(['businesses.edit']);
        $this->biz(['phone' => '01712-345678']);
        $this->actingAs($editor)->postJson('/api/businesses', ['name' => 'Same', 'phone' => '+8801712345678'])->assertStatus(422);
        $this->actingAs($editor)->postJson('/api/businesses', ['name' => '', 'phone' => '12'])->assertJsonValidationErrors(['name', 'phone']);
        $r = $this->actingAs($editor)->postJson('/api/businesses', ['name' => 'New One', 'phone' => '01999 111222'])->assertOk();
        $this->assertStringStartsWith('manual:', Business::find($r->json('id'))->map_url);
        $this->assertTrue(AuditLog::where('action', 'business.add')->exists());
        $this->actingAs($this->user(['businesses.view']))->postJson('/api/businesses', ['name' => 'X', 'phone' => '01999000000'])->assertForbidden();
    }

    public function test_flags_and_counts(): void
    {
        $agent = $this->user(['crm.write', 'businesses.view']);
        $b = $this->biz();
        $this->actingAs($agent)->putJson("/api/businesses/{$b->id}/no-whatsapp", ['noWhatsapp' => true])->assertOk();
        $this->actingAs($agent)->putJson("/api/businesses/{$b->id}/active", ['active' => false])->assertOk();
        $b->refresh();
        $this->assertTrue($b->no_whatsapp);
        $this->assertFalse($b->active);

        $b->update(['active' => true]);
        Message::create(['business_id' => $b->id, 'channel' => 'whatsapp', 'body' => 'x', 'status' => 'sent']);
        Message::create(['business_id' => $b->id, 'channel' => 'sms', 'body' => 'y']);
        $this->actingAs($agent)->getJson('/api/businesses')->assertJsonPath('rows.0.sent_count', 1)->assertJsonPath('rows.0.draft_count', 1);
        // The trigger recorded the activity time.
        $this->assertNotNull($b->fresh()->last_activity);
    }

    public function test_sent_messages_are_protected(): void
    {
        $agent = $this->user(['crm.write']);
        $admin = $this->user([], 'admin');
        $b = $this->biz();
        $id = $this->actingAs($agent)->postJson('/api/messages', ['businessId' => $b->id, 'channel' => 'whatsapp', 'body' => 'Hello'])->json('id');
        $this->actingAs($agent)->putJson("/api/messages/{$id}/status", ['status' => 'sent'])->assertOk();
        $this->assertNotNull(Message::find($id)->sent_at);
        $this->actingAs($agent)->putJson("/api/messages/{$id}/status", ['status' => 'draft'])->assertForbidden();
        $this->actingAs($agent)->deleteJson("/api/messages/{$id}")->assertForbidden();
        $this->actingAs($admin)->deleteJson("/api/messages/{$id}")->assertOk();
        $this->assertTrue(AuditLog::where('action', 'message.delete')->where('details->body', 'Hello')->exists());
    }

    public function test_crm_lists_contacted_or_searches_everything(): void
    {
        $agent = $this->user(['crm.view', 'crm.write']);
        $contacted = $this->biz(['name' => 'Talked To']);
        $this->biz(['name' => 'Never Talked']);
        $this->actingAs($agent)->postJson("/api/crm/businesses/{$contacted->id}/notes", ['kind' => 'call', 'note' => 'Interested'])->assertOk();

        $this->actingAs($agent)->getJson('/api/crm/businesses')->assertJsonCount(1, 'businesses')->assertJsonPath('businesses.0.name', 'Talked To');
        $this->actingAs($agent)->getJson('/api/crm/businesses?search=never')->assertJsonPath('businesses.0.name', 'Never Talked');
        $this->actingAs($agent)->getJson("/api/crm/businesses/{$contacted->id}")
            ->assertJsonPath('notes.0.note', 'Interested')->assertJsonPath('notes.0.user.username', $agent->username);

        $note = ContactNote::first();
        $this->actingAs($agent)->deleteJson("/api/notes/{$note->id}")->assertForbidden();
        $this->actingAs($this->user([], 'admin'))->deleteJson("/api/notes/{$note->id}")->assertOk();
    }

    public function test_csv_export(): void
    {
        $b = $this->biz(['name' => 'রহিম, "Tiles"', 'map_url' => 'manual:abc']);
        $this->biz(['name' => 'Gone', 'active' => false]);
        $res = $this->actingAs($this->user(['businesses.export']))->get('/collector/export.csv');
        $res->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}id,business_type", $csv);
        $this->assertStringContainsString('"রহিম, ""Tiles"""', $csv);
        $this->assertStringNotContainsString('manual:abc', $csv);
        $this->assertStringNotContainsString('Gone', $csv);
        $this->actingAs($this->user(['businesses.view']))->get('/collector/export.csv')->assertForbidden();
    }
}
