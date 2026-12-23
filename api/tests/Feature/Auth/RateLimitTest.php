<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('allows five login attempts a minute per email and IP, then answers 429', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $_) {
        login($user, 'wrong password')->assertUnprocessable();
    }

    // Even the right password is refused now.
    login($user)->assertTooManyRequests()->assertHeader('Retry-After');
    $this->assertGuest();
});

it('counts each email and each IP separately', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 5) as $_) {
        login($user, 'wrong password')->assertUnprocessable();
    }

    login($other, 'wrong password')->assertUnprocessable();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    login($user)->assertOk();
});

it('limits two-factor challenge attempts too', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user)->assertOk()->assertJson(['two_factor' => true]);

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/two-factor-challenge', ['code' => '000000'])->assertUnprocessable();
    }

    $this->postJson('/api/v1/two-factor-challenge', ['code' => totp()])->assertTooManyRequests();
    $this->assertGuest();
});
