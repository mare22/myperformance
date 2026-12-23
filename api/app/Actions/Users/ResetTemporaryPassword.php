<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * A new temporary password for an account (an expired one, or a forgotten password): it replaces
 * the old one, expires after User::TEMPORARY_PASSWORD_HOURS and must be changed after the next
 * sign-in. Every other session ends (the password hash changes, which Sanctum's
 * AuthenticateSession checks, and the session epoch is raised, EndStaleSessions, which also
 * reaches the web routes and an idle session), remember-me cookies stop working (new remember
 * token) and API tokens are deleted. Two-factor stays as it is.
 */
class ResetTemporaryPassword
{
    public function __construct(private readonly GenerateTemporaryPassword $generatePassword) {}

    /**
     * @param  string|null  $password  a password generated beforehand (GenerateTemporaryPassword), or null for a new one
     * @return string the plain temporary password (never stored)
     */
    public function __invoke(User $user, ?string $password = null): string
    {
        $password ??= ($this->generatePassword)();

        $user->forceFill([
            'password' => $password,
            'temporary_password_expires_at' => now()->addHours(User::TEMPORARY_PASSWORD_HOURS),
            'session_epoch' => (int) $user->session_epoch + 1,
        ]);
        $user->setRememberToken(Str::random(60));
        $user->save();
        $user->tokens()->delete();

        return $password;
    }
}
