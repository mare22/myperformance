<?php

use App\Domain\Strava\Budget;
use App\Domain\Strava\StravaId;
use App\Domain\Strava\StravaSync;
use App\Models\Activity;
use App\Models\SourceConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\MockStrava;

/*
| Strava's 64-bit ids (announced for 1 June 2027): read exactly, `id_str` first, and sent to the
| browser as strings - JavaScript rounds an integer above 2^53, so 2^53 + 1 is the test value.
*/

uses(RefreshDatabase::class);

const PAST_JS_SAFE = 9_007_199_254_740_993; // 2^53 + 1: Number() turns it into ...992

it('reads an id from id_str first, then id, and refuses what already went through a float', function () {
    expect(StravaId::of(['id' => 1, 'id_str' => (string) PAST_JS_SAFE]))->toBe(PAST_JS_SAFE)
        ->and(StravaId::of(['id' => PAST_JS_SAFE]))->toBe(PAST_JS_SAFE)
        ->and(StravaId::of(['id_str' => '9223372036854775807']))->toBe(PHP_INT_MAX)
        ->and(StravaId::of(['id' => 9.007199254740993e15]))->toBeNull()
        ->and(StravaId::of(['id_str' => '9223372036854775808']))->toBeNull() // past signed 64-bit
        ->and(StravaId::of(['id_str' => '12a']))->toBeNull()
        ->and(StravaId::of(['id' => 0]))->toBeNull()
        ->and(StravaId::of(null))->toBeNull()
        ->and(StravaId::wire(PAST_JS_SAFE))->toBe('9007199254740993')
        ->and(StravaId::wire(null))->toBeNull();
});

it('syncs an activity whose id is past 2^53 and sends both Strava ids to the browser as strings', function () {
    $raw = sys_get_temp_dir().'/mp-strava-id-'.bin2hex(random_bytes(4));
    config(['import.raw_root' => $raw]);
    Cache::forget(Budget::KEY);
    Bus::fake();
    $user = User::factory()->withTwoFactor()->create();
    $strava = (new MockStrava(PAST_JS_SAFE + 2))->install();
    [$access, $refresh] = $strava->grant();
    SourceConnection::factory()->for($user)->create(['external_account_id' => (string) (PAST_JS_SAFE + 2), 'access_token' => $access, 'credential' => $refresh]);
    $strava->activity(PAST_JS_SAFE, 2);

    try {
        expect(app(StravaSync::class)->run($user, 'manual')['status'])->toBe('ok');
        $activity = Activity::forUser($user)->sole();
        expect($activity->strava_id)->toBe(PAST_JS_SAFE);

        $this->actingAs($user)->getJson("/api/v1/training/activities/{$activity->id}")->assertOk()
            ->assertJsonPath('activity.strava_id', '9007199254740993');
        $this->getJson('/api/v1/strava')->assertOk()
            ->assertJsonPath('account.athlete_id', (string) (PAST_JS_SAFE + 2));
    } finally {
        File::deleteDirectory($raw);
    }
});
