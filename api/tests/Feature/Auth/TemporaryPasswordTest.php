<?php

use App\Actions\Users\ResetTemporaryPassword;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/** An account mp:user-reset-password gave a temporary password, two-factor off: [user, temporary password]. */
function withTemporaryPassword(): array
{
    $user = User::factory()->create(['email' => 'someone@example.test']);
    $password = app(ResetTemporaryPassword::class)($user);

    return [$user->refresh(), $password];
}

it('gives a reset account a temporary password that expires after 72 hours', function () {
    [$user] = withTemporaryPassword();

    expect($user->hasTemporaryPassword())->toBeTrue()
        ->and($user->temporary_password_expires_at->between(now()->addHours(72)->subMinute(), now()->addHours(72)))->toBeTrue();
});

it('refuses an expired temporary password with the same answer as a wrong one', function () {
    [$user, $password] = withTemporaryPassword();
    $unknown = login('nobody@example.test', 'whatever')->assertUnprocessable()->json('errors.email');

    $this->travel(73)->hours();

    expect(login($user, $password)->assertUnprocessable()->json('errors.email'))->toBe($unknown);
    $this->assertGuest();
});

it('makes the user replace the temporary password before anything else', function () {
    [$user, $password] = withTemporaryPassword();
    login($user, $password)->assertOk()->assertJson(['two_factor' => false]);

    $this->getJson('/api/v1/user')->assertOk()
        ->assertJsonPath('data.two_factor_enabled', false)
        ->assertJsonPath('data.password_change_required', true);

    // nothing else opens until the password is changed, the two-factor setup included
    $this->patchJson('/api/v1/user', ['locale' => 'en'])
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->postJson('/api/v1/user/confirm-password', ['password' => $password])
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->withSession(['auth.password_confirmed_at' => time()])->postJson('/api/v1/user/two-factor-authentication')
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');

    $this->putJson('/api/v1/user/password', [
        'current_password' => $password,
        'password' => 'my very own password',
        'password_confirmation' => 'my very own password',
    ])->assertOk();

    expect($user->refresh()->hasTemporaryPassword())->toBeFalse();
    $this->getJson('/api/v1/user')->assertJsonPath('data.password_change_required', false);
    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();
});

it('asks an account with two-factor for its code first, then for the new password', function () {
    $user = User::factory()->withTwoFactor()->create();
    $password = app(ResetTemporaryPassword::class)($user);

    login($user->refresh(), $password)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp())->assertNoContent();

    $this->patchJson('/api/v1/user', ['locale' => 'en'])
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    $this->putJson('/api/v1/user/password', [
        'current_password' => $password,
        'password' => 'my very own password',
        'password_confirmation' => 'my very own password',
    ])->assertOk();
    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();
});

it('cycles the remember token and the session id when two-factor is confirmed', function () {
    $user = User::factory()->create();
    login($user, remember: true)->assertOk();
    $tokenBefore = $user->refresh()->getRememberToken();
    $sessionBefore = session()->getId();

    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
    $secret = $this->getJson('/api/v1/user/two-factor-secret-key')->json('secretKey');
    $response = $this->postJson('/api/v1/user/confirmed-two-factor-authentication', ['code' => totp($secret)])->assertOk();

    $tokenAfter = $user->refresh()->getRememberToken();
    expect($tokenAfter)->not->toBe($tokenBefore)
        ->and(session()->getId())->not->toBe($sessionBefore);

    // This device keeps going, with a remember-me cookie for the new token.
    $recaller = $response->getCookie(Auth::guard('web')->getRecallerName());
    expect($recaller)->not->toBeNull()
        ->and(explode('|', $recaller->getValue())[1] ?? null)->toBe($tokenAfter);
    $this->assertAuthenticatedAs($user);
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk();
});

it('keeps two-factor when the password is reset to a temporary one', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->artisan('mp:user-reset-password', [
        'email' => $user->email,
        '--password-file' => $file = sys_get_temp_dir().'/mp-reset-'.bin2hex(random_bytes(6)),
    ])->assertSuccessful();

    try {
        $password = trim(file_get_contents($file));
        expect(fileperms($file) & 0777)->toBe(0600)
            ->and(Hash::check($password, $user->refresh()->password))->toBeTrue()
            ->and($user->hasTemporaryPassword())->toBeTrue()
            ->and($user->hasConfirmedTwoFactor())->toBeTrue();
    } finally {
        @unlink($file);
    }
});
