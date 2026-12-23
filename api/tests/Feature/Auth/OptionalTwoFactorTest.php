<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

/*
| Two-factor is the user's choice. Without it the password alone signs in and nothing is shut;
| turning it on is Fortify's setup behind a typed password; with it on, signing in asks for a
| code; turning it off takes the password and a code (or a recovery code) in the request itself,
| so a session alone - stolen, or left open - can neither drop the second factor nor read its
| secret.
*/

uses(RefreshDatabase::class);

const DISABLE = '/api/v1/user/two-factor-authentication';
const A_RECOVERY_CODE = 'synthetic-recovery-0001';

it('shuts nothing for an account without two-factor, on routes present and future', function () {
    $user = User::factory()->create();
    Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/some-future-thing', fn () => ['ok' => true])
        ->name('api.v1.some-future-thing');

    login($user)->assertOk()->assertJson(['two_factor' => false]);

    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', false);
    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();
    $this->getJson('/api/v1/ai/settings')->assertOk();
    $this->getJson('/api/v1/some-future-thing')->assertOk();
    $this->putJson('/api/v1/user/password', [
        'current_password' => UserFactory::PASSWORD,
        'password' => 'a brand new password',
        'password_confirmation' => 'a brand new password',
    ])->assertOk();
});

it('asks for the code at sign-in once two-factor is on, and only then', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user)->assertOk()->assertJson(['two_factor' => true]);
    $this->getJson('/api/v1/user')->assertUnauthorized();

    challenge(totp())->assertNoContent();
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', true);
});

it('does not count a setup that was started and never confirmed: the password alone still signs in', function () {
    $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);

    login($user)->assertOk()->assertJson(['two_factor' => false]);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', false);
});

it('turns two-factor on only after the password is typed again: signing in is not a confirmation', function () {
    $user = User::factory()->create();
    login($user)->assertOk();

    // a session alone starts no setup and reads no secret
    $this->postJson('/api/v1/user/two-factor-authentication')->assertStatus(423);
    $this->getJson('/api/v1/user/two-factor-secret-key')->assertStatus(423);
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertStatus(423);
    expect($user->refresh()->two_factor_secret)->toBeNull();

    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
    $secret = $this->getJson('/api/v1/user/two-factor-secret-key')->assertOk()->json('secretKey');

    // started, not confirmed: nothing is on yet and nothing is shut
    $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', false);
    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();

    $this->postJson('/api/v1/user/confirmed-two-factor-authentication', ['code' => totp($secret)])->assertOk();
    $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', true);
    expect($this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk()->json())->toHaveCount(8);

    // and the next sign-in asks for the code
    $this->postJson('/api/v1/logout')->assertNoContent();
    freshGuards();
    login($user->refresh())->assertOk()->assertJson(['two_factor' => true]);
});

it('turns two-factor off with the password and a current code', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user);

    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => totp()])->assertNoContent();

    $user->refresh();
    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();
    $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', false);

    freshGuards();
    login($user)->assertOk()->assertJson(['two_factor' => false]);
});

it('turns two-factor off with the password and a recovery code', function () {
    $user = User::factory()->withTwoFactor([A_RECOVERY_CODE, 'synthetic-recovery-0002'])->create();

    $this->actingAs($user)->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'recovery_code' => 'not-a-code'])
        ->assertUnprocessable()->assertJsonValidationErrors('recovery_code');
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();

    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'recovery_code' => A_RECOVERY_CODE])->assertNoContent();
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeFalse();
});

it('never turns two-factor off for a session alone', function (array $body, string $field) {
    $user = User::factory()->withTwoFactor([A_RECOVERY_CODE])->create();
    // the session of a thief, or of a browser left open: signed in, password confirmed a moment ago
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    // the dataset cannot know the current code: it names it
    $body = array_map(fn ($value) => match ($value) {
        'the current code' => totp(),
        'a wrong code' => wrongTotp(),
        default => $value,
    }, $body);

    $this->deleteJson(DISABLE, $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue()
        ->and($user->recoveryCodes())->toBe([A_RECOVERY_CODE]);
})->with([
    'nothing sent' => [[], 'password'],
    'a code without the password' => [['code' => '123456'], 'password'],
    'a wrong password with a right code' => [['password' => 'not the password', 'code' => 'the current code'], 'password'],
    'a wrong password with a recovery code' => [['password' => 'not the password', 'recovery_code' => A_RECOVERY_CODE], 'password'],
    'the password without a code' => [['password' => UserFactory::PASSWORD], 'code'],
    'the password with a wrong code' => [['password' => UserFactory::PASSWORD, 'code' => 'a wrong code'], 'code'],
    'the password with an empty code and no recovery code' => [['password' => UserFactory::PASSWORD, 'code' => '', 'recovery_code' => ''], 'code'],
    'values that are not strings' => [['password' => ['x'], 'code' => ['y']], 'password'],
]);

it('leaves no other route that turns two-factor off: Fortify\'s own is replaced', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->uri() === 'api/v1/user/two-factor-authentication' && in_array('DELETE', $route->methods(), true));

    expect($routes)->toHaveCount(1)
        ->and($routes->first()->getName())->toBe('api.v1.user.two-factor.disable')
        ->and(Route::has('two-factor.disable'))->toBeFalse();

    // a confirmed password alone, which is all Fortify's route asked for, turns nothing off
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(DISABLE)->assertUnprocessable();
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});

it('limits the guesses at the password and the code like the sign-in challenge: 5 a minute, 15 an hour, per account', function () {
    $user = User::factory()->withTwoFactor()->create();
    $other = User::factory()->withTwoFactor()->create();
    $this->actingAs($user);

    for ($i = 0; $i < 5; $i++) {
        $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => wrongTotp()])->assertUnprocessable();
    }
    // the sixth try in a minute is refused before anything is checked, even with the right proof
    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => totp()])->assertTooManyRequests();

    // two more minutes of five guesses each use up the hour
    foreach ([1, 2] as $minute) {
        $this->travel(61)->seconds();
        for ($i = 0; $i < 5; $i++) {
            $this->deleteJson(DISABLE, ['password' => 'not the password', 'code' => wrongTotp()])->assertUnprocessable();
        }
    }
    $this->travel(61)->seconds();
    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => totp()])->assertTooManyRequests();
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();

    // another account's limit is its own
    freshGuards();
    $this->actingAs($other)->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => totp()])->assertNoContent();
});

it('does not take the code that just signed in a second time', function () {
    $user = User::factory()->withTwoFactor()->create();
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    $code = totp();
    challenge($code)->assertNoContent();

    // the same code again, inside its time window: used
    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => $code])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});

it('reads a code typed with a space, as authenticator apps show it', function () {
    $user = User::factory()->withTwoFactor()->create();
    $code = totp();

    $this->actingAs($user)->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => substr($code, 0, 3).' '.substr($code, 3)])
        ->assertNoContent();
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeFalse();
});

it('goes by the code when a code and a recovery code are both sent', function () {
    $user = User::factory()->withTwoFactor([A_RECOVERY_CODE])->create();

    $this->actingAs($user)->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => wrongTotp(), 'recovery_code' => A_RECOVERY_CODE])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});

it('clears a setup that was started and never confirmed with the password alone', function () {
    $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);
    $this->actingAs($user);

    $this->deleteJson(DISABLE, [])->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD])->assertNoContent();
    expect($user->refresh()->two_factor_secret)->toBeNull();
});

it('needs a signed-in user, and with a temporary password the password comes first', function () {
    $this->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => '123456'])->assertUnauthorized();

    $user = User::factory()->withTwoFactor()->create(['temporary_password_expires_at' => now()->addHour()]);
    $this->actingAs($user)->deleteJson(DISABLE, ['password' => UserFactory::PASSWORD, 'code' => totp()])
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    // nor does a temporary password reach the setup of an account without two-factor
    $this->withSession(['auth.password_confirmed_at' => time()])->postJson('/api/v1/user/two-factor-authentication')
        ->assertForbidden()->assertJsonPath('code', 'password_change_required');
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});
