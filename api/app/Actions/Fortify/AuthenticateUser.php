<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Fortify;

/**
 * Fortify's credential check (Fortify::authenticateUsing): email + password, and a temporary
 * password must not have expired. Each refusal gets the same "wrong
 * credentials" answer as a wrong password, so the login form says nothing about which accounts
 * exist.
 *
 * Nor does the timing: an unknown email is checked against a dummy hash of the same cost, so both
 * paths do exactly one bcrypt, and the whole check is padded to MIN_MICROSECONDS (a Timebox),
 * which is above one bcrypt at cost 12 (about 0.2 s).
 *
 * Fortify calls this twice per login (the 2FA redirect step, then the login step); the answer is
 * kept on the request so the password is hashed once.
 */
class AuthenticateUser
{
    public const MIN_MICROSECONDS = 500_000;

    private const ATTRIBUTE = 'mp.authenticated_user';

    public function __invoke(Request $request): ?User
    {
        if ($request->attributes->has(self::ATTRIBUTE)) {
            return $request->attributes->get(self::ATTRIBUTE);
        }

        $user = app(Timebox::class)->call(function () use ($request): ?User {
            $email = Str::lower(trim(self::string($request->input(Fortify::username()))));
            $password = self::string($request->input('password'));

            $user = $email === '' ? null : User::query()->where('email', $email)->first();

            // One hash check on every path, whether or not the account exists.
            $valid = Hash::check($password, $user?->password ?? self::dummyHash());

            if (! $user || ! $valid || $user->temporaryPasswordExpired()) {
                return null;
            }

            if (Hash::needsRehash($user->password)) {
                $user->forceFill(['password' => $password])->save();
            }

            return $user;
        }, self::MIN_MICROSECONDS);

        $request->attributes->set(self::ATTRIBUTE, $user);

        return $user;
    }

    /** A hash of a random secret at the configured cost, made once and then cached. */
    private static function dummyHash(): string
    {
        $key = 'auth:dummy-hash:'.md5(serialize(config('hashing')));

        return Cache::rememberForever($key, fn (): string => Hash::make(Str::random(40)));
    }

    /** An array or a number sent where a string belongs counts as empty. */
    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
