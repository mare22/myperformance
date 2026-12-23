<?php

use App\Http\Middleware\EndStaleSessions;
use App\Http\Middleware\ExpirePendingLogin;
use App\Http\Middleware\LimitNewSessions;
use App\Http\Middleware\NoStoreResponses;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SessionCookieFollowsRemember;
use App\Http\Middleware\SetLocaleFromUser;
use App\Http\Middleware\ThrottleLoginFailures;
use App\Http\Middleware\ThrottlePasswordChecks;
use App\Http\Middleware\ValidateCsrfToken;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as BaseValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // No framework /up page: the health check is GET /api/v1/health (JSON), and the
        // containers' healthchecks probe php-fpm and nginx directly (compose.yaml).
    )
    // Every session is started by LimitNewSessions: a budget on new sessions per address, in the
    // web group and in Sanctum's stateful API middleware alike (both resolve StartSession).
    ->withSingletons([
        StartSession::class => fn (Application $app) => new LimitNewSessions(
            $app->make(SessionManager::class),
            fn () => $app->make(CacheFactory::class),
            $app->make(RateLimiter::class),
        ),
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA auth: requests from the stateful domains (config/sanctum.php) get the
        // session, cookie encryption and CSRF check on the api group too.
        $middleware->statefulApi();

        // The CSRF token cookie has the app's own name (App\Http\Middleware\ValidateCsrfToken);
        // Sanctum's stateful API middleware uses the same class (config/sanctum.php).
        $middleware->web(replace: [BaseValidateCsrfToken::class => ValidateCsrfToken::class]);

        $middleware->alias([
            'guest' => RedirectIfAuthenticated::class,
        ]);

        // A plan's text arrives as it was typed: the lines an import answer names are counted
        // from its first line, blank ones included (App\Domain\Plans\Writes\PlanImport).
        $middleware->trimStrings(except: ['source_md']);

        // On every route, present and future: a session from before a console reset (two-factor,
        // a new temporary password) is ended, a temporary password must be changed before
        // anything else, the password checks are throttled, the session cookie follows "remember
        // me", the locale follows the user, and no answer is stored in the browser's cache.
        $everywhere = [
            EndStaleSessions::class,
            RequirePasswordChange::class,
            ThrottlePasswordChecks::class,
            SessionCookieFollowsRemember::class,
            SetLocaleFromUser::class,
            NoStoreResponses::class,
        ];

        // Fortify's routes live on the web group. The api group gets Sanctum's AuthenticateSession
        // from statefulApi(); the web group gets it here, so a session from before a password
        // change is signed out on Fortify's routes too (the 2FA secret and recovery codes).
        // A login that waits too long for its two-factor code is dropped.
        // Failed sign-ins are counted on the login route (ThrottleLoginFailures).
        $middleware->appendToGroup('web', [AuthenticateSession::class, ExpirePendingLogin::class, ThrottleLoginFailures::class, ...$everywhere]);
        $middleware->appendToGroup('api', $everywhere);

        // ...and they run after the route's auth middleware, so they see the authenticated user,
        // in this order. Each call inserts right after AuthenticatesRequests, hence the reverse.
        $afterAuth = [
            AuthenticateSession::class,
            EndStaleSessions::class,
            RequirePasswordChange::class,
            ThrottlePasswordChecks::class,
            SessionCookieFollowsRemember::class,
            SetLocaleFromUser::class,
        ];
        foreach (array_reverse($afterAuth) as $class) {
            $middleware->appendToPriorityList(AuthenticatesRequests::class, $class);
        }

        // Only reached by non-JSON requests outside /api (the SPA owns /login).
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // a Garmin Personal API key never goes back into a session
        $exceptions->dontFlash(['api_key']);
        // The backend is an API: errors under /api (Fortify's routes included) are always JSON.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
