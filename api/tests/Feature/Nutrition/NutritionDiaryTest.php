<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The diary: GET /api/v1/nutrition/diary[/{date}]. Goal - Food + Exercise = Remaining with the user's
| own base winning over the estimate, training netted at the base's rate, macros against the goal
| row (never a default), slots summed on the server, a waiting sentence making the slot and the
| day a floor, an unlogged day absent rather than zero - and nobody else's meals.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
});

it('draws the day as goal - food + exercise = remaining, with the base the user typed', function () {
    F::goal($this->user);
    F::run($this->user, F::TODAY, 800.0);
    F::meal($this->user, F::TODAY, 'breakfast', 500.0, 10.0, 20.0, 5.0);
    F::meal($this->user, F::TODAY, 'lunch', 700.0, 30.0, 80.0, 20.0);
    F::pending($this->user, F::TODAY, 'dinner');
    $other = F::user();
    F::meal($other, F::TODAY, 'lunch', 4000.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->assertOk()->json();
    $e = $res['energy'];

    expect($res['date'])->toBe(F::TODAY)
        ->and($res['is_today'])->toBeTrue()
        ->and($e['goal_kcal'])->toBe(2400)
        ->and($e['goal_source'])->toBe('athlete')
        ->and($e['goal_low'])->toBe(2400)->and($e['goal_high'])->toBe(2400) // the user's number has no range
        ->and($e['exercise_kcal'])->toEqual(697.2) // 800 - 2400/1440 x 61.7 min, netted
        ->and($e['exercise_gross_kcal'])->toEqual(800.0)
        ->and($e['food_kcal'])->toEqual(1200.0)
        ->and($e['total_goal_kcal'])->toBe(3097)
        ->and($e['remaining_kcal'])->toEqual(1897.0)
        ->and($e['remaining_floor'])->toBeTrue() // a sentence waits: remaining is an upper bound
        ->and($e['food_floor'])->toBeTrue()
        ->and($e['over'])->toBeFalse()
        ->and($res['unparsed'])->toBe(1)
        ->and($res['goal']['caveats'])->toContain('training_netted', 'meals_not_costed')
        ->and($res['goal']['base']['estimate_kcal'])->toBe(2457); // Mifflin x 1.4 shipped beside it

    // macros against the goal row: 2.0 g/kg protein, 1.0 g/kg fat, carbohydrate the remainder
    expect($res['macros']['protein_g'])->toMatchArray(['eaten' => 40.0, 'goal' => 160, 'remaining' => 120.0])
        ->and($res['macros']['fat_g'])->toMatchArray(['eaten' => 25.0, 'goal' => 80])
        ->and($res['macros']['carb_g']['goal'])->toBe(434);

    $slots = collect($res['slots'])->keyBy(fn ($s) => $s['slot'] ?? 'none');
    expect($slots->keys()->all())->toBe(['breakfast', 'lunch', 'snack', 'dinner'])
        ->and($slots['breakfast']['totals']['kcal'])->toEqual(500.0)
        ->and($slots['lunch']['totals']['kcal'])->toEqual(700.0)
        ->and($slots['snack']['logged'])->toBeFalse()
        ->and($slots['snack']['totals']['kcal'])->toBeNull() // nothing logged: null, not 0
        ->and($slots['dinner']['floor'])->toBeTrue()
        ->and($slots['dinner']['unparsed'])->toBe(1)
        ->and($slots['dinner']['totals']['kcal'])->toBeNull()
        ->and($slots['dinner']['meals'][0]['kind'])->toBe('sentence')
        ->and($slots['dinner']['meals'][0]['items'])->toBe([])
        ->and($slots['breakfast']['meals'][0]['items'][0])->toMatchArray(['kcal' => 500.0, 'grams' => 100.0, 'unit' => 'g']);
});

it('says an unlogged day is unknown, not a day of zero calories', function () {
    F::goal($this->user);
    F::meal($this->user, '2026-06-15', 'lunch', 900.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary/2026-06-16')->assertOk()->json();

    expect($res['logged'])->toBeFalse()
        ->and($res['totals'])->toBeNull()
        ->and($res['energy']['food_kcal'])->toBeNull()
        ->and($res['energy']['remaining_kcal'])->toBeNull()
        ->and($res['macros']['protein_g']['eaten'])->toBeNull()
        ->and($res['caveats'])->toContain('nothing_logged');

    $week = collect($res['week']['days'])->keyBy('date');
    expect($res['week']['start'])->toBe('2026-06-15')
        ->and($week)->toHaveCount(7)
        ->and($week['2026-06-15'])->toMatchArray(['logged' => true, 'kcal' => 900.0])
        ->and($week['2026-06-16'])->toMatchArray(['logged' => false, 'kcal' => null])
        ->and($week['2026-06-18'])->toMatchArray(['is_future' => true, 'goal_kcal' => null]);
});

it('estimates the base by Mifflin-St Jeor x 1.4 with its range when the user typed none', function () {
    F::goal($this->user, ['base_kcal' => null]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->assertOk()->json();
    $e = $res['energy'];

    expect($e['goal_source'])->toBe('estimate')
        ->and($e['goal_kcal'])->toBe(2457) // (10 x 80 + 6.25 x 180 - 5 x 35 + 5) x 1.4
        ->and($e['goal_low'])->toBeLessThan(2457)
        ->and($e['goal_high'])->toBeGreaterThan(2457)
        ->and($res['goal']['caveats'])->toContain('base_is_estimate')
        ->and($res['goal']['base']['bmr']['kcal'])->toBe(1755);
});

it('has no macro goal unless the goal row sets one (no gram per kilo is assumed)', function () {
    F::goal($this->user, ['protein_g_per_kg' => null, 'fat_g_per_kg' => null]);
    F::meal($this->user, F::TODAY, 'lunch', 600.0, 40.0, 50.0, 20.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->assertOk()->json();

    expect($res['macros']['reason'])->toBe('no_macro_goal')
        ->and($res['macros']['protein_g'])->toMatchArray(['eaten' => 40.0, 'goal' => null, 'remaining' => null])
        ->and($res['energy']['total_goal_kcal'])->toBe(2400);
});

it('leaves a macro total unknown when one item does not state it, and says it is over without a verdict', function () {
    F::goal($this->user, ['base_kcal' => 1000]);
    F::meal($this->user, F::TODAY, 'lunch', 800.0, 30.0, 50.0, 20.0);
    F::meal($this->user, F::TODAY, 'dinner', 600.0, null, null, null);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->assertOk()->json();

    expect($res['totals']['kcal'])->toEqual(1400.0)
        ->and($res['totals']['protein_g'])->toBeNull()
        ->and($res['macros']['protein_g']['eaten'])->toBeNull()
        ->and($res['caveats'])->toContain('macro_not_stated')
        ->and($res['energy']['over'])->toBeTrue()
        ->and($res['energy']['remaining_kcal'])->toEqual(-400.0);
});

it('puts a meal without a slot in a fifth section and never derives the slot from the time', function () {
    F::goal($this->user);
    F::meal($this->user, F::TODAY, null, 300.0, 5.0, 40.0, 10.0, ['time' => '07:30']);

    $slots = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->assertOk()->json('slots');

    expect($slots)->toHaveCount(5)
        ->and($slots[0]['logged'])->toBeFalse() // 07:30 is not breakfast unless the user said so
        ->and($slots[4]['slot'])->toBeNull()
        ->and($slots[4]['totals']['kcal'])->toEqual(300.0);
});

it('answers 404 for a date that is not on the calendar and for a path that is not a date', function () {
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary/2026-02-30')->assertNotFound();
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary/yesterday')->assertNotFound();
});

it('refuses the diary to a guest', function () {
    $this->getJson('/api/v1/nutrition/diary')->assertUnauthorized();
});
