<?php

namespace Tests\Feature;

use App\Jobs\UploadRecording;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\WaCall;
use App\Models\WaConversation;
use App\Services\Backup;
use App\Services\WhatsApp\Recordings;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToDeleteFile;
use Tests\TestCase;

/** Call recordings (device -> server -> R2) and database backups. R2 is faked; pg_dump really runs. */
class RecordingAndBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2');
        Storage::fake('local');
        config(['backup.configured' => true]);
    }

    private function user(array $perms, string $name): User
    {
        return User::create(['username' => $name, 'password' => 'Secret-123', 'role' => 'user', 'permissions' => $perms]);
    }

    private function makeCall(User $agent): WaCall
    {
        WaConversation::create(['wa_id' => '8801712345678', 'name' => 'মোঃ রহিম/Tiles']);

        return WaCall::create(['wa_call_id' => 'wacid.REC', 'direction' => 'in', 'wa_id' => '8801712345678', 'status' => 'accepted', 'user_id' => $agent->id,
            'created_at' => '2026-12-11 05:35:00+00']);
    }

    private function chunk(User $u, int $seq, string $bytes)
    {
        return $this->actingAs($u)->call('POST', "/api/calls/wacid.REC/recording?seq={$seq}", [], [], [],
            $this->transformHeadersToServerVars(['Content-Type' => 'audio/webm;codecs=opus', 'Accept' => 'application/json']), $bytes);
    }

    public function test_recording_pieces_are_joined_then_moved_to_r2(): void
    {
        $agent = $this->user(['calls.receive'], 'agent');
        $call = $this->makeCall($agent);
        $this->chunk($agent, 0, 'AAAA')->assertOk();
        $this->chunk($agent, 1, 'BBBB')->assertOk();
        $this->chunk($agent, 1, 'BBBB')->assertOk();      // network retry: ignored
        $this->chunk($agent, 3, 'DDDD')->assertStatus(409); // a gap is refused
        $this->chunk($this->user(['calls.receive'], 'other'), 2, 'XXXX')->assertForbidden(); // not their call
        Storage::disk('local')->assertExists("recordings/{$call->id}.webm");
        $this->assertSame('AAAABBBB', Storage::disk('local')->get("recordings/{$call->id}.webm"));

        // Finished: uploaded to R2 by the queue job (sync in tests), the server copy is deleted.
        $this->actingAs($agent)->postJson('/api/calls/wacid.REC/recording/finish')->assertOk();
        $call->refresh();
        $this->assertSame(['uploaded', 'audio/webm'], [$call->recording_status, $call->recording_mime]);
        $this->assertMatchesRegularExpression('#^crm/recording/মোঃ-রহিম-Tiles_8801712345678_20261211-113500_call-'.$call->id.'\.webm$#u', $call->recording_path); // named after the customer, Dhaka time (UTC+6)
        $this->assertSame('AAAABBBB', Storage::disk('r2')->get($call->recording_path));
        Storage::disk('local')->assertMissing("recordings/{$call->id}.webm");

        // Listening needs its own permission, and is logged.
        $this->actingAs($this->user(['inbox.view'], 'viewer'))->get("/api/call-recordings/{$call->id}")->assertForbidden();
        $res = $this->actingAs($this->user(['calls.recordings'], 'manager'))->get("/api/call-recordings/{$call->id}");
        $res->assertOk()->assertHeader('Content-Type', 'audio/webm');
        $this->assertSame('AAAABBBB', $res->streamedContent());
        $this->assertTrue(AuditLog::where('action', 'call.recording_play')->where('username', 'manager')->exists());

        // The Android WebView only plays audio it can ask for in pieces (HTTP Range).
        $part = $this->actingAs($this->user(['calls.recordings'], 'manager2'))->get("/api/call-recordings/{$call->id}", ['Range' => 'bytes=4-7']);
        $part->assertStatus(206)->assertHeader('Content-Range', 'bytes 4-7/8');
        $this->assertSame('BBBB', $part->streamedContent());
    }

    public function test_without_r2_the_recording_stays_on_the_server_until_r2_is_set(): void
    {
        config(['backup.configured' => false]);
        $agent = $this->user(['calls.receive'], 'agent');
        $call = $this->makeCall($agent);
        $this->chunk($agent, 0, 'AAAA');
        $this->actingAs($agent)->postJson('/api/calls/wacid.REC/recording/finish');
        $this->assertSame('local', $call->fresh()->recording_status);

        config(['backup.configured' => true]);
        $call->update(['recording_updated_at' => now()->subHour()]);
        $this->artisan('crm:recordings')->assertSuccessful();
        $this->assertSame('uploaded', $call->fresh()->recording_status);
    }

    public function test_a_second_upload_of_the_same_recording_does_not_mark_it_failed(): void
    {
        $agent = $this->user(['calls.receive'], 'agent');
        $call = $this->makeCall($agent);
        $this->chunk($agent, 0, 'AAAA');
        $this->actingAs($agent)->postJson('/api/calls/wacid.REC/recording/finish'); // uploaded (the queue is synchronous in tests)

        $call->update(['recording_status' => 'local']); // a copy of the job that started before the first one finished
        (new UploadRecording($call->id))->handle(app(Recordings::class));
        $this->assertSame('uploaded', $call->fresh()->recording_status);

        $call->update(['recording_status' => 'failed']); // marked by the old code: the sweeper makes it playable again
        $this->artisan('crm:recordings')->assertSuccessful();
        $this->assertSame('uploaded', $call->fresh()->recording_status);
        $this->actingAs($this->user(['calls.recordings'], 'manager'))->get("/api/call-recordings/{$call->id}")->assertOk();
    }

    public function test_a_failed_recording_still_on_the_server_is_uploaded_by_the_sweeper(): void
    {
        $agent = $this->user(['calls.receive'], 'agent');
        $call = $this->makeCall($agent);
        $this->chunk($agent, 0, 'AAAA');
        $call->update(['recording_status' => 'failed']); // the worker could not read the file

        $this->artisan('crm:recordings')->assertSuccessful();
        $call->refresh();
        $this->assertSame('uploaded', $call->recording_status);
        $this->assertSame('AAAA', Storage::disk('r2')->get($call->recording_path));
    }

    public function test_abandoned_recording_is_finished_by_the_sweeper(): void
    {
        $agent = $this->user(['calls.receive'], 'agent');
        $call = $this->makeCall($agent);
        $this->chunk($agent, 0, 'AAAA');
        $call->update(['recording_updated_at' => now()->subMinutes(20)]); // the phone died mid-call
        $this->artisan('crm:recordings')->assertSuccessful();
        $this->assertSame('uploaded', $call->fresh()->recording_status);
    }

    public function test_recording_can_be_switched_off(): void
    {
        $admin = User::create(['username' => 'boss', 'password' => 'Secret-123', 'role' => 'admin', 'permissions' => []]);
        $this->actingAs($admin)->getJson('/api/calls/config')->assertJsonPath('recording', true);
        $this->actingAs($admin)->postJson('/api/calls/recording-setting', ['enabled' => false])->assertJsonPath('recording', false);
        $this->assertSame('0', Setting::get('callRecording'));
    }

    public function test_backup_uploads_skips_when_unchanged_and_prunes(): void
    {
        $this->travelTo('2026-12-11 05:00:03+00');
        $this->artisan('crm:backup')->assertSuccessful();
        $files = Storage::disk('r2')->files('crm/backups');
        $this->assertSame(['crm/backups/2026-12-11T11-00-03-Dhaka.dump'], $files); // named in Dhaka time (UTC+6)
        $this->assertSame('PGDMP', substr(Storage::disk('r2')->get($files[0]), 0, 5)); // a real pg_dump custom-format file

        $this->artisan('crm:backup')->expectsOutputToContain('Nothing changed')->assertSuccessful();
        $this->assertCount(1, Storage::disk('r2')->files('crm/backups'));

        // Retention: keep the newest 2 (plus one per day within keep_days).
        config(['backup.keep_recent' => 2, 'backup.keep_days' => 0]);
        foreach (['2026-01-01T00-00-00Z', '2026-01-02T00-00-00Z', '2026-01-03T00-00-00Z'] as $t) {
            Storage::disk('r2')->put("crm/backups/{$t}.dump", 'x');
        }
        $deleted = app(Backup::class)->prune();
        $this->assertSame(2, $deleted);
        $this->assertCount(2, Storage::disk('r2')->files('crm/backups'));
        $this->assertNotNull(json_decode(Setting::get('backup:last'), true)['size']);

        // A skipped run (nothing changed) still deletes old backups.
        Storage::disk('r2')->put('crm/backups/2026-01-01T00-00-00Z.dump', 'x');
        $this->artisan('crm:backup')->expectsOutputToContain('Nothing changed')->assertSuccessful();
        $this->assertCount(2, Storage::disk('r2')->files('crm/backups'));
    }

    public function test_a_failed_prune_is_shown_and_cleared_once_old_backups_can_be_deleted(): void
    {
        $denied = new AwsException('Error executing "DeleteObject"', new Command('DeleteObject'), ['code' => 'AccessDenied', 'message' => 'Access Denied']);
        $this->partialMock(Backup::class, fn ($mock) => $mock->shouldReceive('prune')->once()
            ->andThrow(UnableToDeleteFile::atLocation('crm/backups/2026-12-11T06-00-04Z.dump', '', $denied)));
        $this->travelTo('2026-12-11 05:00:03+00');

        $this->artisan('crm:backup')->expectsOutputToContain('Old backups could not be deleted')->assertSuccessful();
        $this->assertCount(1, Storage::disk('r2')->files('crm/backups')); // the new backup itself is still uploaded
        $admin = User::create(['username' => 'boss', 'password' => 'Secret-123', 'role' => 'admin', 'permissions' => []]);
        $message = $this->actingAs($admin)->getJson('/api/backup/status')->assertJsonPath('error', null)->json('pruneError.message');
        $this->assertStringContainsString('AccessDenied: Access Denied', $message);

        $this->app->forgetInstance(Backup::class);
        $this->artisan('crm:backup')->doesntExpectOutputToContain('Old backups could not be deleted')->assertSuccessful();
        $this->actingAs($admin)->getJson('/api/backup/status')->assertJsonPath('pruneError', null);
    }

    public function test_backup_status_and_button_need_settings_permission(): void
    {
        $this->actingAs($this->user(['inbox.view'], 'agent'))->getJson('/api/backup/status')->assertForbidden();
        $admin = User::create(['username' => 'boss', 'password' => 'Secret-123', 'role' => 'admin', 'permissions' => []]);
        $this->actingAs($admin)->getJson('/api/backup/status')->assertJsonPath('configured', true);
        $this->actingAs($admin)->postJson('/api/backup/run')->assertOk();
        $this->assertCount(1, Storage::disk('r2')->files('crm/backups')); // the queued job ran (sync in tests)
    }
}
