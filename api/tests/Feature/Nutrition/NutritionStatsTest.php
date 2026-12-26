<?php

use App\Models\JournalEntry;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Statistics -> Nutrition: GET /api/v1/nutrition/stats. Unlogged days are absent from every mean
| (a gap, never a zero), a day with a meal waiting and today are left out of the balance and
| counted, the weight's rolling mean skips missing days, and the window follows the training
| presets, clamped to the first logged meal.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
    F::goal($this->user, ['base_kcal' => 2000]);
});

it('leaves unlogged and half-costed days out of the balance and says how many', function () {
    F::meal($this->user, '2026-06-08', 'lunch', 1800.0, 100.0, 200.0, 60.0);
    F::meal($this->user, '2026-06-10', 'lunch', 2200.0, 120.0, 250.0, 70.0);
    F::meal($this->user, '2026-06-12', 'lunch', 900.0, 50.0, 100.0, 30.0);
    F::pending($this->user, '2026-06-12', 'dinner'); // a floor: not a light day
    F::meal($this->user, F::TODAY, 'breakfast', 400.0);
    F::meal(F::user(), '2026-06-09', 'lunch', 5000.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/stats?range=30d')->assertOk()->json();
    $days = collect($res['days'])->keyBy('date');

    expect($res['window'])->toMatchArray(['start' => '2026-06-08', 'end' => F::TODAY, 'clamped_to_first_meal' => true])
        ->and($days['2026-06-09'])->toMatchArray(['logged' => false, 'kcal' => null, 'complete' => false])
        ->and($days['2026-06-12'])->toMatchArray(['logged' => true, 'floor' => true, 'complete' => false])
        ->and($days[F::TODAY])->toMatchArray(['in_progress' => true, 'complete' => false])
        ->and($res['balance'])->toMatchArray([
            'days_compared' => 2, 'days_partial' => 1, 'days_in_progress' => 1, 'days_not_logged' => 6,
            'intake_kcal' => 4000.0, 'target_kcal' => 4000, 'balance_kcal' => 0.0, 'mean_intake_kcal' => 2000.0, 'target_range_source' => 'athlete',
        ])
        ->and($res['macro_shares']['days'])->toBe(2)
        ->and($res['macro_shares']['intake']['protein_g'])->toEqual(220.0)
        ->and($res['caveats'])->toContain('unlogged_days_left_out', 'partial_days_left_out', 'today_in_progress');

    $week = collect($res['weeks'])->firstWhere('start', '2026-06-08');
    expect($week)->toMatchArray(['days_logged' => 3, 'days_complete' => 2, 'kcal_mean' => 2000.0]);
});

it('shares the macros over the compared days that state them, counting the day left out', function () {
    F::meal($this->user, '2026-06-08', 'lunch', 1800.0, 100.0, 200.0, 60.0);
    F::meal($this->user, '2026-06-09', 'lunch', 2000.0, null, null, null); // a quick add without macros
    F::meal($this->user, '2026-06-10', 'lunch', 2200.0, 120.0, 250.0, 70.0);

    $shares = $this->actingAs($this->user)->getJson('/api/v1/nutrition/stats?start=2026-06-08&end=2026-06-11')->assertOk()->json('macro_shares');

    expect($shares['days'])->toBe(3)
        ->and($shares['intake']['protein_g'])->toBeNull() // one day without a macro: the window's macro is unknown
        ->and($shares['stated'])->toMatchArray(['days' => 2, 'days_left_out' => 1, 'kcal' => 4000.0])
        ->and($shares['stated']['intake']['protein_g'])->toEqual(220.0)
        ->and($shares['stated']['intake']['carb_g'])->toEqual(450.0)
        ->and(array_sum($shares['stated']['intake']['percent']))->toEqualWithDelta(100.0, 0.2);
});

it('draws the weight with a rolling mean over measured days only, a weigh-in winning over a check-in', function () {
    F::meal($this->user, '2026-05-20', 'lunch', 2000.0);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-01', 'weight_kg' => 80.0]);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-03', 'weight_kg' => 79.0]);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'weight_kg' => 90.0]);
    JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'type' => 'weight', 'value' => 78.5, 'label' => null, 'note' => null]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/stats?start=2026-06-01&end=2026-06-14')->assertOk()->json('weight');
    $rolling = collect($res['rolling'])->keyBy('date');

    expect($res['n'])->toBe(3)
        ->and(collect($res['points'])->pluck('kg', 'date')->all())->toEqual(['2026-06-01' => 80.0, '2026-06-03' => 79.0, '2026-06-10' => 78.5])
        ->and($res['points'][2]['source'])->toBe('journal')
        ->and($rolling['2026-06-03'])->toMatchArray(['kg' => 79.5, 'n' => 2])
        ->and($rolling['2026-06-09'])->toMatchArray(['kg' => 79.0, 'n' => 1])
        ->and($rolling['2026-06-10']['kg'])->toEqual(78.5)
        ->and($rolling['2026-06-14']['kg'])->toEqual(78.5)
        ->and($res['change_kg'])->toEqual(-1.5);

    $gap = $this->actingAs($this->user)->getJson('/api/v1/nutrition/stats?start=2026-05-20&end=2026-05-31')->json('weight.rolling');
    expect(collect($gap)->pluck('kg')->unique()->all())->toBe([null]); // no weight: a gap, never interpolated
});

it('answers a window before any meal as unavailable, and reads the training presets', function () {
    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/stats?range=nonsense')->assertOk()->json();

    expect($res['window_unavailable'])->toBeTrue()
        ->and($res['window']['unreadable'])->toBe(['range'])
        ->and($res['balance']['days_compared'])->toBe(0)
        ->and($res['balance']['balance_kcal'])->toBeNull();
});
