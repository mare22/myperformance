<?php

namespace App\Providers;

use App\Actions\Fortify\AuthenticateUser;
use App\Actions\Fortify\EnableTwoFactorAuthentication;
use App\Actions\Fortify\UpdateUserPassword;
use App\Auth\PendingTwoFactorLogin;
use App\Auth\SessionGuard;
use App\Http\Middleware\EndStaleSessions;
use App\Http\Middleware\SessionCookieFollowsRemember;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;

/**
 * Fortify, headless: JSON endpoints under /api/v1 (config/fortify.php) for the SPA. Login,
 * logout, two-factor (TOTP, confirmed on enable, recovery codes), password confirmation and
 * password update. No registration, no password reset by email.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A new secret only while the setup is unconfirmed (see the class).
        $this->app->bind(FortifyEnableTwoFactorAuthentication::class, EnableTwoFactorAuthentication::class);
    }

    public function boot(): void
    {
        // The "web" guard (config/auth.php, driver mp-session): Laravel's session guard with the
        // app's own remember-me cookie (App\Auth\SessionGuard). Built as AuthManager builds its own.
        Auth::extend('mp-session', function (Application $app, string $name, array $config): SessionGuard {
            $guard = new SessionGuard(
                $name,
                $app['auth']->createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });

        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Email + password; an expired temporary password is refused.
        Fortify::authenticateUsing(app(AuthenticateUser::class));

        // Fortify's own pipeline (the login limits are App\Http\Middleware\ThrottleLoginFailures).
        // Signing in is not a password confirmation: turning two-factor on, or reading its secret
        // or recovery codes, asks for the password again.
        Fortify::authenticateThrough(fn (Request $request) => array_filter([
            config('fortify.lowercase_usernames') ? CanonicalizeUsername::class : null,
            RedirectIfTwoFactorAuthenticatable::class,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ]));

        // The web copy says "at least 10 characters" (settings.password.hint/invalid in web/src/i18n).
        Password::defaults(fn () => Password::min(10)->max(255));

        // Remember the "remember me" choice in the session; the session cookie follows it. The
        // session also keeps the account's session epoch it signed in under (EndStaleSessions).
        Event::listen(Login::class, function (Login $event): void {
            $request = request();

            if ($request->hasSession()) {
                $request->session()->put(SessionCookieFollowsRemember::SESSION_KEY, $event->remember);
                if ($event->user instanceof User) {
                    EndStaleSessions::remember($request, $event->user);
                }
            }
        });

        // After a password change, sign this device in again: a fresh session hash (or Sanctum's
        // AuthenticateSession would sign it out with the others) and, if it was remembered, a
        // fresh remember-me cookie for the new remember token.
        Event::listen(PasswordUpdatedViaController::class, function (PasswordUpdatedViaController $event): void {
            $request = request();

            if ($request->hasSession()) {
                Auth::guard('web')->login(
                    $event->user,
                    (bool) $request->session()->get(SessionCookieFollowsRemember::SESSION_KEY, false),
                );
            }
        });

        // Two-factor: the pending login gets a start time (it expires after 10 minutes,
        // ExpirePendingLogin), wrong codes are counted per account and a run of them ends the
        // pending login (App\Auth\PendingTwoFactorLogin), and a right code ends the run.
        Event::listen(TwoFactorAuthenticationChallenged::class, function (): void {
            if (request()->hasSession()) {
                PendingTwoFactorLogin::start(request()->session());
            }
        });
        Event::listen(TwoFactorAuthenticationFailed::class, function (TwoFactorAuthenticationFailed $event): void {
            PendingTwoFactorLogin::failed($event->user, request());
        });
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, function (ValidTwoFactorAuthenticationCodeProvided $event): void {
            PendingTwoFactorLogin::succeeded($event->user);
        });

        // Two-factor just confirmed: whatever was signed in before it (a remember-me cookie from
        // a password-only login, say) must not inherit the new protection. A new remember token
        // voids every remember-me cookie, and this device is signed in again with a new session
        // id (and a new remember-me cookie, if it was remembered).
        Event::listen(TwoFactorAuthenticationConfirmed::class, function (TwoFactorAuthenticationConfirmed $event): void {
            $user = $event->user;
            $user->setRememberToken(Str::random(60));
            $user->save();

            $request = request();
            $guard = Auth::guard('web');

            if ($request->hasSession() && $guard->check() && $guard->id() === $user->getAuthIdentifier()) {
                $guard->login($user, (bool) $request->session()->get(SessionCookieFollowsRemember::SESSION_KEY, false));
            }
        });

        // Login: 5 a minute per email and address, and 30 an hour per email from anywhere (an
        // address is cheap to change; another container on the proxy network could even fake one).
        // Only failed sign-ins count: App\Http\Middleware\ThrottleLoginFailures applies these.
        RateLimiter::for('login', function (Request $request) {
            $email = self::stringInput($request, Fortify::username());

            return [
                Limit::perMinute(5)->by('login:'.Str::transliterate(Str::lower($email).'|'.$request->ip())),
                Limit::perHour(30)->by('login-account:'.Str::transliterate(Str::lower(trim($email)))),
            ];
        });

        // The challenge is only reachable after a correct password, but a 6-digit code is still
        // guessable without a limit: per pending login 5 a minute, 15 an hour and 30 a day (the
        // pending login is the user id, so these are per account), and 10 a minute per address.
        RateLimiter::for('two-factor', function (Request $request) {
            $pending = $request->hasSession() ? $request->session()->get('login.id') : null;
            $key = is_int($pending) || is_string($pending) ? 'user:'.$pending : 'none|'.$request->ip();

            return [
                Limit::perMinute(5)->by('two-factor:'.$key),
                Limit::perHour(15)->by('two-factor-hour:'.$key),
                Limit::perDay(30)->by('two-factor-day:'.$key),
                Limit::perMinute(10)->by('two-factor-ip:'.$request->ip()),
            ];
        });

        // Turning two-factor off checks the password and a 6-digit code (or a recovery code): the
        // limits of the sign-in challenge, per account - 5 a minute, 15 an hour, 30 a day - so
        // someone holding the session and the password cannot guess the code either.
        RateLimiter::for('two-factor-off', function (Request $request) {
            $key = 'user:'.($request->user()?->getAuthIdentifier() ?? 'none|'.$request->ip());

            return [
                Limit::perMinute(5)->by('two-factor-off:'.$key),
                Limit::perHour(15)->by('two-factor-off-hour:'.$key),
                Limit::perDay(30)->by('two-factor-off-day:'.$key),
            ];
        });

        // Changing the password and confirming it both check the current password: 5 a minute per
        // user (App\Http\Middleware\ThrottlePasswordChecks puts this on those routes).
        RateLimiter::for('password', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(5)->by('password:'.($user ? 'user:'.$user->getAuthIdentifier() : $request->ip()));
        });
    }

    /** A request field as a string; an array or a number sent instead counts as empty. */
    private static function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
