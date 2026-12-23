<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('completes the login with a TOTP code', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user)->assertJson(['two_factor' => true]);
    $this->assertGuest();

    $this->postJson('/api/v1/two-factor-challenge', ['code' => totp()])->assertNoContent();

    $this->assertAuthenticatedAs($user);
    $this->getJson('/api/v1/user')->assertOk()
        ->assertJsonPath('data.email', $user->email)
        ->assertJsonPath('data.two_factor_enabled', true);
});

it('refuses a wrong code and stays signed out', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user);

    $this->postJson('/api/v1/two-factor-challenge', ['code' => '123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->assertGuest();
});

it('completes the login with a recovery code, which then stops working', function () {
    $codes = ['aaaaaaaaaa-bbbbbbbbbb', 'cccccccccc-dddddddddd'];
    $user = User::factory()->withTwoFactor($codes)->create();

    login($user);
    $this->postJson('/api/v1/two-factor-challenge', ['recovery_code' => $codes[0]])->assertNoContent();
    $this->assertAuthenticatedAs($user);

    $remaining = $user->refresh()->recoveryCodes();
    expect($remaining)->not->toContain($codes[0])->toContain($codes[1])->toHaveCount(2);

    $this->postJson('/api/v1/logout')->assertNoContent();

    login($user);
    $this->postJson('/api/v1/two-factor-challenge', ['recovery_code' => $codes[0]])
        ->assertUnprocessable()->assertJsonValidationErrors('recovery_code');
    $this->assertGuest();
});

it('refuses a challenge without a pending login', function () {
    $this->postJson('/api/v1/two-factor-challenge', ['code' => totp()])->assertUnprocessable();
    $this->assertGuest();
});

it('does not accept the same TOTP code twice', function () {
    $user = User::factory()->withTwoFactor()->create();
    $code = totp();

    login($user);
    $this->postJson('/api/v1/two-factor-challenge', ['code' => $code])->assertNoContent();
    $this->postJson('/api/v1/logout')->assertNoContent();

    login($user);
    $this->postJson('/api/v1/two-factor-challenge', ['code' => $code])->assertUnprocessable();
    $this->assertGuest();
});
