<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => [...$this->passwordRules(), 'different:current_password'],
        ], [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword');

        // A new remember token: other devices' remember-me cookies stop working. Their sessions
        // end on their next request (Sanctum's AuthenticateSession, on the api and web groups,
        // sees the old password hash); this device is signed in again by the
        // PasswordUpdatedViaController listener. A temporary password is now replaced.
        $user->forceFill([
            'password' => Hash::make($input['password']),
            'remember_token' => Str::random(60),
            'temporary_password_expires_at' => null,
        ])->save();
    }
}
