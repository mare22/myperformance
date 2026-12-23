<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('signs in with the right password and says no challenge is needed', function () {
    $user = User::factory()->create();

    login($user)->assertOk()->assertExactJson(['two_factor' => false]);

    $this->assertAuthenticatedAs($user);
});

it('treats the email case-insensitively', function () {
    $user = User::factory()->create(['email' => 'runner@example.test']);

    login('Runner@Example.TEST')->assertOk();

    $this->assertAuthenticatedAs($user);
});

it('refuses a wrong password without saying whether the account exists', function () {
    $user = User::factory()->create();

    $wrong = login($user, 'not the password')->assertUnprocessable()->assertJsonValidationErrors('email');
    $unknown = login('nobody@example.test')->assertUnprocessable()->assertJsonValidationErrors('email');

    expect($wrong->json('errors.email'))->toBe($unknown->json('errors.email'));
    $this->assertGuest();
});

it('asks for the second factor when 2FA is on, without signing in yet', function () {
    $user = User::factory()->withTwoFactor()->create();

    login($user)->assertOk()->assertExactJson(['two_factor' => true]);

    $this->assertGuest();
    expect(session('login.id'))->toBe($user->id);
});

it('regenerates the session on login', function () {
    $user = User::factory()->create();
    $this->startSession();
    $before = session()->getId();

    login($user)->assertOk();

    expect(session()->getId())->not->toBe($before);
});

it('signs out', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)->postJson('/api/v1/logout')->assertNoContent();

    $this->assertGuest('web');
});

it('answers 401 to an anonymous profile request', function () {
    $this->getJson('/api/v1/user')->assertUnauthorized();
});

it('has no registration and no password reset by email', function () {
    $this->postJson('/api/v1/register', [
        'name' => 'X', 'email' => 'x@example.test', 'password' => 'secret-secret', 'password_confirmation' => 'secret-secret',
    ])->assertNotFound();
    $this->postJson('/api/v1/forgot-password', ['email' => 'x@example.test'])->assertNotFound();
    $this->postJson('/api/v1/reset-password', [])->assertNotFound();

    expect(User::query()->count())->toBe(0);
});

it('answers 409 when a signed-in user posts the login form again', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user);
    login($user)->assertStatus(409)->assertJsonPath('code', 'already_authenticated');
});
