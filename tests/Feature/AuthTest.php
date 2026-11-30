<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = []): User
    {
        return User::create(['username' => 'agent', 'password' => 'Secret-123', 'role' => 'user', 'permissions' => ['crm.view'], ...$attrs]);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_wrong_password_is_rejected_and_logged(): void
    {
        $this->user();
        $this->post('/login', ['username' => 'agent', 'password' => 'nope-nope'])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.login_failed')->where('username', 'agent')->exists());
    }

    public function test_username_is_case_insensitive(): void
    {
        $this->user();
        $this->post('/login', ['username' => 'AGENT', 'password' => 'Secret-123'])->assertRedirect('/');
        $this->assertAuthenticated();
        $this->assertTrue(AuditLog::where('action', 'auth.login')->exists());
    }

    public function test_login_is_throttled_after_eight_failures(): void
    {
        $this->user();
        for ($i = 0; $i < 8; $i++) {
            $this->post('/login', ['username' => 'agent', 'password' => 'wrong-'.$i]);
        }
        // Even the right password is refused now.
        $this->post('/login', ['username' => 'agent', 'password' => 'Secret-123'])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.login_blocked')->exists());
    }

    public function test_temporary_password_must_be_changed_first(): void
    {
        $u = $this->user(['must_change_password' => true]);
        $this->actingAs($u)->get('/')->assertRedirect('/password');
        $this->actingAs($u)->put('/password', [
            'current_password' => 'Secret-123', 'password' => 'Brand-New-456', 'password_confirmation' => 'Brand-New-456',
        ])->assertRedirect('/');
        $this->assertFalse($u->fresh()->must_change_password);
        $this->actingAs($u->fresh())->get('/')->assertOk();
    }

    public function test_new_password_must_differ_and_match(): void
    {
        $u = $this->user();
        $this->actingAs($u)->put('/password', [
            'current_password' => 'Secret-123', 'password' => 'Secret-123', 'password_confirmation' => 'Secret-123',
        ])->assertSessionHasErrors('password');
        $this->actingAs($u)->put('/password', [
            'current_password' => 'wrong', 'password' => 'Other-789!', 'password_confirmation' => 'Other-789!',
        ])->assertSessionHasErrors('current_password');
    }
}
