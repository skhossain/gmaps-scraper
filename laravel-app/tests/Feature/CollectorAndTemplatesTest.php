<?php

namespace Tests\Feature;

use App\Models\ScrapeRun;
use App\Models\Setting;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CollectorAndTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $perms, string $role = 'user'): User
    {
        static $n = 0;

        return User::create(['username' => 'c'.++$n, 'password' => 'Secret-123', 'role' => $role, 'permissions' => $perms]);
    }

    public function test_start_queues_one_run_and_enforces_min_delay(): void
    {
        Setting::put('minDelay', '30');
        $u = $this->user(['collector.run']);
        $this->actingAs($u)->postJson('/api/collector/start', ['businessType' => 'Tiles', 'jobs' => []])->assertJsonValidationErrors('jobs');
        $this->actingAs($u)->postJson('/api/collector/start', [
            'businessType' => 'Tiles', 'delay' => 5, 'maxResults' => 999,
            'jobs' => [['district' => 'Dhaka', 'thana' => 'Mirpur'], ['district' => 'Dhaka', 'thana' => 'Mirpur'], ['district' => 'Khulna']],
        ])->assertOk()->assertJsonPath('queued', 2);
        $run = ScrapeRun::first();
        $this->assertSame(30, $run->delay);
        $this->assertSame(200, $run->max_results);
        // assertEquals: PostgreSQL jsonb does not keep key order inside an object
        $this->assertEquals([['district' => 'Dhaka', 'thana' => 'Mirpur'], ['district' => 'Khulna', 'thana' => '']], $run->jobs);

        // Only one run at a time.
        $this->actingAs($u)->postJson('/api/collector/start', ['businessType' => 'Paint', 'jobs' => [['district' => 'Dhaka']]])
            ->assertJsonValidationErrors('businessType');
        $this->actingAs($this->user(['businesses.view']))->postJson('/api/collector/start', [])->assertForbidden();
    }

    public function test_stop_and_status(): void
    {
        $u = $this->user(['collector.run']);
        $this->actingAs($u)->postJson('/api/collector/start', ['businessType' => 'Tiles', 'jobs' => [['district' => 'Dhaka']]]);
        $this->actingAs($u)->getJson('/api/collector/status')->assertJsonPath('run.status', 'queued')->assertJsonPath('worker', 'waiting');

        // Queued and never picked up: stopping cancels it immediately, and a new run can start.
        $this->actingAs($u)->postJson('/api/collector/stop')->assertOk();
        $this->assertSame('stopped', ScrapeRun::first()->status);
        $this->actingAs($u)->getJson('/api/collector/status')->assertJsonPath('logs.0.message', 'Cancelled before it started.');

        // A running run with an old heartbeat shows the worker as offline.
        ScrapeRun::create(['business_type' => 'X', 'delay' => 20, 'max_results' => 5, 'jobs' => [], 'status' => 'running', 'heartbeat_at' => now()->subMinutes(5)]);
        $this->actingAs($u)->getJson('/api/collector/status')->assertJsonPath('worker', 'offline');
        $this->actingAs($u)->postJson('/api/collector/stop');
        $this->assertTrue(ScrapeRun::where('status', 'running')->first()->stop_requested);
    }

    /** Regression: with a server in Asia/Dhaka, timestamps were stored 6 hours off. */
    public function test_timestamps_round_trip_in_utc(): void
    {
        $this->travelTo(now()->setTime(10, 30, 0));
        $run = ScrapeRun::create(['business_type' => 'X', 'delay' => 20, 'max_results' => 5, 'jobs' => []]);
        $this->assertSame(now()->toIso8601String(), $run->fresh()->created_at->toIso8601String());
        $this->assertSame(now()->format('H:i'), \DB::selectOne("select to_char(created_at at time zone 'UTC', 'HH24:MI') t from scrape_runs")->t);
    }

    public function test_templates_and_settings_permissions(): void
    {
        $writer = $this->user(['templates.manage']);
        $id = $this->actingAs($writer)->postJson('/api/templates', ['title' => 'Offer', 'body' => 'Hello {name}'])->json('id');
        $this->actingAs($writer)->putJson("/api/templates/{$id}", ['title' => 'Offer 2', 'body' => 'Hi'])->assertOk();
        $this->assertSame('Offer 2', Template::find($id)->title);
        $this->actingAs($this->user(['crm.view']))->postJson('/api/templates', ['title' => 'x', 'body' => 'y'])->assertForbidden();

        $this->actingAs($writer)->putJson('/api/settings', ['company' => 'Probal', 'whatsappMode' => 'app'])->assertOk();
        $this->assertSame('Probal', Setting::get('company'));
        $this->actingAs($writer)->putJson('/api/settings', ['minDelay' => 40])->assertForbidden();
        $admin = $this->user([], 'admin');
        $this->actingAs($admin)->putJson('/api/settings', ['minDelay' => 5])->assertJsonValidationErrors('minDelay');
        $this->actingAs($admin)->putJson('/api/settings', ['minDelay' => 40])->assertOk()->assertJsonPath('settings.minDelay', 40);

        $this->actingAs($writer)->postJson('/api/templates/last-used', ['id' => $id]);
        $this->actingAs($writer)->getJson('/api/templates')->assertJsonPath('lastUsedId', $id);
    }

    public function test_pages_render_for_the_right_people(): void
    {
        $collector = $this->user(['collector.run']);
        $this->actingAs($collector)->get('/collector')->assertInertia(fn (Assert $p) => $p->component('Collector/Index')->has('settings.minDelay'));
        $this->actingAs($collector)->get('/crm')->assertForbidden();
        $this->actingAs($this->user(['crm.view']))->get('/crm?business=5')->assertInertia(fn (Assert $p) => $p->component('Crm/Index')->where('selected', 5));
        $this->actingAs($this->user(['settings.manage']))->get('/templates')->assertInertia(fn (Assert $p) => $p->component('Templates/Index'));
    }
}
