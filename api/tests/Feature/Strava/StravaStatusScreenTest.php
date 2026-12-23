<?php

use App\Domain\Strava\Budget;
use App\Models\Activity;
use App\Models\SourceConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\MockStrava;

/*
| What Podešavanja -> Strava draws beyond the connection: the backfill's progress (its
| denominators beside `pending`) and Strava's rate limit in words (ok / waiting / blocked and
| until when, never the raw counts). Each user sees only their own activities.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    (new MockStrava)->install();
    Cache::forget(Budget::KEY);
    $this->user = User::factory()->withTwoFactor()->create();
    $this->other = User::factory()->withTwoFactor()->create();
});

function statusActivity(User $user, array $extra = []): Activity
{
    return Activity::factory()->for($user)->create(array_merge(['source' => 'strava', 'strava_id' => fake()->unique()->numberBetween(1, 9_999_999),
        'sport_type' => 'Run', 'manual' => false, 'detail_synced_at' => now(), 'streams_synced_at' => now()], $extra));
}

it('gives the backfill its denominators, counted over the caller\'s own activities only', function () {
    SourceConnection::factory()->for($this->user)->create();
    statusActivity($this->user);
    statusActivity($this->user, ['detail_synced_at' => null, 'streams_synced_at' => null]);
    statusActivity($this->user, ['sport_type' => 'Workout', 'streams_synced_at' => null]); // gets no streams
    statusActivity($this->other, ['detail_synced_at' => null, 'streams_synced_at' => null]);
    statusActivity($this->other);

    $this->actingAs($this->user)->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('pending', ['details' => 1, 'streams' => 1])
        ->assertJsonPath('backfill', ['activities' => 3, 'streams' => 2])
        ->assertJsonPath('rate_limit', ['state' => 'ok', 'window' => null, 'until' => null]);
});

it('has no backfill while not connected, and no rate limit without credentials', function () {
    $this->actingAs($this->user)->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('backfill', null)->assertJsonPath('rate_limit.state', 'ok');

    config(['strava.credentials' => []]);
    $this->getJson('/api/v1/strava')->assertOk()->assertJsonPath('rate_limit', null);
});

it('says the rate limit in states: waiting at the safety margin, blocked after a 429', function () {
    SourceConnection::factory()->for($this->user)->create();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:07:00', 'UTC'));

    Budget::update(['X-RateLimit-Limit' => '200,2000', 'X-RateLimit-Usage' => '199,500']);
    $this->actingAs($this->user)->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('rate_limit.state', 'waiting')->assertJsonPath('rate_limit.window', 'short')
        ->assertJsonPath('rate_limit.until', '2026-11-10T10:15:01+00:00');

    Budget::exhausted(['X-RateLimit-Limit' => '200,2000', 'X-RateLimit-Usage' => '200,2000']);
    $response = $this->getJson('/api/v1/strava')->assertOk()
        ->assertJsonPath('rate_limit.state', 'blocked')->assertJsonPath('rate_limit.window', 'daily');
    expect($response->json('rate_limit'))->toHaveKeys(['state', 'window', 'until'])->toHaveCount(3);

    $this->travelTo(CarbonImmutable::parse('2026-11-11 00:01:00', 'UTC'));
    $this->getJson('/api/v1/strava')->assertOk()->assertJsonPath('rate_limit.state', 'ok');
});
