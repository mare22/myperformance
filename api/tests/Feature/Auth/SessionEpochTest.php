<?php

use App\Actions\Users\ResetTemporaryPassword;
use App\Actions\Users\ResetTwoFactor;
use App\Http\Middleware\EndStaleSessions;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;

/*
| A console reset (two-factor, a new temporary password) ends every session the account has open,
| idle ones included: the session epoch is raised and EndStaleSessions signs out a session from an
| older epoch on its next request (401 session_ended). Without it, a lost phone's session would
| live on through the reset and still be signed in once the account has two-factor again.
*/

uses(RefreshDatabase::class);

/** The user signed in through the SPA flow (password, then TOTP): a real session with its epoch. */
function signedInSession(User $user): void
{
    test()->withHeader('Referer', 'https://app.example.test/');
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp())->assertNoContent();
    test()->getJson('/api/v1/user')->assertOk();
    expect(session(EndStaleSessions::SESSION_KEY))->toBe((int) $user->refresh()->session_epoch);
}

/** The account sets two-factor up again elsewhere (what the factory's withTwoFactor state stores). */
function reenrolTwoFactor(User $user): void
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(UserFactory::TOTP_SECRET),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['aaaa-bbbb'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
}

it('ends a session opened before reset-two-factor, even after the account set two-factor up again', function () {
    $user = User::factory()->withTwoFactor()->create();
    signedInSession($user);

    app(ResetTwoFactor::class)($user->refresh());
    reenrolTwoFactor($user->refresh());
    freshGuards(); // a new request: the guard reads the account again

    $this->getJson('/api/v1/user')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    freshGuards();
    $this->getJson('/api/v1/user')->assertUnauthorized(); // signed out for good, not just once
    $this->assertGuest();
});

it('never lets the old session enrol its own authenticator, even with the password confirmed', function () {
    $user = User::factory()->withTwoFactor()->create();
    signedInSession($user);
    $this->withSession(['auth.password_confirmed_at' => time()]);

    app(ResetTwoFactor::class)($user->refresh());
    freshGuards();

    $this->postJson('/api/v1/user/two-factor-authentication')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    expect($user->refresh()->two_factor_secret)->toBeNull();
});

it('lets a sign-in after the reset in with the password alone, and on to a new setup', function () {
    $user = User::factory()->withTwoFactor()->create();
    app(ResetTwoFactor::class)($user);

    $this->withHeader('Referer', 'https://app.example.test/');
    login($user->refresh())->assertOk()->assertJson(['two_factor' => false]);
    expect(session(EndStaleSessions::SESSION_KEY))->toBe(1);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', false);
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
});

it('ends every session on a new temporary password, on the web routes too', function () {
    $user = User::factory()->withTwoFactor()->create();
    signedInSession($user);

    app(ResetTemporaryPassword::class)($user->refresh());
    freshGuards();

    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertUnauthorized();
    $this->assertGuest();
});

it('keeps the sessions of an account nothing has reset, and a session that carries no epoch', function () {
    $user = User::factory()->withTwoFactor()->create();
    signedInSession($user);
    freshGuards();
    $this->getJson('/api/v1/user')->assertOk();

    // a session that carries no epoch counts as epoch 0: fine while the account is at 0
    session()->forget(EndStaleSessions::SESSION_KEY);
    freshGuards();
    $this->getJson('/api/v1/user')->assertOk();

    $user->forceFill(['session_epoch' => 1])->save();
    freshGuards();
    $this->getJson('/api/v1/user')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
});

it('ends the session after the console command too, and keeps the remember token of the device that signed in since', function () {
    $user = User::factory()->withTwoFactor()->create();
    signedInSession($user);
    $stale = session()->all();

    freshGuards();
    $this->flushSession();
    $this->artisan('mp:user-reset-2fa', ['email' => $user->email, '--force' => true])->assertSuccessful();
    expect($user->refresh()->session_epoch)->toBe(1);
    $remember = $user->remember_token;

    // the old session asks again
    freshGuards();
    $this->flushSession();
    $this->withSession($stale)->getJson('/api/v1/user')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    expect($user->refresh()->remember_token)->toBe($remember);
});
