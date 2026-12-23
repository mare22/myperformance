<?php

use App\Actions\Fortify\AuthenticateUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;

uses(RefreshDatabase::class);

/** Counts hash checks, and otherwise hashes for real. */
function countingHasher(): HashManager
{
    $hasher = new class(app()) extends HashManager
    {
        public int $checks = 0;

        /** @var list<string> the hashes each check compared against */
        public array $checked = [];

        public function check($value, $hashedValue, array $options = []): bool
        {
            $this->checks++;
            $this->checked[] = (string) $hashedValue;

            return parent::check($value, $hashedValue, $options);
        }
    };
    Hash::swap($hasher);

    return $hasher;
}

/** Records how long each Timebox was asked to last, and never sleeps. */
function recordingTimebox(): object
{
    $timebox = new class extends Timebox
    {
        /** @var list<int> */
        public array $durations = [];

        public function call(callable $callback, int $microseconds)
        {
            $this->durations[] = $microseconds;

            return $callback($this);
        }
    };
    app()->instance(Timebox::class, $timebox);

    return $timebox;
}

it('answers 422, not 500, when the email is not a string', function (mixed $email) {
    $this->postJson('/api/v1/login', ['email' => $email, 'password' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->assertGuest();
})->with([
    'array' => [['a@b.c']],
    'nested array' => [[['a@b.c']]],
    'number' => [12345],
]);

it('counts array emails against the limiter like any other attempt', function () {
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/login', ['email' => ['a@b.c'], 'password' => 'x'])->assertUnprocessable();
    }

    $this->postJson('/api/v1/login', ['email' => ['a@b.c'], 'password' => 'x'])->assertTooManyRequests();
});

it('limits one account to 30 sign-in attempts an hour, whatever the address', function () {
    $user = User::factory()->create();

    foreach (range(1, 30) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"]);
        login($user, 'wrong password')->assertUnprocessable();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    login($user)->assertTooManyRequests();
    $this->assertGuest();

    // Another account from the same address is not affected.
    login(User::factory()->create())->assertOk();

    $this->postJson('/api/v1/logout');
    freshGuards();
    $this->travel(61)->minutes();
    login($user)->assertOk();
});

it('does exactly one password hash check whether or not the account exists', function () {
    $user = User::factory()->create();
    $hasher = countingHasher();

    login('nobody@example.test', 'some password')->assertUnprocessable();
    expect($hasher->checks)->toBe(1);

    login($user, 'wrong password')->assertUnprocessable();
    expect($hasher->checks)->toBe(2);

    login($user)->assertOk();
    expect($hasher->checks)->toBe(3);
});

it('pads every credential check to at least half a second', function () {
    $user = User::factory()->create();
    $timebox = recordingTimebox();

    login('nobody@example.test', 'some password')->assertUnprocessable();
    login($user, 'wrong password')->assertUnprocessable();

    expect($timebox->durations)->toBe([AuthenticateUser::MIN_MICROSECONDS, AuthenticateUser::MIN_MICROSECONDS])
        ->and(AuthenticateUser::MIN_MICROSECONDS)->toBeGreaterThanOrEqual(500_000);
});

it('checks the dummy hash at the configured cost', function () {
    $hasher = countingHasher();

    login('nobody@example.test', 'some password')->assertUnprocessable();

    expect($hasher->checked)->toHaveCount(1)
        ->and(password_get_info($hasher->checked[0])['options']['cost'] ?? null)->toBe((int) config('hashing.bcrypt.rounds'));
});
