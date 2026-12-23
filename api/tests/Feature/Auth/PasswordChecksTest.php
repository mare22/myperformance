<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function changePassword(string $current, string $new = 'a brand new password'): TestResponse
{
    return test()->putJson('/api/v1/user/password', [
        'current_password' => $current,
        'password' => $new,
        'password_confirmation' => $new,
    ]);
}

it('allows five password-change attempts a minute per user, then answers 429', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user);

    foreach (range(1, 5) as $_) {
        changePassword('wrong')->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }

    // Even the right password is refused now, from any address.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    changePassword(UserFactory::PASSWORD)->assertTooManyRequests();
    expect(Hash::check(UserFactory::PASSWORD, $user->refresh()->password))->toBeTrue();

    $this->travel(61)->seconds();
    changePassword(UserFactory::PASSWORD)->assertOk();
});

it('allows five password confirmations a minute per user, then answers 429', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->actingAs($user);

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/user/confirm-password', ['password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertTooManyRequests();

    $this->travel(61)->seconds();
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
});

it('keeps one user\'s password limit away from another', function () {
    $first = User::factory()->withTwoFactor()->create();
    $second = User::factory()->withTwoFactor()->create();

    $this->actingAs($first);
    foreach (range(1, 5) as $_) {
        changePassword('wrong')->assertUnprocessable();
    }

    freshGuards();
    $this->actingAs($second);
    changePassword(UserFactory::PASSWORD)->assertOk();
});

it('refuses a new password that is the current one', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user);
    changePassword(UserFactory::PASSWORD, UserFactory::PASSWORD)
        ->assertUnprocessable()->assertJsonValidationErrors('password');
});

it('sends credentials with Cache-Control: no-store', function () {
    $user = User::factory()->create();
    login($user)->assertOk();
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();

    $this->postJson('/api/v1/user/two-factor-authentication')->assertOk();

    foreach (['/api/v1/user/two-factor-secret-key', '/api/v1/user/two-factor-qr-code', '/api/v1/user'] as $uri) {
        expect($this->getJson($uri)->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private');
    }

    $secret = $this->getJson('/api/v1/user/two-factor-secret-key')->json('secretKey');
    $this->postJson('/api/v1/user/confirmed-two-factor-authentication', ['code' => totp($secret)])->assertOk();

    expect($this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk()->headers->get('Cache-Control'))
        ->toBe('no-store, private');
});

it('signs a session from before a password change out of Fortify\'s routes too', function () {
    $user = User::factory()->withTwoFactor()->create();
    $oldHash = auth()->guard('web')->hashPasswordForCookie($user->password);

    $user->forceFill(['password' => 'a brand new password'])->save();

    // A device signed in before the change, with a fresh password confirmation from back then.
    $this->actingAs($user)->withSession([
        'password_hash_web' => $oldHash,
        'auth.password_confirmed_at' => time(),
    ]);

    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertUnauthorized();
    freshGuards();
    $this->getJson('/api/v1/user/two-factor-secret-key')->assertUnauthorized();
    freshGuards();
    $this->deleteJson('/api/v1/user/two-factor-authentication')->assertUnauthorized();

    expect($user->refresh()->hasConfirmedTwoFactor())->toBeTrue();
});
