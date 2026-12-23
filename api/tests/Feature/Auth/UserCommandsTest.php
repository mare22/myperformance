<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/mp-user-commands-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    $this->file = $this->dir.'/password.txt';
});

afterEach(function () {
    @unlink($this->file);
    @rmdir($this->dir);
});

it('resets a password into a 600 file, never into the output', function () {
    $user = User::factory()->withTwoFactor()->create();
    $user->createToken('synthetic');
    $before = $user->only(['password', 'remember_token', 'session_epoch', 'two_factor_secret']);

    $this->artisan('mp:user-reset-password', ['email' => strtoupper($user->email), '--password-file' => $this->file])
        ->assertSuccessful()
        ->expectsOutputToContain($this->file);

    $password = trim(file_get_contents($this->file));
    expect($password)->toHaveLength(24)
        ->and($user->refresh()->password)->not->toBe($before['password'])
        ->and($user->temporary_password_expires_at?->isFuture())->toBeTrue()
        // every way in from before the reset is cut: remember-me cookies, open sessions, tokens
        ->and($user->remember_token)->not->toBe($before['remember_token'])
        ->and($user->session_epoch)->toBe($before['session_epoch'] + 1)
        ->and($user->tokens()->count())->toBe(0)
        // two-factor is not what was reset
        ->and($user->two_factor_secret)->toBe($before['two_factor_secret'])
        ->and($user->hasConfirmedTwoFactor())->toBeTrue();
});

it('changes nothing when the password file cannot be written', function () {
    $user = User::factory()->create();
    $before = $user->password;
    file_put_contents($this->file, 'keep me');

    $this->artisan('mp:user-reset-password', ['email' => $user->email, '--password-file' => $this->file])->assertFailed();
    $this->artisan('mp:user-reset-password', ['email' => 'nobody@example.test', '--password-file' => $this->dir.'/x'])->assertFailed();

    expect($user->refresh()->password)->toBe($before)
        ->and(file_get_contents($this->file))->toBe('keep me')
        ->and(file_exists($this->dir.'/x'))->toBeFalse();
});

it('deletes a deleted user\'s raw store and photos, and nobody else\'s', function () {
    $root = sys_get_temp_dir().'/mp-user-files-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => "{$root}/raw", 'import.uploads_root' => "{$root}/uploads"]);
    $gone = User::factory()->create();
    $kept = User::factory()->create();
    foreach ([$gone, $kept] as $user) {
        foreach (["raw/{$user->id}/activities", "raw/{$user->id}/streams", "uploads/{$user->id}/food"] as $dir) {
            mkdir("{$root}/{$dir}", 0o750, true);
            file_put_contents("{$root}/{$dir}/synthetic.json", '{}');
        }
    }

    $gone->delete();

    expect(is_dir("{$root}/raw/{$gone->id}"))->toBeFalse()
        ->and(is_dir("{$root}/uploads/{$gone->id}"))->toBeFalse()
        ->and(is_file("{$root}/raw/{$kept->id}/activities/synthetic.json"))->toBeTrue()
        ->and(is_file("{$root}/uploads/{$kept->id}/food/synthetic.json"))->toBeTrue()
        ->and(is_dir("{$root}/raw"))->toBeTrue();

    $kept->delete();
    expect(is_dir("{$root}/raw/{$kept->id}"))->toBeFalse()
        ->and(is_dir("{$root}/uploads/{$kept->id}"))->toBeFalse();

    File::deleteDirectory($root);
});

it('keeps the files when the deletion is rolled back', function () {
    $root = sys_get_temp_dir().'/mp-user-files-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => "{$root}/raw", 'import.uploads_root' => "{$root}/uploads"]);
    $user = User::factory()->create();
    mkdir("{$root}/raw/{$user->id}", 0o750, true);

    try {
        DB::transaction(function () use ($user): void {
            $user->delete();
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(User::query()->find($user->id))->not->toBeNull()
        ->and(is_dir("{$root}/raw/{$user->id}"))->toBeTrue();
    File::deleteDirectory($root);
});
