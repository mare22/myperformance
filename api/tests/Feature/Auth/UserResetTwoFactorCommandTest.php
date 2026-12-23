<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| mp:user-reset-2fa: the way back in when both the authenticator phone and the recovery codes are
| lost. The console runs ResetTwoFactor: every open session ends, the next sign-in goes to the
| setup, and nothing secret reaches the output.
*/

uses(RefreshDatabase::class);

const RECOVERY_CODE = 'synthetic-code-0001';

it('turns the account\'s two-step off from the console: every session ends, the next sign-in needs the password alone', function () {
    $user = User::factory()->withTwoFactor([RECOVERY_CODE])->create();
    $user->createToken('synthetic');
    $remember = $user->remember_token;

    // the account's session on some device, signed in with password and TOTP
    $this->withHeader('Referer', 'https://app.example.test/');
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp())->assertNoContent();
    $this->getJson('/api/v1/user')->assertOk();
    $session = session()->all();

    $this->artisan('mp:user-reset-2fa', ['email' => strtoupper($user->email), '--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('is off')
        ->doesntExpectOutputToContain(UserFactory::TOTP_SECRET)
        ->doesntExpectOutputToContain(RECOVERY_CODE);

    $user->refresh();
    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->session_epoch)->toBe(1)
        ->and($user->remember_token)->not->toBe($remember)
        ->and($user->tokens()->count())->toBe(0);

    // the open session ends on its next request
    freshGuards();
    $this->flushSession();
    $this->withSession($session)->getJson('/api/v1/user')->assertUnauthorized()->assertJsonPath('code', 'session_ended');

    // a new sign-in with the password alone, and the app is open
    freshGuards();
    $this->flushSession();
    login($user)->assertOk()->assertJson(['two_factor' => false]);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', false);
    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();
});

it('asks first, and changes nothing on a no', function () {
    $user = User::factory()->withTwoFactor()->create();
    $question = sprintf(
        'Turn two-step verification off for %s (id %d, two-step on)? Every open session of the account ends and the next sign-in needs the password alone.',
        $user->email,
        $user->id,
    );

    $this->artisan('mp:user-reset-2fa', ['email' => $user->email])
        ->expectsConfirmation($question, 'no')
        ->expectsOutputToContain('Nothing changed')
        ->assertFailed();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->session_epoch)->toBe(0);

    $this->artisan('mp:user-reset-2fa', ['email' => $user->email])
        ->expectsConfirmation($question, 'yes')
        ->assertSuccessful();

    expect($user->refresh()->two_factor_confirmed_at)->toBeNull()
        ->and($user->session_epoch)->toBe(1);
});

it('changes nothing without an answer when nobody can be asked (--no-interaction)', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->artisan('mp:user-reset-2fa', ['email' => $user->email, '--no-interaction' => true])
        ->expectsOutputToContain('--force')
        ->assertFailed();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();
});

it('refuses an address no account has', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->artisan('mp:user-reset-2fa', ['email' => 'nobody@example.test', '--force' => true])->assertFailed();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();
});
