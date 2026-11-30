<?php

use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequirePermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->alias([
            'perm' => RequirePermission::class,
            'password.changed' => EnsurePasswordChanged::class,
        ]);
        // Meta cannot send a CSRF token; the webhook checks Meta's signature instead.
        $middleware->validateCsrfTokens(except: ['webhooks/whatsapp']);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
        // A reverse proxy on this machine (nginx on the server, cloudflared when testing) terminates HTTPS:
        // trust its X-Forwarded-* headers so generated links and redirects use https.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
