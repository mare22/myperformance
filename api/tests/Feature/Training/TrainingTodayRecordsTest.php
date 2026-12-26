<?php

use App\Models\BestEffort;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\SessionRpe;
use App\Models\SyncRun;
use App\Models\TrainingPlan;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Training\TrainingFixture as F;

/*
| GET /api/v1/training/today and /records (+ /records/efforts): the Today and Records screens.
| Form as positions with tiers, the week strip with the plan, what waits for input; bests,
| progression, predictions that refuse a format with no predictable finish - and nothing of
| another user's in any of it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('shows an empty today honestly: no activity, no form, nothing invented', function () {
    $res = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json();

    expect($res['today'])->toBe(F::TODAY)
        ->and($res['last_activity'])->toBeNull()
        ->and($res['form']['available'])->toBeFalse()
        ->and($res['week']['compare']['unavailable'])->not->toBeNull()
        ->and(collect($res['week']['cards'])->firstWhere('key', 'distance_m')['previous'])->toBeNull()
        ->and($res['week_strip']['days'])->toHaveCount(7)
        ->and($res['week_strip']['plan'])->toBeNull()
        ->and($res['checkin']['last'])->toBeNull()
        ->and($res['freshness']['stale'])->toBeTrue()
        ->and($res['metrics']['acwr']['tier'])->toBe('C')
        ->and($res['next_race'])->toBeNull();
});

it('builds today from the user\'s own week, plan, form, check-in and ratings', function () {
    $mon = F::run($this->user, '2026-06-15');
    $tue = F::run($this->user, '2026-06-16', ['moving_time_s' => 2400]);
    F::track($tue);
    SessionRpe::factory()->for($mon)->create(['rpe' => 4]);
    F::dailyLoads($this->user, '2026-04-01', '2026-06-17');
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-16']);
    SyncRun::factory()->for($this->user)->create(['started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(19)]);
    Race::factory()->for($this->user)->create(['local_date' => '2026-09-20', 'priority' => 'B']);
    Race::factory()->for($this->user)->create(['local_date' => '2026-10-11', 'priority' => 'A', 'name' => 'Synthetic A race']);

    $plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-06-08', 'end_date' => '2026-07-05', 'status' => 'active']);
    $week = PlanWeek::factory()->for($plan)->create(['week_index' => 2, 'start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    PlanSession::factory()->for($week, 'week')->create(['local_date' => '2026-06-18', 'is_key' => true, 'title' => 'Synthetic intervals.']);

    // another user's activity on the same day, and their plan, must not show
    $other = F::user();
    F::run($other, '2026-06-17', ['name' => 'Not mine']);
    $theirPlan = TrainingPlan::factory()->for($other)->create(['start_date' => '2026-06-08', 'end_date' => '2026-07-05']);
    $theirWeek = PlanWeek::factory()->for($theirPlan)->create(['start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    PlanSession::factory()->for($theirWeek, 'week')->create(['local_date' => '2026-06-17', 'title' => 'Not mine.']);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json();
    $days = collect($res['week_strip']['days'])->keyBy('date');

    expect($res['last_activity']['id'])->toBe($tue->id)
        ->and($res['last_activity']['shape'])->not->toBeNull()
        ->and($res['week']['sessions'])->toBe(2)
        ->and($res['form']['available'])->toBeTrue()
        ->and($res['form']['as_of'])->toBe(F::TODAY)
        ->and($res['form']['tsb_band'])->toHaveKeys(['key', 'low', 'high'])
        ->and($res['form']['trend'])->toHaveCount(42)
        ->and($res['thresholds']['acwr']['sweet_hi'])->toEqual(1.3)
        ->and($days['2026-06-15']['activities'][0]['id'])->toBe($mon->id)
        ->and($days['2026-06-17']['activities'])->toBe([])
        ->and($days['2026-06-17']['planned'])->toBe([])
        ->and($days['2026-06-18']['planned'][0]['title'])->toBe('Synthetic intervals.')
        ->and($days['2026-06-18']['planned'][0]['is_key'])->toBeTrue()
        ->and($days['2026-06-18']['is_future'])->toBeTrue()
        ->and($res['week_strip']['plan']['week']['week_index'])->toBe(2)
        ->and($res['checkin']['today'])->toBeFalse()
        ->and($res['checkin']['last']['date'])->toBe('2026-06-16')
        ->and($res['checkin']['last']['days_ago'])->toBe(1)
        ->and($res['rpe']['rated'])->toBe(1)
        ->and($res['rpe']['unrated'])->toBe(1)
        ->and($res['rpe']['unrated_sessions'][0]['id'])->toBe($tue->id)
        ->and($res['freshness']['stale'])->toBeFalse()
        ->and($res['next_race']['name'])->toBe('Synthetic A race');
});

it('lists personal bests with their progression, all time and over recent form', function () {
    $old = F::run($this->user, '2025-03-01');
    $mid = F::run($this->user, '2025-09-01');
    $new = F::run($this->user, '2026-06-01');
    BestEffort::factory()->for($old)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1560]);
    BestEffort::factory()->for($mid)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1500]);
    BestEffort::factory()->for($new)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1530]);
    BestEffort::factory()->for($new)->create(['name' => '10k', 'distance_m' => 10000.0, 'elapsed_time_s' => 3100]);
    $deleted = F::run($this->user, '2026-05-01');
    BestEffort::factory()->for($deleted)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1200]);
    $deleted->delete(); // gone from Strava: its effort is no record
    $other = F::user();
    BestEffort::factory()->for(F::run($other, '2026-06-02'))->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 900]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/records')->assertOk()->json();
    $five = collect($res['bests'])->firstWhere('name', '5k');

    expect($five['best']['elapsed_time_s'])->toBe(1500)
        ->and($five['best']['activity_id'])->toBe($mid->id)
        ->and(collect($five['top'])->pluck('elapsed_time_s')->all())->toBe([1500, 1530, 1560])
        ->and($five['recent_best']['elapsed_time_s'])->toBe(1530)
        ->and($five['efforts'])->toBe(3)
        ->and(collect($five['progression'])->pluck('elapsed_time_s')->all())->toBe([1560, 1500])
        ->and($res['coverage']['complete'])->toBeTrue()
        ->and($res['coverage_note'])->toBeNull()
        ->and(collect($res['bests'])->pluck('name')->all())->toBe(['5k', '10k']);
});

it('predicts upcoming races from the user\'s efforts and refuses a backyard format, keeping the shape', function () {
    $run = F::run($this->user, '2026-06-01', ['max_hr' => 185.0, 'elapsed_time_s' => 3050]);
    BestEffort::factory()->for($run)->create(['name' => '10k', 'distance_m' => 10000.0, 'elapsed_time_s' => 3000]);
    $half = Race::factory()->for($this->user)->create(['local_date' => '2026-09-20', 'distance_m' => 21097.5, 'elevation_gain_m' => 0.0]);
    $backyard = Race::factory()->for($this->user)->backyard()->create(['local_date' => '2026-09-12']);
    $past = Race::factory()->for($this->user)->create(['local_date' => '2026-06-01', 'status' => 'done', 'goal_time_s' => 3100]);
    $past->forceFill(['activity_id' => $run->id])->save();

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/records')->assertOk()->json('races');
    $up = collect($res['upcoming'])->keyBy('id');

    expect($up[$half->id]['predictable'])->toBeTrue()
        ->and($up[$half->id]['prediction']['consensus_s'])->toBeGreaterThan(6000)
        ->and($up[$half->id]['prediction']['coverage']['complete'])->toBeTrue()
        ->and($up[$backyard->id]['predictable'])->toBeFalse()
        ->and($up[$backyard->id]['not_predictable_reason'])->toBe('last-man-standing: no distance model applies')
        ->and($up[$backyard->id]['prediction']['consensus_s'])->toBeNull()
        ->and($up[$backyard->id]['prediction']['estimates'])->toBe([])
        ->and($res['past'][0]['result']['elapsed_time_s'])->toBe(3050)
        ->and($res['past'][0]['result']['goal_delta_s'])->toBe(-50);
});

it('gives one distance\'s history with today\'s rank and the efforts that set a new best', function () {
    $a = F::run($this->user, '2025-01-01');
    $b = F::run($this->user, '2025-06-01');
    $c = F::run($this->user, '2026-01-01');
    BestEffort::factory()->for($a)->create(['name' => '1k', 'distance_m' => 1000.0, 'elapsed_time_s' => 250, 'pr_rank' => 1]);
    BestEffort::factory()->for($b)->create(['name' => '1k', 'distance_m' => 1000.0, 'elapsed_time_s' => 260]);
    BestEffort::factory()->for($c)->create(['name' => '1k', 'distance_m' => 1000.0, 'elapsed_time_s' => 240, 'pr_rank' => 1]);
    $other = F::user();
    BestEffort::factory()->for(F::run($other, '2025-02-01'))->create(['name' => '1k', 'distance_m' => 1000.0, 'elapsed_time_s' => 200]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/training/records/efforts?name=1k')->assertOk()->json();

    expect($res['count'])->toBe(3)
        ->and($res['best_s'])->toBe(240)
        ->and(collect($res['efforts'])->pluck('rank')->all())->toBe([2, 3, 1])
        ->and(collect($res['efforts'])->pluck('set_best')->all())->toBe([true, false, true]);

    $miss = $this->getJson('/api/v1/training/records/efforts?name=1K')->assertOk()->json();
    expect($miss['known'])->toBeFalse()
        ->and($miss['did_you_mean'])->toBe('1k')
        ->and($miss['efforts'])->toBe([]);
});

it('decides today in the user\'s own time zone, not the server\'s', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC')); // 00:30 on the 18th in Belgrade
    $res = $this->actingAs($this->user)->getJson('/api/v1/training/today')->assertOk()->json();
    expect($res['today'])->toBe('2026-06-18')->and($res['timezone'])->toBe('Europe/Belgrade');

    $this->user->forceFill(['timezone' => 'America/New_York'])->save(); // 18:30 on the 17th there
    freshGuards();
    expect($this->actingAs($this->user->fresh())->getJson('/api/v1/training/today')->json('today'))->toBe('2026-06-17');
});
