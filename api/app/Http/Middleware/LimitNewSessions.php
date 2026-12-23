<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

/**
 * Laravel's StartSession with a budget on new sessions: a request that would create one (it
 * carries no usable session cookie) counts against `session.new_per_minute` (30) per client
 * address, and over that it gets 429 and no session is made.
 *
 * Every stateful route makes a session for a visitor who has none, not only
 * /sanctum/csrf-cookie (the one path a reverse proxy limits by name), and whatever shares the
 * proxy's Docker network reaches mp-nginx without passing the proxy at all. This is the limit
 * that holds on every route and every path in, so anonymous sessions
 * (App\Session\TieredCacheSessionHandler, 15 min each) cannot be minted in bulk.
 *
 * "Usable": EncryptCookies runs before this, so a forged or tampered cookie arrives as null and
 * counts. A cookie this app issued whose session has since expired is reused as it is: one
 * session per cookie that was already paid for.
 *
 * Bound in place of StartSession (bootstrap/app.php), so the web group and Sanctum's stateful
 * API middleware both use it.
 */
class LimitNewSessions extends StartSession
{
    public const KEY_PREFIX = 'new-session:';

    public function __construct(
        SessionManager $manager,
        ?callable $cacheFactoryResolver,
        private readonly RateLimiter $limiter,
    ) {
        parent::__construct($manager, $cacheFactoryResolver);
    }

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next)
    {
        if ($this->sessionConfigured() && $this->startsNewSession($request)) {
            $key = self::KEY_PREFIX.$request->ip();
            $max = (int) config('session.new_per_minute', 30);

            if ($this->limiter->hit($key, 60) > $max) {
                return new JsonResponse(
                    ['message' => 'Too Many Attempts.'],
                    429,
                    ['Retry-After' => $this->limiter->availableIn($key)],
                );
            }
        }

        return parent::handle($request, $next);
    }

    /** No session cookie, or one that did not decrypt to a session id: a new session follows. */
    private function startsNewSession(Request $request): bool
    {
        $id = $request->cookies->get($this->manager->getSessionConfig()['cookie'] ?? '');

        return ! $this->manager->driver()->isValidId($id);
    }
}
