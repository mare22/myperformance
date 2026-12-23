<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated as BaseRedirectIfAuthenticated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "guest" middleware for an API-only backend: a signed-in user calling a guest-only route
 * (login, two-factor challenge) gets 409 "already_authenticated" as JSON instead of a redirect to
 * an HTML page the SPA cannot use.
 */
class RedirectIfAuthenticated extends BaseRedirectIfAuthenticated
{
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        foreach (empty($guards) ? [null] : $guards as $guard) {
            if (Auth::guard($guard)->check()) {
                return response()->json([
                    'message' => 'Already signed in.',
                    'code' => 'already_authenticated',
                ], Response::HTTP_CONFLICT);
            }
        }

        return $next($request);
    }
}
