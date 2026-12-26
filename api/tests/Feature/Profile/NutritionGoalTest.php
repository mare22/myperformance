<?php

use App\Domain\Nutrition\Goals;
use App\Domain\Training\Payloads\Context;
use App\Models\AthleteProfile;
use App\Models\NutritionGoal;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Settings -> Profile and zones, the nutrition goal: GET /api/v1/profile/nutrition-goal shows the
| goal in force with what Nutrition\Goals would estimate from the profile (or what it lacks), PUT
| writes the row dated today in the user's time zone and never an older one. What is written is
| what Nutrition\Goals and the diary read. Synthetic athletes only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

/** A user's goal rows, oldest first, read past the scope. */
function goalRows(User $user): array
{
    return NutritionGoal::forUser($user)->orderBy('valid_from')->get()->all();
}

/** A profile the estimate can be computed from: 10 x 70 + 6.25 x 180 - 5 x 36 + 5 = 1650 kcal at rest. */
function goalProfile(User $user, array $attributes = []): AthleteProfile
{
    return AthleteProfile::factory()->for($user)->create($attributes + ['sex' => 'M', 'birthdate' => '1990-01-01', 'birth_year' => 1990, 'height_cm' => 180.0, 'weight_kg' => 70.0]);
}

it('shows no goal before the first, and says what the estimate lacks', function () {
    $out = $this->actingAs($this->user)->getJson('/api/v1/profile/nutrition-goal')->assertOk()->json();

    expect($out['today'])->toBe(F::TODAY)
        ->and($out['goal'])->toBeNull()
        ->and($out['estimate'])->toMatchArray(['kcal' => null, 'low' => null, 'high' => null, 'bmr_kcal' => null, 'formula' => 'mifflin_st_jeor',
            'missing' => ['weight_kg', 'height_cm', 'birth_date'], 'reason' => 'profile_incomplete', 'caveats' => []])
        ->and($out['day']['kcal'])->toBeNull()->and($out['day']['not_computable'])->toBe('no_base')
        ->and($out['limits']['base_kcal'])->toBe([800, 8000])
        ->and($out['limits']['held_until'])->toBe([F::TODAY, null])
        ->and(goalRows($this->user))->toBe([]);
});

it('estimates the base from the profile with its range, and names the sex it computed with', function () {
    goalProfile($this->user);
    $out = $this->actingAs($this->user)->getJson('/api/v1/profile/nutrition-goal')->assertOk()->json();
    expect($out['estimate'])->toMatchArray(['kcal' => 2310, 'low' => 2079, 'high' => 2541, 'bmr_kcal' => 1650, 'activity_factor' => 1.4,
        'missing' => [], 'reason' => null, 'caveats' => []])
        ->and($out['estimate']['basis'])->toMatchArray(['weight_kg' => 70, 'height_cm' => 180, 'age' => 36, 'sex' => 'M'])
        ->and($out['day'])->toMatchArray(['kcal' => 2310, 'base_kcal' => 2310, 'base_source' => 'estimate', 'adjustment_kcal' => 0]);

    AthleteProfile::forUser($this->user)->update(['sex' => null]);
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('estimate.kcal', 2310)
        ->assertJsonPath('estimate.caveats', ['sex_unknown_computed_as_male']);
    AthleteProfile::forUser($this->user)->update(['sex' => 'X']);
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('estimate.bmr_kcal', 1484)
        ->assertJsonPath('estimate.caveats', ['sex_other_computed_as_female']);
});

it('offers three paces with the kilograms a week each stands for, and the energy of a gram of each macro', function () {
    // the same with an empty profile: neither depends on the athlete
    $out = $this->actingAs($this->user)->getJson('/api/v1/profile/nutrition-goal')->assertOk()->json();

    expect($out['paces'])->toBe([
        ['key' => 'easy', 'kcal' => 250, 'kg_per_week' => 0.2],
        ['key' => 'moderate', 'kcal' => 500, 'kg_per_week' => 0.5],
        ['key' => 'fast', 'kcal' => 750, 'kg_per_week' => 0.7],
    ])->and($out['kcal_per_g'])->toEqual(['protein_g' => 4, 'carb_g' => 4, 'fat_g' => 9]);

    // every pace, either way, is an adjustment the API takes, and the answer to a write carries them too
    foreach ($out['paces'] as $pace) {
        foreach ([-$pace['kcal'], $pace['kcal']] as $adjustment) {
            $this->putJson('/api/v1/profile/nutrition-goal', ['adjustment_kcal' => $adjustment])->assertOk()
                ->assertJsonPath('goal.adjustment_kcal', $adjustment)->assertJsonPath('paces', $out['paces']);
        }
    }
});

it('writes the first goal dated today, in "my number" mode with a deficit and macros per kilogram', function () {
    goalProfile($this->user);
    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', [
        'base_kcal' => 2500, 'adjustment_kcal' => -300, 'held_until' => '2026-09-01', 'macro_mode' => 'g_per_kg',
        'protein_g_per_kg' => '1,8', 'fat_g_per_kg' => 1, 'training_credit' => 'trailing_7',
    ])->assertOk()->json();

    expect($out['goal'])->toMatchArray(['valid_from' => F::TODAY, 'base_kcal' => 2500, 'activity_factor' => 1.4, 'adjustment_kcal' => -300,
        'held_until' => '2026-09-01', 'macro_mode' => 'g_per_kg', 'protein_g_per_kg' => 1.8, 'fat_g_per_kg' => 1,
        'protein_pct' => null, 'fat_pct' => null, 'carb_pct' => null, 'training_credit' => 'trailing_7'])
        ->and($out['goal']['updated_at'])->toBeString()
        ->and($out['day'])->toMatchArray(['kcal' => 2200, 'base_kcal' => 2500, 'base_source' => 'athlete', 'adjustment_kcal' => -300])
        ->and($out['day']['macros'])->toMatchArray(['protein_g' => 126, 'fat_g' => 70, 'reason' => null])
        // the estimate is still shown beside the user's own number
        ->and($out['estimate']['kcal'])->toBe(2310);

    $rows = goalRows($this->user);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->user_id)->toBe($this->user->id)
        ->and($rows[0]->valid_from->format('Y-m-d'))->toBe(F::TODAY)
        ->and($rows[0]->base_kcal)->toBe(2500)->and($rows[0]->protein_g_per_kg)->toBe(1.8)
        ->and($rows[0]->net_of_resting)->toBeTrue()->and($rows[0]->training_credit_pct)->toBe(1.0);
});

it('writes "estimate it" as a null base, and an empty body as the first goal with nothing invented', function () {
    $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', [])->assertOk()
        ->assertJsonPath('goal.base_kcal', null)->assertJsonPath('goal.adjustment_kcal', 0)
        ->assertJsonPath('goal.protein_g_per_kg', null)->assertJsonPath('goal.fat_g_per_kg', null)->assertJsonPath('goal.held_until', null);
    expect(goalRows($this->user))->toHaveCount(1);

    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400])->assertOk()->assertJsonPath('goal.base_kcal', 2400);
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => null])->assertOk()->assertJsonPath('goal.base_kcal', null)
        ->assertJsonPath('day.base_source', 'estimate');
    expect(goalRows($this->user))->toHaveCount(1);
});

it('makes today\'s row from the goal in force and never rewrites an older one', function () {
    NutritionGoal::factory()->for($this->user)->create(['valid_from' => '2026-01-01', 'base_kcal' => 2500, 'activity_factor' => 1.55, 'adjustment_kcal' => -200,
        'protein_g_per_kg' => 1.8, 'fat_g_per_kg' => 1.0, 'training_credit' => 'same_day', 'training_credit_pct' => 0.8, 'net_of_resting' => false,
        'held_until' => '2026-03-01', 'note' => 'Blagi deficit do proleća.']);
    $old = goalRows($this->user)[0]->getAttributes();
    $this->actingAs($this->user);
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('goal.valid_from', '2026-01-01')->assertJsonPath('goal.activity_factor', 1.55);

    $out = $this->putJson('/api/v1/profile/nutrition-goal', ['adjustment_kcal' => 0, 'held_until' => null])->assertOk()->json();

    $rows = goalRows($this->user);
    expect($out['goal'])->toMatchArray(['valid_from' => F::TODAY, 'base_kcal' => 2500, 'adjustment_kcal' => 0, 'held_until' => null,
        'protein_g_per_kg' => 1.8, 'fat_g_per_kg' => 1, 'activity_factor' => 1.55])
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]->getAttributes())->toBe($old)
        // what the screen does not edit carries over; the note belonged to the older version
        ->and($rows[1]->training_credit_pct)->toBe(0.8)->and($rows[1]->net_of_resting)->toBeFalse()->and($rows[1]->note)->toBeNull();

    // a second change on the same day updates today's row
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2600])->assertOk()->assertJsonPath('goal.valid_from', F::TODAY);
    expect(goalRows($this->user))->toHaveCount(2)->and(goalRows($this->user)[1]->base_kcal)->toBe(2600);

    // what Nutrition\Goals reads: yesterday by the old row, today by the new one
    $goals = UserScope::actingAs($this->user, fn () => new Goals(Context::for($this->user)));
    expect($goals->rowOn('2026-06-16')->adjustment_kcal)->toBe(-200)
        ->and($goals->rowOn(F::TODAY)->adjustment_kcal)->toBe(0)
        ->and($goals->rowOn(F::TODAY)->base_kcal)->toBe(2600);
});

it('writes no new row when nothing differs from the goal in force', function () {
    NutritionGoal::factory()->for($this->user)->create(['valid_from' => '2026-01-01', 'base_kcal' => 2500, 'adjustment_kcal' => -200, 'held_until' => '2026-03-01']);

    $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2500, 'adjustment_kcal' => -200, 'macro_mode' => 'g_per_kg',
        'protein_g_per_kg' => 1.7, 'fat_g_per_kg' => 0.9, 'training_credit' => 'same_day'])->assertOk()->assertJsonPath('goal.valid_from', '2026-01-01');

    expect(goalRows($this->user))->toHaveCount(1);
});

it('sets the macro goal as shares that sum to 100, and clears it', function () {
    goalProfile($this->user);
    $this->actingAs($this->user);
    $out = $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400, 'macro_mode' => 'percent', 'protein_pct' => 25, 'fat_pct' => 30, 'carb_pct' => 45])->assertOk()->json();
    expect($out['goal'])->toMatchArray(['macro_mode' => 'percent', 'protein_pct' => 25, 'fat_pct' => 30, 'carb_pct' => 45])
        ->and($out['day']['macros'])->toMatchArray(['protein_g' => 150, 'fat_g' => 80, 'carb_g' => 270, 'reason' => null]);

    $this->putJson('/api/v1/profile/nutrition-goal', ['protein_pct' => null, 'fat_pct' => null, 'carb_pct' => null])->assertOk()
        ->assertJsonPath('goal.protein_pct', null)->assertJsonPath('day.macros.reason', 'no_macro_goal')->assertJsonPath('day.macros.protein_g', null);
    // back to grams per kilogram: nothing set there yet, so still no macro goal
    $this->putJson('/api/v1/profile/nutrition-goal', ['macro_mode' => 'g_per_kg'])->assertOk()->assertJsonPath('day.macros.reason', 'no_macro_goal');
});

it('refuses what the columns and their check constraints would refuse', function (array $body, string $field, string ...$codes) {
    NutritionGoal::factory()->for($this->user)->create(['valid_from' => '2026-01-01', 'base_kcal' => 2500, 'protein_g_per_kg' => 1.8, 'fat_g_per_kg' => 1.0]);
    $before = goalRows($this->user)[0]->getAttributes();

    $errors = $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', $body)->assertStatus(422)->assertJsonPath('code', 'invalid')->json('errors');

    expect($errors[$field] ?? null)->toBe($codes)
        ->and(goalRows($this->user))->toHaveCount(1)
        ->and(goalRows($this->user)[0]->getAttributes())->toBe($before);
})->with([
    'a base under the range' => [['base_kcal' => 799], 'base_kcal', 'between'],
    'a base over the range' => [['base_kcal' => 8001], 'base_kcal', 'between'],
    'a base past the column' => [['base_kcal' => 3000000000], 'base_kcal', 'between'],
    'a base with decimals' => [['base_kcal' => 2400.5], 'base_kcal', 'integer'],
    'a base that is not a number' => [['base_kcal' => 'oko 2400'], 'base_kcal', 'integer', 'between'],
    'an adjustment cleared' => [['adjustment_kcal' => null], 'adjustment_kcal', 'integer'],
    'an adjustment under the range' => [['adjustment_kcal' => -2001], 'adjustment_kcal', 'between'],
    'an adjustment over the range' => [['adjustment_kcal' => 2001], 'adjustment_kcal', 'between'],
    'a macro mode the column refuses' => [['macro_mode' => 'keto'], 'macro_mode', 'in'],
    'a macro mode cleared' => [['macro_mode' => null], 'macro_mode', 'string', 'in'],
    'a training credit the column refuses' => [['training_credit' => 'double'], 'training_credit', 'in'],
    'a training credit cleared' => [['training_credit' => null], 'training_credit', 'string', 'in'],
    'protein per kilogram at zero' => [['protein_g_per_kg' => 0], 'protein_g_per_kg', 'between'],
    'fat per kilogram over the range' => [['fat_g_per_kg' => 5.1], 'fat_g_per_kg', 'between'],
    'one of the two per-kilogram goals cleared' => [['fat_g_per_kg' => null], 'fat_g_per_kg', 'required'],
    'a share over 100' => [['macro_mode' => 'percent', 'protein_pct' => 101, 'fat_pct' => 0, 'carb_pct' => 0], 'protein_pct', 'between'],
    'a negative share' => [['macro_mode' => 'percent', 'protein_pct' => -1, 'fat_pct' => 50, 'carb_pct' => 51], 'protein_pct', 'between'],
    'a share sent as true' => [['macro_mode' => 'percent', 'protein_pct' => true, 'fat_pct' => 30, 'carb_pct' => 69], 'protein_pct', 'integer'],
    'a base sent as true' => [['base_kcal' => true], 'base_kcal', 'integer'],
    'a share with decimals' => [['macro_mode' => 'percent', 'protein_pct' => 25.5, 'fat_pct' => 30, 'carb_pct' => 44.5], 'protein_pct', 'integer'],
    'shares that sum to 99' => [['macro_mode' => 'percent', 'protein_pct' => 25, 'fat_pct' => 30, 'carb_pct' => 44], 'carb_pct', 'shares_not_100'],
    'shares that sum to 101' => [['macro_mode' => 'percent', 'protein_pct' => 25, 'fat_pct' => 30, 'carb_pct' => 46], 'carb_pct', 'shares_not_100'],
    'two of the three shares' => [['macro_mode' => 'percent', 'protein_pct' => 25, 'fat_pct' => 30], 'carb_pct', 'required'],
    'an end date that does not exist' => [['held_until' => '2026-09-31'], 'held_until', 'date_format'],
    'an end date before today' => [['held_until' => '2026-06-16'], 'held_until', 'after_or_equal'],
]);

it('takes the edges of every range', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 800, 'adjustment_kcal' => -2000, 'protein_g_per_kg' => 0.1, 'fat_g_per_kg' => 5, 'held_until' => F::TODAY])->assertOk();
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 8000, 'adjustment_kcal' => 2000, 'macro_mode' => 'percent', 'protein_pct' => 0, 'fat_pct' => 0, 'carb_pct' => 100,
        'training_credit' => 'none'])->assertOk()->assertJsonPath('goal.carb_pct', 100);
});

it('dates the row and reads "today" for the end date in the user\'s time zone', function () {
    // 22:30 UTC on the 17th is already the 18th in Belgrade, and still the 17th in Los Angeles
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC'));
    $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400, 'held_until' => '2026-06-17'])->assertStatus(422);
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400, 'held_until' => '2026-06-18'])->assertOk()->assertJsonPath('goal.valid_from', '2026-06-18');

    $west = F::user(['timezone' => 'America/Los_Angeles']);
    $this->actingAs($west)->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400, 'held_until' => '2026-06-17'])->assertOk()
        ->assertJsonPath('goal.valid_from', '2026-06-17');
});

it('refuses a stale updated_at with 409 and the goal as it is now, writing nothing', function () {
    NutritionGoal::factory()->for($this->user)->create(['valid_from' => '2026-01-01', 'base_kcal' => 2500]);
    $this->actingAs($this->user);
    $seen = $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->json('goal.updated_at');
    $this->travel(5)->seconds();
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2600, 'updated_at' => $seen])->assertOk()->assertJsonPath('goal.valid_from', F::TODAY);

    // another device still holds the older goal's stamp
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2000, 'updated_at' => $seen])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.goal.base_kcal', 2600)->assertJsonPath('current.goal.valid_from', F::TODAY);
    expect(goalRows($this->user)[1]->base_kcal)->toBe(2600);

    // without updated_at the fields merge unchecked
    $this->putJson('/api/v1/profile/nutrition-goal', ['adjustment_kcal' => -100])->assertOk()->assertJsonPath('goal.base_kcal', 2600);
});

it('answers 409 instead of a second row for the day when another save made today\'s row first', function () {
    $this->actingAs($this->user);
    // the other save lands right after this one looked for today's row and found none
    $raced = false;
    DB::listen(function ($query) use (&$raced) {
        if (! $raced && str_contains($query->sql, 'for update')) {
            $raced = true;
            DB::table('nutrition_goals')->insert(['user_id' => $this->user->id, 'valid_from' => F::TODAY, 'base_kcal' => 2100,
                'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2900])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.goal.base_kcal', 2100);

    // the stand-in for the other save rode in this request's transaction and went with its
    // rollback (a real one is committed by its own connection): the loser wrote nothing
    expect($raced)->toBeTrue()->and(goalRows($this->user))->toBe([]);
});

it('reads and writes only the caller\'s own goal', function () {
    NutritionGoal::factory()->for($this->user)->create(['valid_from' => '2026-01-01', 'base_kcal' => 2500]);
    goalProfile($this->user);
    $before = goalRows($this->user)[0]->getAttributes();
    $other = F::user();

    $out = $this->actingAs($other)->getJson('/api/v1/profile/nutrition-goal')->assertOk()->json();
    expect($out['goal'])->toBeNull()->and($out['estimate']['kcal'])->toBeNull();

    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 1900, 'user_id' => $this->user->id, 'id' => goalRows($this->user)[0]->id, 'valid_from' => '2026-01-01'])
        ->assertOk()->assertJsonPath('goal.valid_from', F::TODAY);

    expect(goalRows($this->user))->toHaveCount(1)
        ->and(goalRows($this->user)[0]->getAttributes())->toBe($before)
        ->and(goalRows($other))->toHaveCount(1)
        ->and(goalRows($other)[0]->user_id)->toBe($other->id)->and(goalRows($other)[0]->base_kcal)->toBe(1900);
});

it('needs a signed-in user', function () {
    $this->getJson('/api/v1/profile/nutrition-goal')->assertUnauthorized();
    $this->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2400])->assertUnauthorized();
});

it('gives the diary the goal that was written', function () {
    goalProfile($this->user);
    $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', ['base_kcal' => 2500, 'adjustment_kcal' => -300, 'protein_g_per_kg' => 2, 'fat_g_per_kg' => 1])->assertOk();

    $goal = $this->getJson('/api/v1/nutrition/diary/'.F::TODAY)->assertOk()->json('goal');
    expect($goal['kcal'])->toBe(2200)
        ->and($goal['base']['source'])->toBe('athlete')
        ->and($goal['goal_row']['valid_from'])->toBe(F::TODAY)
        ->and($goal['caveats'])->not->toContain('no_goal_row');
});
