<?php

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/*
| Feature tests boot Laravel (Tests\TestCase, which refuses any database but pgsql/mp_test).
| Unit tests are plain PHPUnit cases: pure code, no framework, no database.
| A test that touches the schema adds `uses(RefreshDatabase::class)` in its own file.
*/

pest()->extend(TestCase::class)
    // The login pads its answer to half a second (AuthenticateUser's Timebox); tests do not wait.
    ->beforeEach(fn () => Sleep::fake())
    ->in('Feature');

/*
| Auth helpers (tests/Feature/Auth). Synthetic users only: Database\Factories\UserFactory.
*/

/** The current TOTP code for a base32 secret (UserFactory::TOTP_SECRET by default). */
function totp(string $secret = UserFactory::TOTP_SECRET): string
{
    return (new Google2FA)->getCurrentOtp($secret);
}

/** POST /api/v1/login as the SPA does (JSON), with the factory password unless given. */
function login(User|string $user, ?string $password = null, bool $remember = false): TestResponse
{
    return test()->postJson('/api/v1/login', [
        'email' => $user instanceof User ? $user->email : $user,
        'password' => $password ?? UserFactory::PASSWORD,
        'remember' => $remember,
    ]);
}

/**
 * Forget the resolved auth guards, as a new PHP-FPM request would. Within one test the app (and
 * Sanctum's request guard, which caches its user) lives across requests; call this when the
 * test switches who is calling.
 */
function freshGuards(): void
{
    app('auth')->forgetGuards();
}

/** POST the two-factor code (or a recovery code) for the pending login. */
function challenge(string $code): TestResponse
{
    return test()->postJson('/api/v1/two-factor-challenge', ['code' => $code]);
}

/** A six-digit code that is not the current one for the secret. */
function wrongTotp(string $secret = UserFactory::TOTP_SECRET): string
{
    return totp($secret) === '000000' ? '000001' : '000000';
}
