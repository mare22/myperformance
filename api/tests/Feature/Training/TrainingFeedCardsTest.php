<?php

use App\Models\ActivityZoneTime;
use App\Models\BestEffort;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The feed card's extras on GET /api/v1/training/activities: each row's heart-rate zone shares
| (the card's zone bar) and its best-effort medals (Strava's PR rank 1-3 at the time). Missing is
| null, never a bar of zeros; another user's zone time and efforts never reach a row.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

function feedCardZoneTimes($activity, array $seconds, string $model = 'hr'): void
{
    foreach ($seconds as $i => $s) {
        ActivityZoneTime::factory()->for($activity)->create([
            'model' => $model, 'zone_index' => $i, 'zone_name' => 'Z'.($i + 1), 'seconds' => $s,
        ]);
    }
}

it('ships each row\'s heart-rate zone shares, and null where there is no zone time', function () {
    $run = F::run($this->user, '2026-06-10');
    feedCardZoneTimes($run, [300.0, 1500.0, 900.0, 300.0, 0.0]);
    feedCardZoneTimes($run, [600.0, 600.0, 600.0, 600.0, 600.0], 'gap'); // another model: never in the bar
    $bare = F::run($this->user, '2026-06-11');

    $rows = collect($this->actingAs($this->user)->getJson('/api/v1/training/activities')->assertOk()->json('activities'))->keyBy('id');

    expect(array_column($rows[$run->id]['hr_zones'], 'zone_index'))->toBe([0, 1, 2, 3, 4])
        ->and(array_column($rows[$run->id]['hr_zones'], 'share_pct'))->toEqual([10.0, 50.0, 30.0, 10.0, 0.0])
        ->and($rows[$run->id]['hr_zones'][1]['seconds'])->toEqual(1500.0)
        ->and($rows[$bare->id]['hr_zones'])->toBeNull();
});

it('counts the medals Strava ranked 1 to 3 and names the top one', function () {
    $run = F::run($this->user, '2026-06-10');
    $efforts = [
        ['1k', 1000.0, 230, 2], ['5k', 5000.0, 1290, 1], ['1 mile', 1609.0, 380, 1], ['10k', 10000.0, 2700, null],
    ];
    foreach ($efforts as [$name, $m, $t, $rank]) {
        BestEffort::factory()->for($run)->create(['name' => $name, 'distance_m' => $m, 'elapsed_time_s' => $t, 'moving_time_s' => $t, 'pr_rank' => $rank]);
    }
    $plain = F::run($this->user, '2026-06-11');
    BestEffort::factory()->for($plain)->create(['name' => '1k', 'distance_m' => 1000.0, 'elapsed_time_s' => 250, 'pr_rank' => null]);

    $rows = collect($this->actingAs($this->user)->getJson('/api/v1/training/activities')->assertOk()->json('activities'))->keyBy('id');

    expect($rows[$run->id]['medals'])->toMatchArray(['gold' => 2, 'silver' => 1, 'bronze' => 0])
        ->and($rows[$run->id]['medals']['top'])->toMatchArray(['name' => '5k', 'pr_rank' => 1, 'elapsed_time_s' => 1290])
        ->and($rows[$plain->id]['medals'])->toBeNull();
});

it('never puts another user\'s zone time or efforts on a row', function () {
    $mine = F::run($this->user, '2026-06-10');
    $other = F::user();
    $theirs = F::run($other, '2026-06-10');
    feedCardZoneTimes($theirs, [100.0, 100.0, 100.0, 100.0, 100.0]);
    BestEffort::factory()->for($theirs)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1200, 'pr_rank' => 1]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/activities')->assertOk()->json();

    expect(array_column($res['activities'], 'id'))->toBe([$mine->id])
        ->and($res['activities'][0]['hr_zones'])->toBeNull()
        ->and($res['activities'][0]['medals'])->toBeNull();
});
