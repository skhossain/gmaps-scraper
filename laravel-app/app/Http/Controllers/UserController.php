<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * User management (permission users.manage).
 * Rules: only an admin may create, edit, reset or delete an admin; a non-admin manager may only grant
 * permissions they hold themselves; the last admin can never be removed or demoted.
 */
class UserController extends Controller
{
    public function index(): Response
    {
        $list = config('permissions.list');

        return Inertia::render('Users/Index', [
            'users' => User::orderBy('id')->get()->map(fn (User $u) => [
                'id' => $u->id, 'username' => $u->username, 'role' => $u->role,
                'permissions' => $u->effectivePermissions(), 'must_change_password' => $u->must_change_password,
                'created_at' => $u->created_at,
            ]),
            'permissions' => collect($list)->map(fn ($p, $key) => ['key' => $key, ...$p])->values(),
            'presets' => [
                'agent' => ['crm.view', 'crm.write', 'inbox.view', 'inbox.send', 'calls.receive', 'calls.make'],
                'collector' => ['collector.run', 'businesses.view', 'businesses.edit', 'businesses.export'],
                'viewer' => ['businesses.view', 'crm.view', 'inbox.view'],
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'regex:/^[A-Za-z0-9_.-]{3,32}$/'],
            'password' => ['required', 'string', 'min:8', 'max:200'],
            'role' => ['required', Rule::in(User::ROLES)],
            'permissions' => ['array'],
            'permissions.*' => [Rule::in(array_keys(config('permissions.list')))],
        ], ['username.regex' => 'Username must be 3-32 characters (letters, numbers, _ . -).']);
        if (User::whereRaw('lower(username) = ?', [strtolower($data['username'])])->exists()) {
            throw ValidationException::withMessages(['username' => 'That username already exists.']);
        }
        $actor = $request->user();
        if ($data['role'] === 'admin') {
            $this->requireAdmin($actor);
        }
        $perms = $data['role'] === 'admin' ? [] : array_values(array_unique($data['permissions'] ?? []));
        $this->ensureCanGrant($actor, $perms, []);

        $user = User::create([
            'username' => $data['username'], 'password' => $data['password'], 'role' => $data['role'],
            // A new account's password was chosen by the admin, so the user picks their own at first sign-in.
            'permissions' => $perms, 'must_change_password' => true,
        ]);
        Audit::log('user.create', ['user', $user->id], ['username' => $user->username, 'role' => $user->role, 'permissions' => $user->effectivePermissions()]);

        return back()->with('success', "User {$user->username} created. They will be asked to choose their own password.");
    }

    public function updateAccess(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(User::ROLES)],
            'permissions' => ['array'],
            'permissions.*' => [Rule::in(array_keys(config('permissions.list')))],
        ]);
        $actor = $request->user();
        if ($user->isAdmin() || $data['role'] === 'admin') {
            $this->requireAdmin($actor);
        }
        if ($user->is($actor) && $actor->isAdmin() && $data['role'] !== 'admin') {
            throw ValidationException::withMessages(['role' => 'You cannot remove your own admin role.']);
        }
        if ($user->isAdmin() && $data['role'] !== 'admin' && $this->adminCount() <= 1) {
            throw ValidationException::withMessages(['role' => 'Cannot remove the last admin.']);
        }
        $before = ['role' => $user->role, 'permissions' => $user->effectivePermissions()];
        $perms = $data['role'] === 'admin' ? [] : array_values(array_unique($data['permissions'] ?? []));
        $this->ensureCanGrant($actor, $perms, $user->permissions ?? []);

        $user->forceFill(['role' => $data['role'], 'permissions' => $perms])->save();
        $after = $user->effectivePermissions();
        Audit::log('user.access', ['user', $user->id], [
            'username' => $user->username, 'roleBefore' => $before['role'], 'roleAfter' => $user->role,
            'added' => array_values(array_diff($after, $before['permissions'])),
            'removed' => array_values(array_diff($before['permissions'], $after)),
        ]);

        return back()->with('success', "Access saved for {$user->username}. It applies immediately.");
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'max:200']]);
        $actor = $request->user();
        if ($user->isAdmin() && ! $user->is($actor)) {
            $this->requireAdmin($actor);
        }
        $self = $user->is($actor);
        $user->forceFill([
            'password' => $data['password'],
            'must_change_password' => ! $self, // someone else chose it, so the user must replace it
            'remember_token' => Str::random(60),
        ])->save();
        $this->endSessions($user, $self ? $request->session()->getId() : null);
        Audit::log('user.password', ['user', $user->id], ['username' => $user->username]);

        return back()->with('success', $self ? 'Your password was changed.' : "Password reset. {$user->username} was signed out and must choose a new password.");
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        if ($user->is($actor)) {
            return back()->with('error', 'You cannot delete your own account.');
        }
        if ($user->isAdmin()) {
            $this->requireAdmin($actor);
            if ($this->adminCount() <= 1) {
                return back()->with('error', 'Cannot delete the last admin.');
            }
        }
        $this->endSessions($user);
        $name = $user->username;
        $user->delete(); // messages/notes keep their text; the activity log keeps the username
        Audit::log('user.delete', ['user', $user->id], ['username' => $name]);

        return back()->with('success', "User {$name} deleted. Their activity log stays.");
    }

    /* ------------------------------------------------------------------ */

    private function requireAdmin(User $actor): void
    {
        abort_unless($actor->isAdmin(), 403, 'Only an admin can do this to an admin account.');
    }

    /** A non-admin may only hand out permissions they have (keeping ones the target already had is fine). */
    private function ensureCanGrant(User $actor, array $wanted, array $targetHad): void
    {
        if ($actor->isAdmin()) {
            return;
        }
        $mine = $actor->permissions ?? [];
        $extra = array_diff($wanted, $mine, $targetHad);
        if ($extra) {
            throw ValidationException::withMessages(['permissions' => 'You can only grant permissions you have yourself.']);
        }
    }

    private function adminCount(): int
    {
        return User::where('role', 'admin')->count();
    }

    private function endSessions(User $user, ?string $keepSessionId = null): void
    {
        DB::table('sessions')->where('user_id', $user->id)
            ->when($keepSessionId, fn ($q) => $q->where('id', '<>', $keepSessionId))->delete();
    }
}
