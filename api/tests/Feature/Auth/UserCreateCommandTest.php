<?php

use App\Console\Commands\CreateUserCommand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

/*
| mp:user-create: the instance's one account, with a password its owner chooses. The password
| comes from standard input or a hidden prompt, never from an argument, and is never printed; a
| second real account is refused, and so is an address shaped like a browser check's throwaway.
*/

uses(RefreshDatabase::class);

const CHOSEN_PASSWORD = 'a synthetic chosen password';

/** What --password-stdin will read. */
function stdin(string $text): void
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $text);
    rewind($stream);
    CreateUserCommand::$stdin = $stream;
}

afterEach(function () {
    CreateUserCommand::$stdin = null;
});

it('creates the account with the password from standard input, and never prints it', function () {
    stdin(CHOSEN_PASSWORD."\nanything after the first line is ignored\n");

    $exit = Artisan::call('mp:user-create', ['email' => 'Owner@Example.TEST', '--name' => 'Owner', '--password-stdin' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0);

    $user = User::query()->where('email', 'owner@example.test')->sole();
    expect($user)
        ->name->toBe('Owner')
        ->locale->value->toBe('sr')
        ->timezone->toBe('UTC')
        ->week_start->value->toBe('monday')
        ->two_factor_secret->toBeNull()
        ->and(Hash::check(CHOSEN_PASSWORD, $user->password))->toBeTrue()
        ->and($user->hasTemporaryPassword())->toBeFalse()
        ->and($output)->not->toContain(CHOSEN_PASSWORD)
        ->and($output)->toContain('owner@example.test');

    // a normal account: it signs in with that password and nothing asks for a new one
    login($user, CHOSEN_PASSWORD)->assertOk()->assertJson(['two_factor' => false]);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.password_change_required', false);
});

it('asks for the password twice in a terminal, hidden, and names the account after the address', function () {
    $this->artisan('mp:user-create', ['email' => 'owner@example.test'])
        ->expectsQuestion('Password (not shown)', CHOSEN_PASSWORD)
        ->expectsQuestion('The same password again', CHOSEN_PASSWORD)
        ->doesntExpectOutputToContain(CHOSEN_PASSWORD)
        ->assertSuccessful();

    $user = User::query()->sole();
    expect($user->name)->toBe('owner')
        ->and(Hash::check(CHOSEN_PASSWORD, $user->password))->toBeTrue();
});

it('creates nothing when the two typed passwords differ, or when there is nobody to ask', function () {
    $this->artisan('mp:user-create', ['email' => 'owner@example.test'])
        ->expectsQuestion('Password (not shown)', CHOSEN_PASSWORD)
        ->expectsQuestion('The same password again', CHOSEN_PASSWORD.'x')
        ->assertFailed();

    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--no-interaction' => true])
        ->expectsOutputToContain('--password-stdin')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('holds the chosen password to the rules of a password change, and refuses an empty input', function () {
    stdin("short\n");
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true])->assertFailed();

    stdin('');
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true])->assertFailed();

    stdin("\n");
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true])->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('starts the account in the language and the time zone it is given', function () {
    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true, '--locale' => 'en', '--timezone' => 'America/New_York'])
        ->expectsOutputToContain('language en, time zone America/New_York')
        ->assertSuccessful();

    expect(User::query()->sole())->locale->value->toBe('en')->timezone->toBe('America/New_York');
});

it('takes a time zone by an older name too, as a machine may give it', function (string $zone) {
    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true, '--timezone' => $zone])->assertSuccessful();

    expect(User::query()->sole()->timezone)->toBe($zone);
})->with(['Etc/UTC', 'Asia/Calcutta', 'US/Pacific']);

it('refuses a language or a time zone it does not know, before it asks for the password', function (array $options, string $says) {
    // no password is offered: asking for one would fail the test
    $this->artisan('mp:user-create', ['email' => 'owner@example.test'] + $options)
        ->expectsOutputToContain($says)
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
})->with([
    'language' => [['--locale' => 'de'], '--locale is sr or en'],
    'time zone' => [['--timezone' => 'Mars/Olympus'], '--timezone is a time zone by its name'],
    'an offset is not a name' => [['--timezone' => '+01:00'], '--timezone is a time zone by its name'],
    'a language left empty' => [['--locale' => ''], '--locale is sr or en'],
    'a time zone left empty' => [['--timezone' => ''], '--timezone is a time zone by its name'],
]);

it('refuses an invalid email', function () {
    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'not-an-email', '--password-stdin' => true])->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('refuses a second real account, and says how to get back into the first', function () {
    User::factory()->create(['email' => 'owner@example.test']);

    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'second@example.test', '--password-stdin' => true])
        ->expectsOutputToContain('mp:user-reset-password')
        ->assertFailed();
    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'OWNER@example.test', '--password-stdin' => true])->assertFailed();

    expect(User::query()->count())->toBe(1);
});

it('does not count a browser check\'s throwaway as the account, and never makes one itself', function () {
    User::factory()->create(['email' => 'e2e-shots-x-1@example.com']);

    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'e2e-mine@example.com', '--password-stdin' => true])
        ->expectsOutputToContain('mp:e2e-user')
        ->assertFailed();
    expect(User::query()->count())->toBe(1);

    stdin(CHOSEN_PASSWORD."\n");
    $this->artisan('mp:user-create', ['email' => 'owner@example.test', '--password-stdin' => true])->assertSuccessful();
    expect(User::query()->where('email', 'owner@example.test')->exists())->toBeTrue();
});
