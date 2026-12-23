<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The login that waits for its two-factor code (Fortify keeps it in the session as login.id and
 * login.remember after a correct password), and the limits on guessing that code.
 *
 *  - It expires MAX_AGE_SECONDS after the password was typed (login.started_at); after that the
 *    password has to be typed again, which the login limiter throttles.
 *  - MAX_CONSECUTIVE_FAILURES wrong codes in a row for one account end the pending login too, and
 *    are logged as a warning. The count survives new logins and resets on the first right code,
 *    so past the limit every wrong code costs a fresh password.
 *  - On top of that the "two-factor" rate limiter (FortifyServiceProvider) caps codes per account
 *    per minute, hour and day.
 *
 * With Google2FA's window of 1 about 3 codes in a million are valid at any moment, so 30 guesses
 * a day is roughly a 3 % chance in a whole year for someone who has the password.
 */
final class PendingTwoFactorLogin
{
    public const MAX_AGE_SECONDS = 600;

    public const MAX_CONSECUTIVE_FAILURES = 10;

    public const STARTED_AT = 'login.started_at';

    /** The session keys Fortify (and we) keep for a pending login. */
    private const KEYS = ['login.id', 'login.remember', self::STARTED_AT];

    /** TwoFactorAuthenticationChallenged: the password was right, the clock starts. */
    public static function start(Session $session): void
    {
        $session->put(self::STARTED_AT, now()->getTimestamp());
    }

    /** True when there is a pending login and it is older than MAX_AGE_SECONDS (or undated). */
    public static function expired(Session $session): bool
    {
        if (! $session->has('login.id')) {
            return false;
        }

        $started = $session->get(self::STARTED_AT);

        return ! is_int($started) || now()->getTimestamp() - $started > self::MAX_AGE_SECONDS;
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::KEYS);
    }

    /** TwoFactorAuthenticationFailed: count it; past the limit, the password is needed again. */
    public static function failed(User $user, Request $request): void
    {
        $key = self::failuresKey($user);
        Cache::add($key, 0, now()->addDay());
        $failures = (int) Cache::increment($key);

        if ($failures < self::MAX_CONSECUTIVE_FAILURES) {
            return;
        }

        if ($request->hasSession()) {
            self::forget($request->session());
        }

        Log::warning('Two-factor: too many wrong codes in a row; the pending login was ended.', [
            'user_id' => $user->getKey(),
            'consecutive_failures' => $failures,
            'ip' => $request->ip(),
        ]);
    }

    /** ValidTwoFactorAuthenticationCodeProvided: the run of wrong codes is over. */
    public static function succeeded(User $user): void
    {
        Cache::forget(self::failuresKey($user));
    }

    public static function consecutiveFailures(User $user): int
    {
        return (int) Cache::get(self::failuresKey($user), 0);
    }

    private static function failuresKey(User $user): string
    {
        return 'two-factor-failures:'.$user->getKey();
    }
}
