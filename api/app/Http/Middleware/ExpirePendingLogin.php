<?php

namespace App\Http\Middleware;

use App\Auth\PendingTwoFactorLogin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A login waiting for its two-factor code lasts PendingTwoFactorLogin::MAX_AGE_SECONDS (10 min)
 * from the password. Older ones are dropped before Fortify sees the request, so the challenge
 * answers as if there were no pending login (422) and the password has to be typed again.
 * Runs on the "web" group (bootstrap/app.php), after the session has started.
 */
class ExpirePendingLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && PendingTwoFactorLogin::expired($request->session())) {
            PendingTwoFactorLogin::forget($request->session());
        }

        return $next($request);
    }
}
