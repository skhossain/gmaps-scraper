<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function make(string $name, string $role = 'user', array $perms = []): User
    {
        return User::create(['username' => $name, 'password' => 'Secret-123', 'role' => $role, 'permissions' => $perms]);
    }

    public function test_pages_need_their_permission(): void
    {
        $agent = $this->make('agent', 'user', ['crm.view']);
        $this->actingAs($agent)->get('/users')->assertForbidden();
        $this->actingAs($agent)->get('/logs')->assertForbidden();
        $this->actingAs($agent)->post('/users', ['username' => 'x123', 'password' => 'Secret-123', 'role' => 'user'])->assertForbidden();

        $admin = $this->make('boss', 'admin');
        $this->actingAs($admin)->get('/users')->assertInertia(fn (Assert $p) => $p->component('Users/Index')->has('users', 2)->has('permissions', 22));
        $this->actingAs($admin)->get('/logs')->assertInertia(fn (Assert $p) => $p->component('Logs/Index'));
    }

    public function test_admin_creates_user_who_must_set_password(): void
    {
        $admin = $this->make('boss', 'admin');
        $this->actingAs($admin)->post('/users', [
            'username' => 'rahim', 'password' => 'Temp-1234', 'role' => 'user', 'permissions' => ['inbox.view', 'calls.receive'],
        ])->assertSessionHasNoErrors();
        $u = User::where('username', 'rahim')->first();
        $this->assertSame(['inbox.view', 'calls.receive'], $u->permissions);
        $this->assertTrue($u->must_change_password);
        $this->assertTrue(AuditLog::where('action', 'user.create')->where('target_id', (string) $u->id)->exists());
    }

    public function test_duplicate_username_ignores_case(): void
    {
        $admin = $this->make('boss', 'admin');
        $this->make('rahim');
        $this->actingAs($admin)->post('/users', ['username' => 'RAHIM', 'password' => 'Temp-1234', 'role' => 'user'])
            ->assertSessionHasErrors('username');
    }

    /** Only an admin gives or changes permissions; a manager may only add users without any. */
    public function test_only_an_admin_gives_or_changes_permissions(): void
    {
        $manager = $this->make('manager', 'user', ['users.manage', 'crm.view']);
        $this->actingAs($manager)->post('/users', ['username' => 'evil', 'password' => 'Temp-1234', 'role' => 'admin'])->assertForbidden();
        // not even a permission the manager has
        $this->actingAs($manager)->post('/users', ['username' => 'evil', 'password' => 'Temp-1234', 'role' => 'user', 'permissions' => ['crm.view']])->assertForbidden();
        $this->actingAs($manager)->post('/users', ['username' => 'okay', 'password' => 'Temp-1234', 'role' => 'user', 'permissions' => []])->assertSessionHasNoErrors();
        $new = User::where('username', 'okay')->first();
        $this->assertSame([], $new->permissions);

        $this->actingAs($manager)->put("/users/{$new->id}/access", ['role' => 'user', 'permissions' => ['crm.view']])->assertForbidden();
        $this->actingAs($manager)->put("/users/{$manager->id}/access", ['role' => 'user', 'permissions' => ['users.manage', 'whatsapp.paid']])->assertForbidden();
        $this->assertSame(['users.manage', 'crm.view'], $manager->fresh()->permissions);

        $admin = $this->make('boss', 'admin');
        $this->actingAs($admin)->put("/users/{$new->id}/access", ['role' => 'user', 'permissions' => ['inbox.send', 'whatsapp.paid', 'calls.make']])->assertSessionHasNoErrors();
        $this->assertSame(['inbox.send', 'whatsapp.paid', 'calls.make'], $new->fresh()->permissions);
    }

    public function test_access_change_is_logged_with_added_and_removed(): void
    {
        $admin = $this->make('boss', 'admin');
        $u = $this->make('agent', 'user', ['crm.view', 'crm.write']);
        $this->actingAs($admin)->put("/users/{$u->id}/access", ['role' => 'user', 'permissions' => ['crm.view', 'calls.make']])->assertSessionHasNoErrors();
        $log = AuditLog::where('action', 'user.access')->latest('id')->first();
        $this->assertSame(['calls.make'], $log->details['added']);
        $this->assertSame(['crm.write'], $log->details['removed']);
    }

    public function test_last_admin_and_self_are_protected(): void
    {
        $admin = $this->make('boss', 'admin');
        $this->actingAs($admin)->put("/users/{$admin->id}/access", ['role' => 'user', 'permissions' => []])->assertSessionHasErrors('role');
        $this->actingAs($admin)->delete("/users/{$admin->id}")->assertSessionHas('error');
        $this->assertTrue($admin->fresh()->isAdmin());

        // A second admin can be demoted while another admin remains.
        $other = $this->make('boss2', 'admin');
        $this->actingAs($admin)->put("/users/{$other->id}/access", ['role' => 'user', 'permissions' => ['crm.view']])->assertSessionHasNoErrors();
        $this->assertFalse($other->fresh()->isAdmin());
    }

    public function test_reset_password_forces_change_and_keeps_history(): void
    {
        $admin = $this->make('boss', 'admin');
        $u = $this->make('agent', 'user', ['crm.view']);
        $this->actingAs($admin)->put("/users/{$u->id}/password", ['password' => 'Reset-9999'])->assertSessionHasNoErrors();
        $this->assertTrue($u->fresh()->must_change_password);

        $this->actingAs($admin)->delete("/users/{$u->id}")->assertSessionHas('success');
        $this->assertNull(User::find($u->id));
        // The log keeps the username after the account is gone.
        $this->assertTrue(AuditLog::where('action', 'user.delete')->where('details->username', 'agent')->exists());
    }

    public function test_activity_log_filters_and_load_more(): void
    {
        $admin = $this->make('boss', 'admin');
        foreach (range(1, 105) as $i) {
            AuditLog::create(['user_id' => $admin->id, 'username' => 'boss', 'action' => 'note.add', 'target_type' => 'business', 'target_id' => '7']);
        }
        AuditLog::create(['action' => 'call.incoming', 'target_type' => 'wa', 'target_id' => '8801712345678']);

        $this->actingAs($admin)->get('/logs?action=call')->assertInertia(fn (Assert $p) => $p->has('rows', 1));
        // A local number finds the stored international one.
        $this->actingAs($admin)->get('/logs?target=01712345678')->assertInertia(fn (Assert $p) => $p->has('rows', 1));
        $first = $this->actingAs($admin)->get('/logs?action=note')->assertInertia(fn (Assert $p) => $p->has('rows', 100));
        $lastId = AuditLog::where('action', 'note.add')->orderByDesc('id')->skip(99)->value('id');
        $this->actingAs($admin)->getJson("/logs?action=note&before={$lastId}")->assertJsonCount(5, 'rows');
    }
}
