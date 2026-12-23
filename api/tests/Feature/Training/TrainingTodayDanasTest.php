<?php

use App\Models\Activity;
use App\Models\ActivityZoneTime;
use App\Models\BestEffort;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Training\TrainingFixture as F;

/*
| What the Danas screen reads from GET /api/v1/training/today beyond the brief: this week's runs on
| their own (`week_runs`: kilometres never add a ride to a run), the morning recovery against the
| user's own 28 days (`recovery`), and the last activity with the feed card's zone shares and medals.
| Synthetic data only; another user's rows never reach any of it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('keeps this week\'s runs apart from every sport, against the same days of last week', function () {
    F::run($this->user, '2026-06-15', ['distance_m' => 8000.0]);
    Activity::factory()->for($this->user)->on('2026-06-16')->create([
        'sport_type' => 'Ride', 'distance_m' => 40000.0, 'moving_time_s' => 5400, 'elapsed_time_s' => 5500,
    ]);
    F::run($this->user, '2026-06-08', ['distance_m' => 6000.0]); // last Monday: inside the same elapsed days
    F::run($this->user, '2026-06-12', ['distance_m' => 20000.0]); // last Friday: outside them
    F::run(F::user(), '2026-06-16', ['distance_m' => 30000.0]); // another user's run, same week

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json();
    $runs = collect($res['week_runs']['cards'])->keyBy('key');
    $all = collect($res['week']['cards'])->keyBy('key');

    expect($res['week_runs']['sports'])->toBe(['Run', 'TrailRun', 'VirtualRun'])
        ->and($runs['distance_m']['value'])->toEqual(8000.0)
        ->and($runs['distance_m']['previous'])->toEqual(6000.0)
        ->and($runs['distance_m']['delta'])->toEqual(2000.0)
        ->and($runs['distance_m']['last_week_total'])->toEqual(26000.0)
        ->and($res['week_runs']['sessions'])->toBe(1)
        ->and($all['distance_m']['value'])->toEqual(48000.0)
        ->and($res['week']['sessions'])->toBe(2);
});

it('compares the morning recovery with the user\'s own baseline, and says missing when there is no check-in today', function () {
    foreach (range(1, 8) as $d) {
        WellnessCheckin::factory()->for($this->user)->create([
            'local_date' => CarbonImmutable::parse(F::TODAY)->subDays($d)->format('Y-m-d'), 'resting_hr' => 50, 'sleep_s' => 25200,
        ]);
    }
    WellnessCheckin::factory()->for(F::user())->create(['local_date' => F::TODAY, 'resting_hr' => 90]);

    $before = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('recovery');
    expect($before['checked_in'])->toBeFalse()
        ->and(collect($before['fields'])->firstWhere('key', 'resting_hr')['today'])->toBeNull()
        ->and(collect($before['fields'])->firstWhere('key', 'resting_hr')['delta'])->toBeNull();

    WellnessCheckin::factory()->for($this->user)->create(['local_date' => F::TODAY, 'resting_hr' => 53, 'sleep_s' => 27000, 'hrv_rmssd_ms' => null]);
    $rec = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('recovery');
    $fields = collect($rec['fields'])->keyBy('key');

    expect($rec['checked_in'])->toBeTrue()
        ->and(array_keys($fields->all()))->toBe(['sleep_secs', 'hrv_rmssd', 'resting_hr'])
        ->and($fields['resting_hr']['today'])->toBe(53)
        ->and($fields['resting_hr']['baseline']['mean'])->toEqual(50.0)
        ->and($fields['resting_hr']['baseline']['n'])->toBe(8)
        ->and($fields['resting_hr']['delta'])->toEqual(3.0)
        ->and($fields['resting_hr']['polarity'])->toBe('lowerIsBetter')
        ->and($fields['sleep_secs']['delta'])->toEqual(1800.0)
        ->and($fields['hrv_rmssd']['today'])->toBeNull()
        ->and($fields['hrv_rmssd']['delta'])->toBeNull();
});

it('gives the last activity the feed card\'s zone shares and medals, never another user\'s', function () {
    $run = F::run($this->user, '2026-06-16');
    foreach ([600.0, 1800.0, 600.0, 0.0, 0.0] as $i => $s) {
        ActivityZoneTime::factory()->for($run)->create(['model' => 'hr', 'zone_index' => $i, 'zone_name' => 'Z'.($i + 1), 'seconds' => $s]);
    }
    BestEffort::factory()->for($run)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1300, 'moving_time_s' => 1300, 'pr_rank' => 1]);

    $last = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('last_activity');
    expect($last['id'])->toBe($run->id)
        ->and(array_column($last['hr_zones'], 'share_pct'))->toEqual([20.0, 60.0, 20.0, 0.0, 0.0])
        ->and($last['medals'])->toMatchArray(['gold' => 1, 'silver' => 0, 'bronze' => 0])
        ->and($last['medals']['top']['name'])->toBe('5k');

    // a newer activity of another user's is never "the last activity", and lends it nothing
    $other = F::user();
    $theirs = F::run($other, F::TODAY);
    BestEffort::factory()->for($theirs)->create(['name' => '10k', 'distance_m' => 10000.0, 'elapsed_time_s' => 2600, 'pr_rank' => 1]);
    $again = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('last_activity');
    expect($again['id'])->toBe($run->id)->and($again['medals']['top']['name'])->toBe('5k');

    $bare = F::run($this->user, F::TODAY);
    $plain = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json('last_activity');
    expect($plain['id'])->toBe($bare->id)->and($plain['hr_zones'])->toBeNull()->and($plain['medals'])->toBeNull();
});
