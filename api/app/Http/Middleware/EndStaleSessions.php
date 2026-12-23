<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends every session from before a console reset that must cut an account's sessions off (reset
 * two-factor, a new temporary password): those raise users.session_epoch, a session remembers the
 * epoch it signed in under (SESSION_KEY, written on every Login event), and a session whose epoch
 * is not the account's is signed out on its next request with 401 `session_ended` - idle ones
 * included, which would otherwise come back to life once the account has two-factor again.
 *
 * A session from before the column existed carries no epoch: it is valid only while the account
 * is still at epoch 0. Only session sign-ins are judged; an API token has no session (and the same
 * actions delete the tokens). Runs first on the "web" and "api" groups, after the auth middleware.
 */
class EndStaleSessions
{
    public const SESSION_KEY = 'auth.session_epoch';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $guard = Auth::guard('web');
        if (! $request->session()->has($guard->getName())) {
            return $next($request); // nobody signed in on this session
        }
        $user = $guard->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $epoch = (int) $user->session_epoch;
        $had = $request->session()->get(self::SESSION_KEY);
        if ($epoch === 0 || (is_int($had) && $had === $epoch)) {
            return $next($request);
        }

        // this device only: logout() would also cycle the remember token and void the remember-me
        // cookie of the device the account signed in on since
        $guard->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'This session has ended. Sign in again.',
            'code' => 'session_ended',
        ], Response::HTTP_UNAUTHORIZED);
    }

    /** Called on Login: the session belongs to the account's current epoch. */
    public static function remember(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, (int) $user->session_epoch);
        }
    }
}
