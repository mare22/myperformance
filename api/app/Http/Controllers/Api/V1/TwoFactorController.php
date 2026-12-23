<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * Turning two-factor off. Fortify's own route for it asks only for a recently confirmed password,
 * which a session keeps for hours: a stolen session could then drop the second factor by itself.
 * This one takes the proof in the request, every time: the current password and either a code
 * from the authenticator or an unused recovery code. Turning it on stays Fortify's flow.
 */
class TwoFactorController extends Controller
{
    /**
     * DELETE /api/v1/user/two-factor-authentication {password, code | recovery_code}: 204 and
     * two-factor is off (secret, recovery codes and confirmation cleared); 422 with `errors` on
     * `password`, `code` or `recovery_code` and nothing changed. A setup that was started and
     * never confirmed protects nothing yet: the password alone clears it.
     */
    public function destroy(Request $request, DisableTwoFactorAuthentication $disable, TwoFactorAuthenticationProvider $totp): Response
    {
        /** @var User $user */
        $user = $request->user();

        $password = $request->input('password');
        if (! is_string($password) || $password === '' || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => [__('auth.password')]]);
        }

        if ($user->hasConfirmedTwoFactor()) {
            $code = $request->input('code');
            $recovery = $request->input('recovery_code');
            if (is_string($code) && $code !== '') {
                $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
                if (! $totp->verify($secret, preg_replace('/\s+/', '', $code) ?? '')) {
                    throw ValidationException::withMessages(['code' => [__('The provided two factor authentication code was invalid.')]]);
                }
            } elseif (is_string($recovery) && $recovery !== '') {
                $known = collect($user->two_factor_recovery_codes === null ? [] : $user->recoveryCodes())->contains(fn ($one) => is_string($one) && hash_equals($one, trim($recovery)));
                if (! $known) {
                    throw ValidationException::withMessages(['recovery_code' => [__('The provided two factor recovery code was invalid.')]]);
                }
            } else {
                throw ValidationException::withMessages(['code' => [__('validation.required', ['attribute' => 'code'])]]);
            }
        }

        $disable($user);

        return response()->noContent();
    }
}
