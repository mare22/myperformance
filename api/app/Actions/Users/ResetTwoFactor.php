<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns an account's two-factor off from the console (a lost phone; mp:user-reset-2fa): the TOTP
 * secret, the recovery codes and the confirmation are cleared, so the next sign-in needs the
 * password alone and two-factor can be turned on again in Settings. Every open session ends, idle
 * ones included (the session epoch is raised: EndStaleSessions signs each out on its next request,
 * so the lost phone's session can neither enrol its own authenticator nor come back to life once
 * the account has two-factor again), remember-me cookies stop working (new remember token) and
 * API tokens are deleted.
 */
class ResetTwoFactor
{
    public function __invoke(User $user): User
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'session_epoch' => (int) $user->session_epoch + 1,
        ]);
        $user->setRememberToken(Str::random(60));
        $user->save();
        $user->tokens()->delete();

        return $user;
    }
}
