<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify's routes that check the current password for a signed-in user (password change, password
 * confirmation) have no limiter of their own; without one a stolen session can guess the password
 * as fast as the server answers. This puts the "password" rate limiter (FortifyServiceProvider:
 * 5 a minute per user) on them. Runs on the "web" group, sorted after the auth middleware.
 * (Turning two-factor off has its own, stricter limiter on its route: "two-factor-off".)
 */
class ThrottlePasswordChecks
{
    /** Route names that take the current password. */
    public const ROUTES = [
        'user-password.update',
        'password.confirm.store',
    ];

    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->route()?->getName(), self::ROUTES, true)) {
            return $next($request);
        }

        return $this->throttle->handle($request, $next, 'password');
    }
}
