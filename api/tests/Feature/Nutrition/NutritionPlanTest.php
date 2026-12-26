<?php

use App\Domain\Nutrition\Writes\PlanWrites;
use App\Domain\Training\Payloads\Context;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanCooking;
use App\Models\MealPlanEntry;
use App\Models\MealPlanStaple;
use App\Models\MealPlanWish;
use App\Models\ShoppingListItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The meal plan, the wish list and the shopping list: GET /plan?week=, /plan/entries, /plan/wishes,
| /shopping. A week without a plan is the plain food log, never an error; what was logged into a
| slot shows under the planned meal by itself; statuses are counts, never a percentage; cookings
| allocate portions and warn about the fridge; the shopping list sums the plan per food and keeps
| checks and manual lines across a regenerate. Another user's ids are 404s.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
    F::goal($this->user);
    $this->rice = F::food($this->user, 'Pirinač', 130.0, 2.7, 28.0, 0.3);
    $this->egg = F::food($this->user, 'Jaje', 143.0, 12.6, 0.7, 9.5);
    F::portion($this->egg, 'kom', 60.0);
});

/** The week of 15-21 June: a pot of porridge, a dish in words, eating out, a staple. */
function planWeek(User $user): array
{
    $recipe = F::recipe($user, cookedG: 1200.0);
    $plan = MealPlan::factory()->for($user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21', 'days' => ['2026-06-17' => 'office']]);
    $pot = MealPlanCooking::factory()->for($plan)->create(['key' => 'pot', 'name' => 'Porridge pot', 'local_date' => '2026-06-15',
        'servings' => 4.0, 'fridge_days' => 2, 'recipe_id' => $recipe->id]);
    $staple = MealPlanStaple::factory()->for($plan)->create(['key' => 'S1', 'name' => 'Eggs', 'sentence' => '120 g jaje', 'kcal' => 170]);
    $entry = fn (string $date, string $slot, array $a) => MealPlanEntry::factory()->for($plan)->create($a + [
        'local_date' => $date, 'slot' => $slot, 'n' => 1, 'entry_key' => MealPlanEntry::keyFor($date, $slot, 1), 'servings' => 1.0, 'kcal' => null,
    ]);
    $e = [
        'mon' => $entry('2026-06-15', 'breakfast', ['title' => 'Porridge', 'source_kind' => 'cook', 'meal_plan_cooking_id' => $pot->id]),
        'tue' => $entry('2026-06-16', 'breakfast', ['title' => 'Porridge', 'source_kind' => 'cook', 'meal_plan_cooking_id' => $pot->id]),
        'thu' => $entry('2026-06-18', 'breakfast', ['title' => 'Porridge', 'source_kind' => 'cook', 'meal_plan_cooking_id' => $pot->id]),
        'fri' => $entry('2026-06-19', 'breakfast', ['title' => 'Porridge', 'source_kind' => 'cook', 'meal_plan_cooking_id' => $pot->id, 'frozen' => true]),
        'rice' => $entry('2026-06-17', 'lunch', ['title' => '200 g pirinač', 'source_kind' => 'free', 'sentence' => '200 g pirinač']),
        'out' => $entry('2026-06-16', 'dinner', ['title' => 'Restaurant', 'source_kind' => 'out', 'kcal_min' => 700, 'kcal_max' => 900]),
        'skip' => $entry('2026-06-15', 'dinner', ['title' => '100 g pirinač', 'source_kind' => 'free', 'sentence' => '100 g pirinač', 'skipped_at' => now()]),
        'eggs' => $entry('2026-06-17', 'snack', ['title' => 'Eggs', 'source_kind' => 'staple', 'meal_plan_staple_id' => $staple->id]),
    ];

    return [$plan, $recipe, $pot, $e];
}

it('answers a week without a plan with the plain food log, never an error', function () {
    F::meal($this->user, '2026-06-16', 'lunch', 640.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan?week=2026-06-19')->assertOk()->json();

    expect($res)->toMatchArray(['has_plan' => false, 'plan' => null, 'week_start' => '2026-06-15', 'week_end' => '2026-06-21',
        'prev_week' => '2026-06-08', 'next_week' => '2026-06-22', 'is_current_week' => true])
        ->and($res['days'])->toHaveCount(7)
        ->and($res['days'][1]['eaten_kcal'])->toBe(640)
        ->and($res['days'][1]['entries'])->toBe([])
        ->and(collect($res['days'][1]['slots'])->firstWhere('slot', 'lunch')['eaten']['kcal'])->toBe(640)
        ->and($res['days'][3]['goal_kcal'])->toBeNull() // a day ahead has no goal yet
        ->and($res['days'][3]['base_kcal'])->toBe(2400)
        ->and($res['counts'])->toBe(['eaten' => 0, 'swapped' => 0, 'skipped' => 0, 'open' => 0, 'unlogged' => 0])
        ->and($res['caveats'])->toContain('no_plan');

    // any week, however far
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan?week=2031-01-01')->assertOk()->assertJsonPath('has_plan', false);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan?week=nonsense')->assertOk()->assertJsonPath('week_start', '2026-06-15');
});

it('puts what was logged in a slot under the planned meal and counts statuses without a percentage', function () {
    [$plan, , $pot, $e] = planWeek($this->user);
    F::meal($this->user, '2026-06-15', 'breakfast', 450.0); // not linked: something else, on a day that is over
    F::meal($this->user, '2026-06-16', 'breakfast', 635.0, 24.5, 87.0, 17.8, ['meal_plan_entry_id' => $e['tue']->id, 'plan_match' => true]);
    F::meal($this->user, F::TODAY, 'lunch', 300.0, 6.0, 60.0, 1.0);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan')->assertOk()->json();
    $entries = collect($res['days'])->flatMap(fn ($d) => $d['entries'])->keyBy('id');

    expect($res['has_plan'])->toBeTrue()
        ->and($res['counts'])->toBe(['eaten' => 1, 'swapped' => 1, 'skipped' => 1, 'open' => 4, 'unlogged' => 1])
        ->and($entries[$e['mon']->id])->toMatchArray(['status' => 'swapped', 'inferred' => true])
        ->and($entries[$e['tue']->id]['status'])->toBe('eaten')
        ->and($entries[$e['out']->id])->toMatchArray(['status' => 'unlogged', 'kcal_range' => [700, 900]])
        ->and($entries[$e['skip']->id]['status'])->toBe('skipped')
        ->and($entries[$e['rice']->id])->toMatchArray(['status' => 'open', 'kcal' => 260, 'macros_basis' => 'pantry'])
        ->and($entries[$e['tue']->id])->toMatchArray(['kcal' => 635, 'macros_basis' => 'recipe'])
        ->and($entries[$e['tue']->id]['portion'])->toEqual(['n' => 2, 'of' => 4])
        ->and($entries[$e['eggs']->id]['kcal'])->toBe(172) // the pantry's number beats the staple's 170
        ->and($res['caveats'])->toContain('unlogged_is_not_missed', 'swap_inferred');

    $today = collect($res['days'])->firstWhere('date', F::TODAY);
    $lunch = collect($today['slots'])->firstWhere('slot', 'lunch');
    expect($lunch['planned']['kcal'])->toBe(260)
        ->and($lunch['eaten']['kcal'])->toBe(300)
        ->and($lunch['delta']['kcal'])->toBe(40)
        ->and($today['context'])->toBe('office')
        ->and($today['next_entry'])->toBe($e['rice']->id); // an unlinked lunch today may still be followed by the planned one

    $cook = $res['cookings'][0];
    expect($cook)->toMatchArray(['name' => 'Porridge pot', 'servings' => 4, 'allocated' => 4, 'unallocated' => 0, 'fridge_until' => '2026-06-17'])
        ->and(collect($cook['warnings'])->pluck('code')->all())->toBe(['past_fridge_days']) // Thursday's portion is not frozen
        ->and($cook['warnings'][0]['entry_id'])->toBe($e['thu']->id)
        ->and($cook['recipe']['name'])->toBe('Synthetic porridge');

    // the out-of-week day context and a percentage are nowhere
    expect(json_encode($res))->not->toContain('percent_done')->not->toContain('adherence');
});

it('says where a week from a plan file came from, as provenance only', function () {
    [$plan] = planWeek($this->user);
    $plan->update(['source_md' => "# Synthetic\n"]);

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan')->assertOk()->json();

    expect($res['plan']['source'])->toBe('file');
});

it('adds a recipe or a dish in words to a day and slot, makes the week\'s plan, and never rewrites a day that is over', function () {
    $recipe = F::recipe($this->user);

    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', [
        'client_id' => 'entry-00000001', 'date' => '2026-06-18', 'slot' => 'dinner', 'recipe_id' => $recipe->id, 'servings' => 2,
    ])->assertCreated()->json();
    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', [
        'client_id' => 'entry-00000001', 'date' => '2026-06-18', 'slot' => 'dinner', 'recipe_id' => $recipe->id,
    ])->assertOk()->json();

    $entry = MealPlanEntry::query()->sole();
    expect($res['week']['has_plan'])->toBeTrue()
        ->and($again['entry_id'])->toBe($entry->id)
        ->and($entry->entry_key)->toBe('2026-06-18:dinner:1')
        ->and($entry->source_kind->value)->toBe('recipe')
        ->and(MealPlan::query()->sole()->week_start->format('Y-m-d'))->toBe('2026-06-15');

    $second = $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', ['date' => '2026-06-18', 'slot' => 'dinner', 'sentence' => 'salata'])->assertCreated()->json('entry_id');
    expect(MealPlanEntry::query()->find($second)->entry_key)->toBe('2026-06-18:dinner:2');

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', ['date' => '2026-06-16', 'slot' => 'lunch', 'sentence' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.date', ['day_is_over']);
    PlanWrites::updateEntry(Context::for($this->user), $entry, ['servings' => 3]);
    expect($entry->fresh()->servings)->toEqual(3.0);
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/plan/entries/{$entry->id}")->assertOk();
    expect(MealPlanEntry::query()->count())->toBe(1);
});

it('costs wishes on read: a recipe, a name that is exactly a recipe, a sentence the pantry reads, or says why not', function () {
    $recipe = F::recipe($this->user);
    $post = fn (array $b) => $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', $b)->assertCreated()->json('wish');

    $a = $post(['client_id' => 'wish-000000001', 'recipe_id' => $recipe->id, 'servings' => 2]);
    $b = $post(['text' => 'SYNTHETIC PORRIDGE']);
    $c = $post(['text' => '120 g jaje i 200 g pirinač']);
    $d = $post(['text' => '3 jaja']);

    expect($a)->toMatchArray(['kcal' => 1270, 'basis' => 'recipe', 'servings' => 2])
        ->and($b['recipe']['id'])->toBe($recipe->id)
        ->and($c)->toMatchArray(['kcal' => 432, 'basis' => 'pantry', 'unresolved' => []])
        ->and($d['kcal'])->toBeNull()
        ->and($d['unresolved'][0])->toMatchArray(['line' => '3 jaja', 'reason' => 'no_food']);

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', ['client_id' => 'wish-000000001', 'recipe_id' => $recipe->id])->assertOk();
    expect($this->actingAs($this->user)->getJson('/api/v1/nutrition/plan')->assertOk()->json('wishes'))->toHaveCount(4);

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/plan/wishes/{$d['id']}")->assertOk();
    expect(MealPlanWish::query()->count())->toBe(3);
});

it('sums the week\'s shopping per food in grams and portions, and keeps checks and own lines on regenerate', function () {
    [$plan, $recipe, $pot, $e] = planWeek($this->user);

    $list = $this->actingAs($this->user)->getJson('/api/v1/nutrition/shopping?week=2026-06-17')->assertOk()->json();
    $items = collect($list['groups'])->flatMap(fn ($g) => $g['items'])->keyBy('name');

    expect($list)->toMatchArray(['has_plan' => true, 'generated' => true, 'stale' => false])
        ->and($items['Synthetic oats'])->toMatchArray(['grams' => 500.0, 'for' => ['Porridge pot']])
        ->and($items['Pirinač'])->toMatchArray(['grams' => 300.0])
        ->and($items['Jaje']['portions'])->toMatchArray(['unit' => 'kom', 'count' => 2.0])
        ->and(collect($list['groups'])->pluck('kind')->all())->toContain('cook', 'staple', 'free');

    $oats = $items['Synthetic oats'];
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/shopping/items/{$oats['id']}", ['checked' => true])->assertOk()->assertJsonPath('item.checked', true);
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/shopping/items/{$oats['id']}", ['name' => 'x'])->assertStatus(422)->assertJsonPath('errors.name', ['plan_line']);
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/shopping/items/{$oats['id']}")->assertStatus(422);
    $mine = $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['client_id' => 'shop-000000001', 'week' => '2026-06-17', 'name' => 'Kafa'])
        ->assertCreated()->json('item');
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['client_id' => 'shop-000000001', 'week' => '2026-06-17', 'name' => 'Kafa'])->assertOk();

    // the plan changes: twice the porridge
    $pot->update(['servings' => 8.0]);
    $stale = $this->actingAs($this->user)->getJson('/api/v1/nutrition/shopping?week=2026-06-17')->json();
    expect($stale['stale'])->toBeTrue();

    $fresh = $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/regenerate', ['week' => '2026-06-17'])->assertOk()->json('list');
    $items = collect($fresh['groups'])->flatMap(fn ($g) => $g['items'])->keyBy('name');
    expect($fresh['stale'])->toBeFalse()
        ->and($items['Synthetic oats'])->toMatchArray(['grams' => 1000.0, 'checked' => true, 'id' => $oats['id']])
        ->and($items['Kafa'])->toMatchArray(['id' => $mine['id'], 'source' => 'manual'])
        ->and(ShoppingListItem::query()->where('source', 'manual')->count())->toBe(1)
        ->and($fresh['counts'])->toMatchArray(['checked' => 1]);
});

it('gives another user nothing: their entries, wishes and shopping lines are 404s', function () {
    $other = F::user();
    [$plan, $theirRecipe, , $e] = planWeek($other);
    $wish = MealPlanWish::factory()->for($other)->create(['text' => 'their wish', 'client_id' => 'their-wish-0001']);
    $line = ShoppingListItem::factory()->for($other)->create(['name' => 'their line', 'source' => 'manual', 'client_id' => 'their-line-0001']);
    $theirFood = F::food($other, 'Njihov sir', 300.0, 20.0, 2.0, 24.0);
    $theirMeal = F::meal($other, '2026-06-15', 'lunch', 400.0, attributes: ['client_id' => 'their-meal-0001']);

    // their recipe or food named in a write of mine is not found, and nothing is written
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', ['date' => '2026-06-18', 'slot' => 'lunch', 'recipe_id' => $theirRecipe->id])
        ->assertStatus(422)->assertJsonPath('errors.recipe_id', ['not_found']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', ['recipe_id' => $theirRecipe->id])
        ->assertStatus(422)->assertJsonPath('errors.recipe_id', ['not_found']);
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/recipes/{$theirRecipe->id}/wish")->assertNotFound();
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['name' => 'Sir', 'food_id' => $theirFood->id])
        ->assertStatus(422)->assertJsonPath('errors.food_id', ['not_found']);
    expect(MealPlanEntry::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(MealPlanWish::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(ShoppingListItem::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count())->toBe(0);

    // their client_id is no key of mine: the same key makes a new row of my own, never answers theirs
    $mineWish = $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', ['client_id' => 'their-wish-0001', 'text' => 'my wish'])
        ->assertCreated()->assertJsonPath('replayed', false)->json('wish');
    $mineLine = $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['client_id' => 'their-line-0001', 'name' => 'my line'])
        ->assertCreated()->assertJsonPath('replayed', false)->json('item');
    $mineMeal = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['client_id' => 'their-meal-0001', 'kind' => 'quick', 'kcal' => 250, 'slot' => 'snack', 'date' => '2026-06-15'])
        ->assertCreated()->assertJsonPath('replayed', false)->json('meal');
    expect($mineWish['id'])->not->toBe($wish->id)->and($mineWish['text'])->toBe('my wish')
        ->and($mineLine['id'])->not->toBe($line->id)->and($mineLine['name'])->toBe('my line')
        ->and($mineMeal['id'])->not->toBe($theirMeal->id)
        ->and(MealPlanWish::query()->withoutGlobalScopes()->find($wish->id)->text)->toBe('their wish')
        ->and(Meal::query()->withoutGlobalScopes()->where('user_id', $other->id)->count())->toBe(1);
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/plan/wishes/{$mineWish['id']}")->assertOk();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/shopping/items/{$mineLine['id']}")->assertOk();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/meals/{$mineMeal['id']}")->assertOk();

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/plan/entries/{$e['thu']->id}")->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/plan/wishes/{$wish->id}")->assertNotFound();
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/shopping/items/{$line->id}", ['checked' => true])->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/shopping/items/{$line->id}")->assertNotFound();

    $mine = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan')->assertOk()->json();
    expect($mine['has_plan'])->toBeFalse()
        ->and($mine['wishes'])->toBe([])
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/shopping')->json('groups'))->toBe([])
        ->and(MealPlanEntry::query()->withoutGlobalScopes()->find($e['thu']->id)->servings)->toEqual(1.0)
        ->and(ShoppingListItem::query()->withoutGlobalScopes()->find($line->id)->checked_at)->toBeNull()
        ->and(Meal::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count())->toBe(0);
});
