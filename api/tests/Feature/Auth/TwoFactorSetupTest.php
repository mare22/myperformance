<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('enables 2FA, confirms it with a code and hands out recovery codes', function () {
    $user = User::factory()->create();

    login($user)->assertOk()->assertJson(['two_factor' => false]);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.two_factor_enabled', false);

    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();

    $qr = $this->getJson('/api/v1/user/two-factor-qr-code')->assertOk();
    expect($qr->json('svg'))->toStartWith('<svg')
        ->and($qr->json('url'))->toStartWith('otpauth://totp/');

    $secret = $this->getJson('/api/v1/user/two-factor-secret-key')->assertOk()->json('secretKey');
    expect($secret)->toHaveLength(32);

    // Not confirmed yet: two-factor does not count.
    expect($user->refresh()->hasConfirmedTwoFactor())->toBeFalse();
    $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', false);

    $this->postJson('/api/v1/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');

    $this->postJson('/api/v1/user/confirmed-two-factor-authentication', ['code' => totp($secret)])->assertOk();

    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
    $this->getJson('/api/v1/user')->assertJsonPath('data.two_factor_enabled', true);

    $codes = $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk()->json();
    expect($codes)->toHaveCount(8)->each->toBeString();

    $this->patchJson('/api/v1/user', ['locale' => 'en'])->assertOk();
});

it('asks to confirm the password before the setup starts', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/api/v1/user/two-factor-authentication')->assertStatus(423);

    $this->postJson('/api/v1/user/confirm-password', ['password' => 'wrong'])->assertUnprocessable();
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])
        ->assertCreated();

    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
    expect($user->refresh()->two_factor_secret)->not->toBeNull();
});

it('keeps the same secret when the setup is opened again, and makes a new one on request', function () {
    $user = User::factory()->create();
    login($user);
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();

    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
    $first = $this->getJson('/api/v1/user/two-factor-secret-key')->json('secretKey');

    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();
    expect($this->getJson('/api/v1/user/two-factor-secret-key')->json('secretKey'))->toBe($first);

    $this->postJson('/api/v1/user/two-factor-authentication', ['force' => true])->assertOk();
    expect($this->getJson('/api/v1/user/two-factor-secret-key')->json('secretKey'))->not->toBe($first);
});

it('never swaps the secret of a confirmed account', function () {
    $user = User::factory()->withTwoFactor()->create();
    $secret = $user->two_factor_secret;
    $codes = $user->two_factor_recovery_codes;

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/api/v1/user/two-factor-authentication', ['force' => true])->assertOk();

    expect($user->refresh())
        ->two_factor_secret->toBe($secret)
        ->two_factor_recovery_codes->toBe($codes);
    expect($user->hasConfirmedTwoFactor())->toBeTrue();
});
