<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `perm:a,b`: the user needs at least one of the listed permissions. */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        abort_unless($request->user()?->hasPermission(...$permissions), 403, 'You do not have permission to do this.');

        return $next($request);
    }
}
