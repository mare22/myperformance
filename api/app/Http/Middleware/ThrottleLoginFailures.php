<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The login limits (the "login" limiter in FortifyServiceProvider: 5 a minute per email and
 * address, 30 an hour per email from anywhere) counting failed sign-ins only.
 *
 * Laravel's throttle middleware counts every request, so a user who signs in often (or the e2e
 * check) used up the per-account hour as fast as an attacker would. Here every attempt is counted
 * up front (atomic, so parallel guesses cannot slip past the check) and given back when the
 * password was right: the response is a success, either the session or the two-factor challenge
 * (which has its own limiter). A refused attempt is given back too, since it checked nothing.
 * Wrong passwords, unknown or expired accounts and malformed input stay counted.
 *
 * Runs on the web group (bootstrap/app.php) and acts on Fortify's login route only; Fortify's
 * own `throttle:login` is switched off (config/fortify.php, limiters.login = null).
 */
class ThrottleLoginFailures
{
    public const ROUTE = 'login.store';

    public const LIMITER = 'login';

    public function __construct(private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route()?->getName() !== self::ROUTE) {
            return $next($request);
        }

        $limits = $this->limits($request);
        $over = [];

        foreach ($limits as $limit) {
            if ($this->limiter->hit($this->key($limit), $limit->decaySeconds) > $limit->maxAttempts) {
                $over[] = $this->key($limit);
            }
        }

        if ($over !== []) {
            $this->giveBack($limits);
            $retryAfter = max(array_map(fn (string $key): int => $this->limiter->availableIn($key), $over));

            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => $retryAfter]);
        }

        $response = $next($request);

        if ($response->isSuccessful()) {
            $this->giveBack($limits);
        }

        return $response;
    }

    /** @return list<Limit> */
    private function limits(Request $request): array
    {
        $definition = $this->limiter->limiter(self::LIMITER);
        $limits = $definition === null ? [] : $definition($request);

        return array_values(array_filter(
            is_array($limits) ? $limits : [$limits],
            fn (mixed $limit): bool => $limit instanceof Limit,
        ));
    }

    /** @param  list<Limit>  $limits */
    private function giveBack(array $limits): void
    {
        foreach ($limits as $limit) {
            $key = $this->key($limit);

            // never below zero: a window that ran out meanwhile must not hand out a free attempt
            if ((int) $this->limiter->attempts($key) > 0) {
                $this->limiter->decrement($key, $limit->decaySeconds);
            }
        }
    }

    private function key(Limit $limit): string
    {
        return md5(self::LIMITER.$limit->key);
    }
}
