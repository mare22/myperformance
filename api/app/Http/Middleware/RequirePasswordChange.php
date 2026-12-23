<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A temporary password (from mp:user-reset-password, or a throwaway made with mp:e2e-user
 * create --setup) must be replaced before anything else. Until then every route outside the list
 * below answers 403 with code "password_change_required".
 *
 * Deny by default: this runs on the whole "web" and "api" groups (bootstrap/app.php), so a new
 * route is covered without anyone remembering to add it. Sorted after the auth middleware, so the
 * user it checks is the one the route authenticated.
 */
class RequirePasswordChange
{
    /** Route names a signed-in user with a temporary password may still use. */
    public const ALLOWED_ROUTES = [
        'api.v1.health',
        'api.v1.user.show',
        'sanctum.csrf-cookie',
        'login.store',
        'two-factor.login.store',
        'logout',
        'user-password.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        $user = $request->user();

        if ($user instanceof User && $user->hasTemporaryPassword()) {
            return response()->json([
                'message' => 'The temporary password must be changed first.',
                'code' => 'password_change_required',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
