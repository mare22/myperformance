<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether the browser keeps the session cookie depends on "remember me" at login:
 *  - remembered: the session cookie lasts 90 days (renewed on every request) and Laravel's
 *    remember-me cookie (auth.guards.web.remember, 90 days) can restore a lost session;
 *  - not remembered: the session cookie dies with the browser.
 * The server keeps the session for as long (App\Session\TieredCacheSessionHandler): 90 days
 * remembered, 12 hours since the last request otherwise, 15 minutes while nobody is signed in.
 *
 * The choice is stored in the session as "auth.remember" by the Login listener
 * (FortifyServiceProvider). StartSession writes the cookie after this middleware returns, and it
 * reads session.expire_on_close at that moment, so setting it here is enough.
 */
class SessionCookieFollowsRemember
{
    public const SESSION_KEY = 'auth.remember';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->hasSession()) {
            config(['session.expire_on_close' => ! $request->session()->get(self::SESSION_KEY, false)]);
        }

        return $response;
    }
}
