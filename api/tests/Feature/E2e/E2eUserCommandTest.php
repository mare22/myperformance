<?php

use App\Models\User;
use App\Support\UserFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
| mp:e2e-user: throwaway accounts for the browser checks. Made ready to sign in (./mp shots:
| two-factor confirmed, a permanent password) or as before a first sign-in (./mp e2e, --setup: a
| temporary password, no two-factor), secrets only in 600 files, and only addresses shaped like a
| throwaway are ever made or deleted - never user 1, never a real account.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/mp-e2e-user-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function e2eCreate(string $email, array $extra = []): int
{
    return Artisan::call('mp:e2e-user', [
        'action' => 'create',
        'email' => $email,
        '--password-file' => test()->dir.'/password.txt',
        '--totp-file' => test()->dir.'/totp.txt',
    ] + $extra);
}

it('makes a throwaway that signs in with its password and a TOTP, secrets only in 600 files', function () {
    expect(e2eCreate('e2e-shots-a-1@example.com'))->toBe(0);
    $output = Artisan::output();

    $user = User::query()->where('email', 'e2e-shots-a-1@example.com')->firstOrFail();
    $password = trim((string) file_get_contents($this->dir.'/password.txt'));
    $secret = trim((string) file_get_contents($this->dir.'/totp.txt'));
    expect(fileperms($this->dir.'/password.txt') & 0777)->toBe(0600)
        ->and(fileperms($this->dir.'/totp.txt') & 0777)->toBe(0600)
        ->and($output)->not->toContain($password)
        ->and($output)->not->toContain($secret)
        ->and($user->hasConfirmedTwoFactor())->toBeTrue()
        ->and($user->hasTemporaryPassword())->toBeFalse();

    login($user, $password)->assertOk()->assertJson(['two_factor' => true]);
    challenge(totp($secret))->assertNoContent();
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.email', 'e2e-shots-a-1@example.com');
});

it('makes a throwaway as before its first sign-in with --setup: a temporary password, no two-factor', function () {
    $create = fn (array $extra = []) => Artisan::call('mp:e2e-user', [
        'action' => 'create', 'email' => 'e2e-1-1@example.com', '--setup' => true,
    ] + $extra);

    // the password file is required, and there is no TOTP secret to write
    expect($create())->toBe(1)
        ->and($create(['--password-file' => $this->dir.'/password.txt', '--totp-file' => $this->dir.'/totp.txt']))->toBe(1)
        ->and(User::query()->count())->toBe(0);

    expect($create(['--password-file' => $this->dir.'/password.txt']))->toBe(0);
    $output = Artisan::output();

    $user = User::query()->where('email', 'e2e-1-1@example.com')->firstOrFail();
    $password = trim((string) file_get_contents($this->dir.'/password.txt'));
    expect(fileperms($this->dir.'/password.txt') & 0777)->toBe(0600)
        ->and(file_exists($this->dir.'/totp.txt'))->toBeFalse()
        ->and($output)->not->toContain($password)
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->hasConfirmedTwoFactor())->toBeFalse()
        ->and($user->hasTemporaryPassword())->toBeTrue()
        ->and($user->temporaryPasswordExpired())->toBeFalse();

    login($user, $password)->assertOk()->assertJson(['two_factor' => false]);
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.password_change_required', true);
});

it('makes a throwaway that has been through the first-run setup, unless asked for one that has not', function () {
    expect(e2eCreate('e2e-shots-c-1@example.com'))->toBe(0);
    $ready = User::query()->where('email', 'e2e-shots-c-1@example.com')->firstOrFail();

    expect(Artisan::call('mp:e2e-user', [
        'action' => 'create', 'email' => 'e2e-2-1@example.com', '--setup' => true, '--password-file' => $this->dir.'/setup.txt',
    ]))->toBe(0);
    $setup = User::query()->where('email', 'e2e-2-1@example.com')->firstOrFail();

    expect(Artisan::call('mp:e2e-user', [
        'action' => 'create', 'email' => 'e2e-3-1@example.com', '--setup' => true, '--first-run' => true,
        '--password-file' => $this->dir.'/first-run.txt',
    ]))->toBe(0);
    $firstRun = User::query()->where('email', 'e2e-3-1@example.com')->firstOrFail();

    expect($ready->isOnboarded())->toBeTrue()
        ->and($setup->isOnboarded())->toBeTrue()
        ->and($firstRun->isOnboarded())->toBeFalse()
        ->and($firstRun->hasTemporaryPassword())->toBeTrue();
});

it('refuses an address that is not a throwaway, and missing or existing secret files', function () {
    foreach (['someone@example.com', 'e2e-x@example.org', 'e2e-@example.com', 'x-e2e-a@example.com'] as $email) {
        expect(e2eCreate($email))->toBe(1);
    }
    expect(Artisan::call('mp:e2e-user', ['action' => 'create', 'email' => 'e2e-a@example.com']))->toBe(1);

    file_put_contents($this->dir.'/password.txt', 'keep');
    expect(e2eCreate('e2e-a@example.com'))->toBe(1)
        ->and(file_get_contents($this->dir.'/password.txt'))->toBe('keep')
        ->and(User::query()->count())->toBe(0);
});

it('deletes a throwaway with its files, and never anyone else', function () {
    e2eCreate('e2e-shots-b-1@example.com');
    $throwaway = User::query()->where('email', 'e2e-shots-b-1@example.com')->firstOrFail();
    $raw = rtrim((string) config('import.raw_root'), '/').'/'.$throwaway->id;
    File::ensureDirectoryExists($raw.'/activities');
    file_put_contents($raw.'/activities/1.json', '{}');
    $real = User::factory()->create(['email' => 'someone@example.com']);

    expect(Artisan::call('mp:e2e-user', ['action' => 'delete', 'email' => 'someone@example.com']))->toBe(1)
        ->and(Artisan::call('mp:e2e-user', ['action' => 'delete', 'email' => 'e2e-shots-b-1@example.com']))->toBe(0)
        ->and(User::query()->whereKey($throwaway->id)->exists())->toBeFalse()
        ->and(User::query()->whereKey($real->id)->exists())->toBeTrue();
    // the files go after the commit (User "deleted"); RefreshDatabase holds the transaction open
    UserFiles::delete($throwaway->id);
    expect(is_dir($raw))->toBeFalse();

    // gone already: nothing to do, not an error
    expect(Artisan::call('mp:e2e-user', ['action' => 'delete', 'email' => 'e2e-shots-b-1@example.com']))->toBe(0);
});

it('never deletes user 1, whatever its address', function () {
    User::factory()->create(['id' => 1, 'email' => 'e2e-owner-1@example.com']);

    User::query()->whereKey(1)->update(['created_at' => now()->subDay()]);

    expect(Artisan::call('mp:e2e-user', ['action' => 'delete', 'email' => 'e2e-owner-1@example.com']))->toBe(1)
        ->and(Artisan::call('mp:e2e-user', ['action' => 'prune', '--older-than' => 60]))->toBe(0)
        ->and(User::query()->whereKey(1)->exists())->toBeTrue();
});

it('prunes throwaways left by a killed run, and only those', function () {
    e2eCreate('e2e-shots-old-1@example.com');
    User::query()->where('email', 'e2e-shots-old-1@example.com')->update(['created_at' => now()->subHours(3)]);
    File::delete([$this->dir.'/password.txt', $this->dir.'/totp.txt']);
    e2eCreate('e2e-shots-young-1@example.com');
    $real = User::factory()->create(['email' => 'old@example.com', 'created_at' => now()->subYear()]);

    expect(Artisan::call('mp:e2e-user', ['action' => 'prune', '--older-than' => 120]))->toBe(0)
        ->and(User::query()->where('email', 'e2e-shots-old-1@example.com')->exists())->toBeFalse()
        ->and(User::query()->where('email', 'e2e-shots-young-1@example.com')->exists())->toBeTrue()
        ->and(User::query()->whereKey($real->id)->exists())->toBeTrue();

    expect(Artisan::call('mp:e2e-user', ['action' => 'prune', '--older-than' => 5]))->toBe(1);
});
