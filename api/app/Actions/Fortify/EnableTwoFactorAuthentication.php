<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnableTwoFactorAuthentication;

/**
 * Fortify's "enable 2FA", with one guard: `force` (a new secret) only applies while the setup is
 * unconfirmed. Fortify would otherwise swap the secret and the recovery codes of a confirmed
 * account and keep it confirmed, so the next login would ask for a code from a secret the user
 * never saw. A confirmed account changes authenticator apps by disabling 2FA first.
 */
class EnableTwoFactorAuthentication extends FortifyEnableTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  bool  $force
     */
    public function __invoke($user, $force = false): void
    {
        if ($user->two_factor_confirmed_at !== null) {
            $force = false;
        }

        parent::__invoke($user, $force);
    }
}
