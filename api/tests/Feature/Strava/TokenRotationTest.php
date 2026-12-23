<?php

use App\Domain\Strava\Budget;
use App\Domain\Strava\StravaError;
use App\Domain\Strava\TokenManager;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\MockStrava;

/*
| A refresh token is used once: Strava rotates it on every exchange. These tests prove the app
| never spends one twice - in sequence (a stale copy of the row) and under real concurrency (four
| forked workers refreshing the same expired token at the same moment, against one shared mock
| Strava that refuses a reused refresh token). The rows are committed (DatabaseTruncation), so the
| forked processes, each with its own database connection, see them.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Cache::forget(Budget::KEY);
    $this->user = User::factory()->withTwoFactor()->create();
});

function tokenAccount(User $user, string $access, string $refresh, int $expiresIn): SourceConnection
{
    return SourceConnection::factory()->for($user)->create([
        'external_account_id' => '7001', 'access_token' => $access, 'credential' => $refresh, 'expires_at' => now()->addSeconds($expiresIn),
    ]);
}

it('returns a fresh access token without asking Strava, and rotates an expiring one exactly once', function () {
    $strava = (new MockStrava)->install();
    [$access, $refresh] = $strava->grant(expiresIn: 100); // inside the 300 s skew
    $account = tokenAccount($this->user, $access, $refresh, 100);

    $new = app(TokenManager::class)->accessToken($account);

    expect($new)->not->toBe($access)->and($strava->get('token_calls'))->toBe(1)
        ->and($strava->get('used_refresh'))->toBe([$refresh]);
    $stored = SourceConnection::forUser($this->user)->sole();
    expect($stored->access_token)->toBe($new)->and($stored->credential)->not->toBe($refresh)
        ->and($stored->token_refreshed_at)->not->toBeNull();

    // the new one is fresh: no second exchange
    expect(app(TokenManager::class)->accessToken($stored))->toBe($new)
        ->and($strava->get('token_calls'))->toBe(1);
});

it('takes the token another worker already rotated instead of spending the old refresh token again', function () {
    $strava = (new MockStrava)->install();
    [$access, $refresh] = $strava->grant(expiresIn: -60);
    tokenAccount($this->user, $access, $refresh, -60);
    $workerA = SourceConnection::forUser($this->user)->sole();
    $workerB = SourceConnection::forUser($this->user)->sole(); // read before A refreshed: stale

    $tokenA = app(TokenManager::class)->accessToken($workerA);
    $tokenB = app(TokenManager::class)->accessToken($workerB);

    expect($tokenB)->toBe($tokenA)->and($strava->get('token_calls'))->toBe(1)
        ->and($workerB->credential)->toBe($workerA->credential);
});

it('counts a rotation since the 401 as the forced refresh', function () {
    $strava = (new MockStrava)->install();
    [$access, $refresh] = $strava->grant();
    tokenAccount($this->user, $access, $refresh, 3600);
    $stale = SourceConnection::forUser($this->user)->sole();
    app(TokenManager::class)->refresh(SourceConnection::forUser($this->user)->sole(), force: true); // another worker, after its 401

    app(TokenManager::class)->refresh($stale, force: true); // this one's 401 came from the old token

    expect($strava->get('token_calls'))->toBe(1)
        ->and($stale->credential)->toBe(SourceConnection::forUser($this->user)->sole()->credential);
});

it('says token_invalid when Strava refuses the refresh token, and records it', function () {
    $strava = (new MockStrava)->install();
    tokenAccount($this->user, 'acc-dead', 'ref-never-issued', -60);

    expect(fn () => app(TokenManager::class)->accessToken(SourceConnection::forUser($this->user)->sole()))
        ->toThrow(StravaError::class);
    expect(SourceConnection::forUser($this->user)->sole()->last_error)->toBe('token_invalid')
        ->and(SourceConnection::forUser($this->user)->sole()->credential)->toBe('ref-never-issued'); // nothing half-written
});

it('spends a refresh token once when four workers refresh the same expired token at the same moment', function () {
    $dir = sys_get_temp_dir().'/mp-strava-race-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $strava = (new MockStrava)->shared($dir.'/strava.state')->install();
    [$access, $refresh] = $strava->grant(expiresIn: -60);
    tokenAccount($this->user, $access, $refresh, -60);
    $userId = (int) $this->user->id;

    $children = [];
    foreach (range(1, 4) as $n) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            // the child: its own database connection (the parent's socket is kept, never closed:
            // a closed inherited PDO would end the parent's session), the same expired row, a
            // barrier so that all four ask at once, the answer in a file, and no destructors
            $GLOBALS['mp_parent_pdo'] = DB::connection()->getPdo();
            DB::purge();
            try {
                $row = UserScope::actingAs($userId, fn () => SourceConnection::query()->sole());
                touch("{$dir}/ready-{$n}");
                for ($i = 0; $i < 500 && ! is_file("{$dir}/go"); $i++) {
                    usleep(5000);
                }
                $token = app(TokenManager::class)->accessToken($row);
                file_put_contents("{$dir}/child-{$n}", 'ok:'.$token);
            } catch (Throwable $e) {
                file_put_contents("{$dir}/child-{$n}", 'err:'.class_basename($e).':'.$e->getMessage());
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        $children[] = $pid;
    }
    for ($i = 0; $i < 500 && count(glob("{$dir}/ready-*")) < 4; $i++) {
        usleep(5000);
    }
    touch("{$dir}/go");
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $answers = array_map(fn ($n) => (string) @file_get_contents("{$dir}/child-{$n}"), range(1, 4));
    $stored = SourceConnection::forUser($this->user)->sole();
    [$calls, $used, $valid] = [$strava->get('token_calls'), $strava->get('used_refresh'), array_keys($strava->get('refresh'))];
    File::deleteDirectory($dir);

    expect($answers)->each->toStartWith('ok:')
        ->and(array_unique($answers))->toHaveCount(1)
        ->and($answers[0])->toBe('ok:'.$stored->access_token)
        ->and($calls)->toBe(1)
        ->and($used)->toBe([$refresh])
        ->and($valid)->toBe([$stored->credential]);
})->skip(! function_exists('pcntl_fork'), 'needs pcntl');
