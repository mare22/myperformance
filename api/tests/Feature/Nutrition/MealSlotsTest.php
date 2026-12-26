<?php

use App\Domain\Nutrition\MealShape;
use App\Models\Enums\MealSlot;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanCooking;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The four slots of a day. Their order is the day's (breakfast, lunch, snack, dinner), which the
| alphabet does not give: every list below would put dinner before lunch if it sorted the words.
| And the words the slots had before are still read, on every input that carries a slot, because a
| meal may wait in a phone's outbox with one of them; no answer and no row ever has them.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
    F::goal($this->user);
});

dataset('old words', [
    'breakfast' => ['dorucak', 'breakfast'],
    'lunch' => ['rucak', 'lunch'],
    'snack' => ['uzina', 'snack'],
    'dinner' => ['vecera', 'dinner'],
]);

/** The answer has none of the old words as a value (synthetic names here never contain one). */
function expectNoOldSlot(string $json): void
{
    expect($json)->not->toMatch('/dorucak|rucak|uzina|vecera/');
}

it('keeps the day\'s order in the one list and the enum', function () {
    expect(MealShape::SLOTS)->toBe(['breakfast', 'lunch', 'snack', 'dinner'])
        ->and(MealSlot::values())->toBe(MealShape::SLOTS);
});

it('lists a day\'s planned meals in the day\'s order, dinner last, on the plan, the cooking and the shopping list', function () {
    $plan = MealPlan::factory()->for($this->user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $pot = MealPlanCooking::factory()->for($plan)->create(['key' => 'pot', 'name' => 'Pot', 'local_date' => '2026-06-17', 'servings' => 4.0, 'fridge_days' => 3,
        'recipe_id' => null]);
    // written in an order that is neither the day's nor the alphabet's; two lunches, the second first
    foreach ([['dinner', 1], ['lunch', 2], ['breakfast', 1], ['snack', 1], ['lunch', 1]] as [$slot, $n]) {
        MealPlanEntry::factory()->for($plan)->create(['local_date' => '2026-06-17', 'slot' => $slot, 'n' => $n, 'entry_key' => MealPlanEntry::keyFor('2026-06-17', $slot, $n),
            'title' => "{$slot} {$n}", 'source_kind' => 'cook', 'meal_plan_cooking_id' => $pot->id]);
        F::food($this->user, "Synthetic {$slot} {$n}", 100.0, 1.0, 1.0, 1.0);
    }
    $order = ['breakfast 1', 'lunch 1', 'lunch 2', 'snack 1', 'dinner 1'];

    expect(UserScope::actingAs($this->user, fn () => $plan->entries()->get()->pluck('title')->all()))->toBe($order);

    $week = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan?week=2026-06-15')->assertOk()->json();
    $day = collect($week['days'])->firstWhere('date', '2026-06-17');
    expect($week['slots'])->toBe(['breakfast', 'lunch', 'snack', 'dinner'])
        ->and(array_column($day['entries'], 'title'))->toBe($order)
        ->and(array_column($week['cookings'][0]['portions'], 'slot'))->toBe(['breakfast', 'lunch', 'lunch', 'snack', 'dinner']);

    // the shopping list is written in the order the meals are eaten
    MealPlanEntry::forUser($this->user)->get()->each(fn (MealPlanEntry $e) => $e->update([
        'source_kind' => 'free', 'meal_plan_cooking_id' => null, 'sentence' => "100 g synthetic {$e->title}"]));
    UserScope::actingAs($this->user, fn () => $pot->delete());
    $this->postJson('/api/v1/nutrition/shopping/regenerate', ['week' => '2026-06-15'])->assertSuccessful();
    $names = collect($this->getJson('/api/v1/nutrition/shopping?week=2026-06-15')->assertOk()->json('groups'))->flatMap(fn ($g) => array_column($g['items'], 'name'))->all();
    expect($names)->toBe(array_map(fn (string $t) => "Synthetic {$t}", $order));
});

it('logs a meal that waited offline with an old word, POST /meals', function (string $old, string $slot) {
    $body = ['client_id' => 'offline-meal-1', 'kind' => 'sentence', 'sentence' => 'two synthetic sandwiches', 'date' => '2026-06-16', 'slot' => $old];
    $made = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', $body)->assertCreated()->assertJsonPath('meal.slot', $slot);
    $again = $this->postJson('/api/v1/nutrition/meals', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('meal.slot', $slot);

    expect(Meal::forUser($this->user)->sole()->slot)->toBe(MealSlot::from($slot));
    expectNoOldSlot($made->getContent().$again->getContent());
})->with('old words');

it('moves a meal to a slot named with an old word, PATCH /meals/{id}', function (string $old, string $slot) {
    $meal = F::meal($this->user, F::TODAY, null, 400.0);
    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => $old])->assertOk()->assertJsonPath('meal.slot', $slot);

    expect(Meal::forUser($this->user)->sole()->slot)->toBe(MealSlot::from($slot));
    expectNoOldSlot($res->getContent());
})->with('old words');

it('copies from a slot and into a slot named with an old word, POST /meals/copy-slot', function (string $old, string $slot) {
    F::meal($this->user, '2026-06-16', $slot, 400.0);
    $url = '/api/v1/nutrition/meals/copy-slot';

    $this->actingAs($this->user)->postJson($url, ['client_id' => 'offline-copy-1', 'from_date' => '2026-06-16', 'from_slot' => $old])->assertCreated();
    expect(Meal::forUser($this->user)->where('local_date', F::TODAY)->sole()->slot)->toBe(MealSlot::from($slot));

    $res = $this->postJson($url, ['client_id' => 'offline-copy-2', 'from_date' => '2026-06-16', 'from_slot' => $slot, 'to_date' => '2026-06-15', 'to_slot' => $old])->assertCreated();
    expect(Meal::forUser($this->user)->where('local_date', '2026-06-15')->sole()->slot)->toBe(MealSlot::from($slot));
    expectNoOldSlot($res->getContent());
})->with('old words');

it('plans a meal into a slot named with an old word, POST /plan/entries', function (string $old, string $slot) {
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/entries', ['date' => '2026-06-18', 'slot' => $old, 'sentence' => 'synthetic soup'])->assertCreated();

    $entry = MealPlanEntry::forUser($this->user)->sole();
    expect($entry->slot)->toBe(MealSlot::from($slot))->and($entry->entry_key)->toBe("2026-06-18:{$slot}:1");
    expectNoOldSlot($res->getContent());
})->with('old words');

it('reads an old word in the food search and the suggestions, GET /foods/search and /foods/suggestions', function (string $old, string $slot) {
    $recipe = F::recipe($this->user);
    F::meal($this->user, '2026-06-16', $slot, 400.0, attributes: ['recipe_id' => $recipe->id]);
    $food = F::food($this->user, 'Synthetic oats', 380.0, 13.0, 60.0, 7.0);
    UserScope::actingAs($this->user, fn () => Meal::query()->sole()->items()->update(['food_id' => $food->id]));

    foreach (["foods/search?q=synthetic&slot={$old}" => "foods/search?q=synthetic&slot={$slot}", "foods/suggestions?slot={$old}" => "foods/suggestions?slot={$slot}"] as $with => $as) {
        $res = $this->actingAs($this->user)->getJson("/api/v1/nutrition/{$with}")->assertOk();
        expect($res->json())->toBe($this->getJson("/api/v1/nutrition/{$as}")->json());
        expectNoOldSlot($res->getContent());
    }
    // the slot is really used: what was eaten in it is suggested for it, and not for another
    $other = $slot === 'lunch' ? 'vecera' : 'rucak';
    $this->getJson("/api/v1/nutrition/foods/suggestions?slot={$old}")->assertJsonPath('slot', $slot)->assertJsonCount(1, 'recent')->assertJsonCount(1, 'recipes');
    $this->getJson("/api/v1/nutrition/foods/suggestions?slot={$other}")->assertJsonCount(0, 'recent')->assertJsonCount(0, 'recipes');
})->with('old words');

it('stores the coach\'s proposal with the new word when the model says an old one', function (string $old, string $slot) {
    $plan = MealPlan::factory()->for($this->user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $from = $slot === 'lunch' ? 'dinner' : 'lunch';
    $entry = MealPlanEntry::factory()->for($plan)->create(['local_date' => '2026-06-18', 'slot' => $from, 'n' => 1, 'entry_key' => MealPlanEntry::keyFor('2026-06-18', $from, 1)]);
    $token = McpFixture::token($this->user);

    $out = McpFixture::read($token, 'propose_meal_plan_change', ['summary' => 'More protein.', 'why' => 'It is 30 g short.', 'changes' => [
        ['op' => 'add', 'date' => '2026-06-19', 'slot' => $old, 'sentence' => 'three synthetic eggs'],
        ['op' => 'change', 'entry_id' => $entry->id, 'slot' => $old],
    ]]);
    $row = PlanProposal::query()->forUser($this->user)->findOrFail($out['proposal_id']);
    expect($row->payload['changes'][0]['after']['slot'])->toBe($slot)
        ->and($row->payload['changes'][1]['after']['slot'])->toBe($slot)
        ->and($row->payload['changes'][1]['before']['slot'])->toBe($from);
    expectNoOldSlot(json_encode($row->payload).json_encode($out));

    $this->flushHeaders();
    $this->actingAs($this->user)->postJson("/api/v1/ai/proposals/{$row->id}/accept")->assertOk();
    expect(MealPlanEntry::forUser($this->user)->orderBy('local_date')->get()->map(fn ($e) => $e->slot->value)->all())->toBe([$slot, $slot]);
})->with('old words');

it('still refuses a word that is no slot, everywhere', function () {
    $meal = F::meal($this->user, F::TODAY, 'lunch', 400.0);
    $this->actingAs($this->user);

    $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'sentence' => 'x', 'slot' => 'brunch'])->assertStatus(422);
    $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'sentence' => 'x', 'slot' => ['rucak']])->assertStatus(422);
    $this->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => 'brunch'])->assertStatus(422);
    $this->postJson('/api/v1/nutrition/meals/copy-slot', ['from_date' => F::TODAY, 'from_slot' => 'brunch', 'to_date' => '2026-06-18'])->assertStatus(422);
    $this->postJson('/api/v1/nutrition/plan/entries', ['date' => '2026-06-18', 'slot' => 'brunch', 'sentence' => 'x'])->assertStatus(422);
    $this->getJson('/api/v1/nutrition/foods/suggestions?slot=brunch')->assertOk()->assertJsonPath('slot', null);
    expect(Meal::forUser($this->user)->sole()->slot)->toBe(MealSlot::Lunch);
});
