<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 8;      // per IP ...
    private const DECAY_SECONDS = 900;   // ... in 15 minutes

    public function show(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        $key = 'login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            Audit::log('auth.login_blocked', username: $data['username']);
            throw ValidationException::withMessages([
                'username' => 'Too many failed attempts. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.',
            ]);
        }

        // Usernames are case-insensitive (as in the old app).
        $user = User::whereRaw('lower(username) = ?', [strtolower($data['username'])])->first();
        // Check a hash even for unknown users so both cases take the same time.
        $ok = Hash::check($data['password'], $user?->password ?? Hash::make(Str::random(16)));
        if (! $user || ! $ok) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            Audit::log('auth.login_failed', username: $data['username']);
            throw ValidationException::withMessages(['username' => 'Invalid username or password.']);
        }

        RateLimiter::clear($key);
        Auth::login($user, remember: true);
        $request->session()->regenerate();
        Audit::log('auth.login', details: ['userAgent' => mb_substr((string) $request->userAgent(), 0, 200)], user: $user);

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        Audit::log('auth.logout');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
