<?php

use App\Auth\PendingTwoFactorLogin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

it('expires a pending login ten minutes after the password', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user)->assertJson(['two_factor' => true]);
    expect(session(PendingTwoFactorLogin::STARTED_AT))->toBeInt();

    $this->travel(11)->minutes();
    challenge(totp())->assertUnprocessable();
    $this->assertGuest();
    expect(session('login.id'))->toBeNull();

    // The password again, then the code: in.
    login($user)->assertJson(['two_factor' => true]);
    challenge(totp())->assertNoContent();
    $this->assertAuthenticatedAs($user);
});

it('keeps a pending login that is younger than ten minutes', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user);
    $this->travel(9)->minutes();
    challenge(totp())->assertNoContent();
    $this->assertAuthenticatedAs($user);
});

it('treats a pending login without a start time as expired', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->withSession(['login.id' => $user->id, 'login.remember' => false]);
    challenge(totp())->assertUnprocessable();
    $this->assertGuest();
});

it('ends the pending login after ten wrong codes in a row, and says so in the log', function () {
    Log::spy();
    $user = User::factory()->withTwoFactor()->create();
    login($user);

    foreach (range(1, 10) as $i) {
        challenge(wrongTotp())->assertUnprocessable();
        // stay under the per-minute limit (5 per account)
        if ($i % 5 === 0) {
            $this->travel(61)->seconds();
        }
    }

    expect(session('login.id'))->toBeNull()
        ->and(PendingTwoFactorLogin::consecutiveFailures($user))->toBe(10);
    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => str_contains($message, 'wrong codes')
            && $context['user_id'] === $user->id && $context['consecutive_failures'] === 10);

    // Even the right code is useless now: the password has to be typed again.
    challenge(totp())->assertUnprocessable();
    $this->assertGuest();

    // Past the limit, every wrong code costs a fresh password.
    login($user);
    challenge(wrongTotp())->assertUnprocessable();
    expect(session('login.id'))->toBeNull();

    // The right code after a fresh password signs in and ends the run.
    login($user);
    challenge(totp())->assertNoContent();
    $this->assertAuthenticatedAs($user);
    expect(PendingTwoFactorLogin::consecutiveFailures($user))->toBe(0);
});

it('counts wrong recovery codes as wrong codes', function () {
    $user = User::factory()->withTwoFactor()->create();
    login($user);

    $this->postJson('/api/v1/two-factor-challenge', ['recovery_code' => 'nope-nope'])->assertUnprocessable();

    expect(PendingTwoFactorLogin::consecutiveFailures($user))->toBe(1);
});

it('caps two-factor codes at 15 an hour per account', function () {
    $user = User::factory()->withTwoFactor()->create();

    foreach (range(1, 15) as $_) {
        $this->travel(61)->seconds();
        login($user);
        challenge(wrongTotp())->assertUnprocessable();
    }

    $this->travel(61)->seconds();
    login($user);
    challenge(totp())->assertTooManyRequests();
    $this->assertGuest();
});

it('caps two-factor codes at 30 a day per account, from any address', function () {
    $user = User::factory()->withTwoFactor()->create();

    foreach (range(1, 30) as $i) {
        // 12 an hour: under the hourly cap, over a day's worth of the daily one
        $this->travel(5)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"]);
        login($user);
        challenge(wrongTotp())->assertUnprocessable();
    }

    $this->travel(5)->minutes();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp())->assertTooManyRequests();
    $this->assertGuest();

    // A day later the account can sign in again.
    $this->travel(1)->days();
    login($user);
    challenge(totp())->assertNoContent();
    $this->assertAuthenticatedAs($user);
});
