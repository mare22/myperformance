<?php

use App\Models\Meal;
use App\Models\MealItem;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Writes to the food diary: POST /meals (food, quick, recipe, sentence), PATCH/DELETE /meals/{id},
| copies, PATCH/DELETE /meal-items/{id}. client_id makes a create idempotent, an edit merges field
| by field and a stale `updated_at` is a 409, numbers once logged are frozen, and another user's
| ids are 404s that change nothing.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
    F::goal($this->user);
    $this->oats = F::food($this->user, 'Ovsene pahuljice', 380.0, 13.0, 60.0, 7.0);
    $this->egg = F::food($this->user, 'Jaje', 143.0, 12.6, 0.7, 9.5);
    F::portion($this->egg, 'kom', 60.0);
});

it('adds a food in grams or in a portion and freezes its numbers', function () {
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'food', 'client_id' => 'cid-oats-0001', 'slot' => 'breakfast', 'food_id' => $this->oats->id, 'amount' => '60,5', 'unit' => 'g',
    ])->assertCreated()->json();

    expect($res['meal'])->toMatchArray(['kind' => 'food', 'slot' => 'breakfast', 'status' => 'parsed', 'local_date' => F::TODAY, 'client_id' => 'cid-oats-0001'])
        ->and($res['meal']['items'][0])->toMatchArray(['food_id' => $this->oats->id, 'amount' => 60.5, 'unit' => 'g', 'grams' => 60.5, 'kcal' => 229.9, 'protein_g' => 7.9])
        ->and($res['day']['energy']['food_kcal'])->toEqual(229.9)
        ->and(collect($res['day']['slots'])->firstWhere('slot', 'breakfast')['totals']['kcal'])->toEqual(229.9);

    $eggs = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'food', 'slot' => 'breakfast', 'food_id' => $this->egg->id, 'amount' => 3, 'unit' => 'kom',
    ])->assertCreated()->json('meal.items.0');
    expect($eggs)->toMatchArray(['grams' => 180.0, 'kcal' => 257.4, 'unit' => 'kom', 'amount' => 3.0]);

    // a later edit of the food does not rewrite what was eaten
    $this->oats->update(['kcal' => 100.0]);
    expect(MealItem::query()->where('food_id', $this->oats->id)->sole()->kcal)->toEqual(229.9);
});

it('refuses a unit the pantry has not weighed for that food, with a code', function () {
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'food', 'slot' => 'lunch', 'food_id' => $this->oats->id, 'amount' => 2, 'unit' => 'šolja',
    ])->assertStatus(422)->assertJson(['code' => 'invalid', 'errors' => ['unit' => ['unknown_unit']]]);

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $this->oats->id])
        ->assertStatus(422)->assertJsonPath('errors.amount', ['required']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'slot' => 'brunch', 'food_id' => $this->oats->id, 'amount' => 1])
        ->assertStatus(422)->assertJsonPath('errors.slot', ['in']);
    expect(Meal::query()->count())->toBe(0);
});

it('makes a repeated create with the same client_id the same meal (the outbox may retry)', function () {
    $body = ['kind' => 'quick', 'client_id' => '6f1b2a7e-0000-4000-8000-000000000001', 'slot' => 'snack', 'kcal' => '420', 'protein_g' => '28,5', 'label' => 'Bar'];

    $first = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', $body)->assertCreated()->json('meal');
    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', $body)->assertOk()->json();

    expect($again['replayed'])->toBeTrue()
        ->and($again['meal']['id'])->toBe($first['id'])
        ->and(Meal::query()->count())->toBe(1)
        ->and($first['kind'])->toBe('quick')
        ->and($first['items'][0])->toMatchArray(['kcal' => 420.0, 'protein_g' => 28.5, 'carb_g' => null, 'fat_g' => null, 'kind' => 'quick'])
        ->and($first['totals']['carb_g'])->toBeNull(); // unknown, not 0

    // another user's same key is their own meal, not this one
    $other = F::user();
    freshGuards();
    $theirs = $this->actingAs($other)->postJson('/api/v1/nutrition/meals', $body)->assertCreated()->json('meal');
    expect($theirs['id'])->not->toBe($first['id']);
});

it('logs a recipe serving with its per-serving figures frozen, and says when the recipe moved since', function () {
    $recipe = F::recipe($this->user, cookedG: 1200.0);

    $meal = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'recipe', 'slot' => 'breakfast', 'recipe_id' => $recipe->id, 'servings' => 1.5,
    ])->assertCreated()->json('meal');

    expect($meal['kind'])->toBe('recipe')
        ->and($meal['recipe'])->toMatchArray(['id' => $recipe->id, 'servings' => 1.5, 'stale' => false, 'gone' => false])
        ->and($meal['recipe']['per_serving']['kcal'])->toEqual(635.0) // (1900 + 640) / 4
        ->and($meal['items'][0])->toMatchArray(['kcal' => 952.5, 'grams' => 450.0, 'unit' => 'porcija', 'servings' => 1.5]);

    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/recipes/{$recipe->id}", ['servings' => 5])->assertOk();
    $again = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->json('slots.0.meals.0');
    expect($again['items'][0]['kcal'])->toEqual(952.5)
        ->and($again['recipe']['stale'])->toBeTrue();

    $pending = F::recipe($this->user, null, ['key' => 'unfinished', 'name' => 'Unfinished', 'status' => 'pending']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'recipe', 'recipe_id' => $pending->id])
        ->assertStatus(422)->assertJsonPath('errors.recipe_id', ['recipe_not_costed']);
});

it('logs a part of a recipe by weight when its cooked mass is known, and changes it by weight', function () {
    $recipe = F::recipe($this->user, cookedG: 1200.0); // 4 servings of 300 g, 635 kcal each

    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'recipe', 'slot' => 'breakfast', 'recipe_id' => $recipe->id, 'grams' => '100',
    ])->assertCreated()->json('meal');

    expect($res['sentence'])->toBe('Synthetic porridge, 100 g')
        ->and($res['items'][0])->toMatchArray(['grams' => 100.0, 'kcal' => 211.7, 'unit' => 'porcija'])
        ->and($res['items'][0]['servings'])->toEqualWithDelta(1 / 3, 1e-9);

    $item = $res['items'][0]['id'];
    $patched = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meal-items/{$item}", ['grams' => 150])->assertOk()->json();
    expect($patched['item'])->toMatchArray(['grams' => 150.0, 'kcal' => 317.5])
        ->and($patched['item']['servings'])->toEqualWithDelta(0.5, 1e-9)
        ->and($patched['meal']['sentence'])->toBe('Synthetic porridge, 150 g');

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'recipe', 'recipe_id' => $recipe->id, 'grams' => 100, 'servings' => 1])
        ->assertStatus(422)->assertJsonValidationErrors(['grams']);

    $massless = F::recipe($this->user, null, ['key' => 'massless', 'name' => 'Massless']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'recipe', 'recipe_id' => $massless->id, 'grams' => 100])
        ->assertStatus(422)->assertJsonPath('errors.grams', ['serving_mass_unknown']);
    $served = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'recipe', 'recipe_id' => $massless->id])
        ->assertCreated()->json('meal.items.0.id');
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meal-items/{$served}", ['grams' => 100])
        ->assertStatus(422)->assertJsonPath('errors.grams', ['serving_mass_unknown']);
});

it('stores a sentence verbatim and leaves it waiting, never as zero calories', function () {
    $text = 'dve kriške hleba sa sirom i čaj';
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'dinner', 'sentence' => $text])
        ->assertCreated()->json();

    expect($res['meal'])->toMatchArray(['sentence' => $text, 'status' => 'pending', 'kind' => 'sentence', 'items' => []])
        ->and($res['meal']['totals']['kcal'])->toBeNull()
        ->and($res['day']['unparsed'])->toBe(1)
        ->and($res['day']['energy']['food_kcal'])->toBeNull();
});

it('moves a meal and changes its slot field by field, refusing to edit a sentence', function () {
    $meal = F::meal($this->user, F::TODAY, 'lunch', 500.0);

    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => 'dinner'])->assertOk()->json();
    expect($res['meal'])->toMatchArray(['slot' => 'dinner', 'time' => '12:00']);

    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => null, 'local_date' => '2026-06-16'])->assertOk()->json();
    expect($res['meal'])->toMatchArray(['slot' => null, 'local_date' => '2026-06-16'])
        ->and($res['from_day']['date'])->toBe(F::TODAY)
        ->and($res['from_day']['logged'])->toBeFalse();

    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['sentence' => 'something else'])
        ->assertStatus(422)->assertJsonPath('errors.sentence', ['immutable']);
});

it('answers 409 to an edit made against an older version of the row', function () {
    $meal = F::meal($this->user, F::TODAY, 'lunch', 500.0);
    $seen = $this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->json('slots.1.meals.0.updated_at');

    $this->travel(5)->seconds();
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => 'dinner', 'updated_at' => $seen])->assertOk();
    $this->travel(5)->seconds();
    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$meal->id}", ['slot' => 'snack', 'updated_at' => $seen])
        ->assertStatus(409)->json();

    expect($res['code'])->toBe('stale')
        ->and($res['current']['slot'])->toBe('dinner')
        ->and($meal->fresh()->slot->value)->toBe('dinner');
});

it('rescales an item when its amount changes and deletes the meal with its last item', function () {
    $item = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', [
        'kind' => 'food', 'slot' => 'breakfast', 'food_id' => $this->egg->id, 'amount' => 2, 'unit' => 'kom',
    ])->json('meal.items.0');

    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meal-items/{$item['id']}", ['amount' => 3])->assertOk()->json();
    expect($res['item'])->toMatchArray(['amount' => 3.0, 'grams' => 180.0, 'kcal' => 257.4])
        ->and($res['meal']['sentence'])->toBe('Jaje, 3 kom');

    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meal-items/{$item['id']}", ['amount' => 100, 'unit' => 'g'])->assertOk()->json();
    expect($res['item'])->toMatchArray(['grams' => 100.0, 'kcal' => 143.0, 'unit' => 'g']);

    $res = $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/meal-items/{$item['id']}")->assertOk()->json();
    expect($res['deleted_meal'])->toBe($item['meal_id'])
        ->and(Meal::query()->count())->toBe(0)
        ->and($res['day']['logged'])->toBeFalse();
});

it('copies yesterday\'s slot into today, idempotently', function () {
    F::meal($this->user, '2026-06-16', 'breakfast', 300.0);
    F::meal($this->user, '2026-06-16', 'breakfast', 200.0);
    F::pending($this->user, '2026-06-16', 'breakfast', 'kafa sa mlekom');
    F::meal($this->user, '2026-06-16', 'lunch', 900.0);

    $body = ['client_id' => 'copy-slot-0001', 'from_date' => '2026-06-16', 'from_slot' => 'breakfast'];
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', $body)->assertCreated()->json();
    expect($res['meals'])->toHaveCount(3)
        ->and($res['meals'][0])->toMatchArray(['local_date' => F::TODAY, 'slot' => 'breakfast'])
        ->and($res['meals'][0]['items'][0]['kcal'])->toEqual(300.0)
        ->and(collect($res['meals'])->pluck('status')->all())->toBe(['parsed', 'parsed', 'pending'])
        ->and(collect($res['day']['slots'])->firstWhere('slot', 'breakfast'))->toMatchArray(['unparsed' => 1, 'floor' => true])
        ->and(collect($res['day']['slots'])->firstWhere('slot', 'breakfast')['totals']['kcal'])->toEqual(500.0);

    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', $body)->assertOk()->json();
    expect($again['replayed'])->toBeTrue()
        ->and(Meal::query()->where('local_date', F::TODAY)->count())->toBe(3);

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', ['from_date' => '2026-06-16', 'from_slot' => 'dinner'])
        ->assertStatus(422)->assertJsonPath('errors.from_slot', ['nothing_to_copy']);
});

/** A costed meal of several items (as processing leaves a sentence): one item per [name, kcal, line]. */
function costedMeal(User $user, string $date, string $slot, array $items): Meal
{
    $meal = Meal::factory()->for($user)->parsed()->create([
        'local_date' => $date, 'slot' => $slot, 'time' => '08:30', 'sentence' => 'synthetic oats, yogurt and a banana', 'source' => 'ai',
    ]);
    UserScope::actingAs($user, function () use ($meal, $items) {
        foreach ($items as $n => [$name, $kcal, $line]) {
            $meal->items()->create(['position' => $n, 'name' => $name, 'line' => $line, 'qty' => 100, 'unit' => 'g', 'grams' => 100,
                'kcal' => $kcal, 'protein_g' => 12.5, 'carb_g' => 20.0, 'fat_g' => 4.0, 'basis' => 'pantry', 'confidence' => 'medium']);
        }
    });

    return $meal;
}

it('copies only the chosen items of a slot, into another slot and day, idempotently', function () {
    $this->actingAs($this->user);
    $bowl = costedMeal($this->user, '2026-06-16', 'breakfast', [['Synthetic oats', 300.0, '80 g synthetic oats'], ['Synthetic yogurt', 150.0, 'a cup of synthetic yogurt'], ['Synthetic banana', 100.0, null]]);
    $single = F::meal($this->user, '2026-06-16', 'breakfast', 400.0);
    F::pending($this->user, '2026-06-16', 'breakfast', 'synthetic coffee with milk');
    [$oats, $yogurt, $banana] = $bowl->items()->get()->all();
    $whole = $single->items()->sole();

    $body = ['client_id' => 'copy-items-0001', 'from_date' => '2026-06-16', 'from_slot' => 'breakfast', 'to_date' => '2026-06-18', 'to_slot' => 'dinner',
        'item_ids' => [$yogurt->id, $banana->id, $whole->id]];
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', $body)->assertCreated()->json();

    // two meals in the source order, each with just the chosen items; the waiting sentence stays behind
    expect($res['meals'])->toHaveCount(2)
        ->and($res['meals'][0])->toMatchArray(['local_date' => '2026-06-18', 'slot' => 'dinner', 'time' => '08:30', 'status' => 'parsed',
            'sentence' => 'a cup of synthetic yogurt, Synthetic banana', 'client_id' => 'copy-items-0001:1'])
        ->and(collect($res['meals'][0]['items'])->pluck('name')->all())->toBe(['Synthetic yogurt', 'Synthetic banana'])
        ->and($res['meals'][1]['sentence'])->toBe('Synthetic food, 100 g')
        ->and($res['meals'][1]['items'][0])->toMatchArray(['kcal' => 400.0, 'protein_g' => 10.0, 'grams' => 100.0])
        ->and(collect($res['day']['slots'])->firstWhere('slot', 'dinner')['totals']['kcal'])->toEqual(650.0)
        ->and(collect($res['day']['slots'])->firstWhere('slot', 'dinner')['floor'])->toBeFalse();
    // the numbers are the stored ones, not recomputed from a food
    expect($res['meals'][0]['items'][0])->toMatchArray(['kcal' => 150.0, 'protein_g' => 12.5, 'carb_g' => 20.0, 'fat_g' => 4.0]);

    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', $body)->assertOk()->json();
    expect($again['replayed'])->toBeTrue()
        ->and(array_column($again['meals'], 'id'))->toBe(array_column($res['meals'], 'id'))
        ->and(Meal::query()->where('local_date', '2026-06-18')->count())->toBe(2)
        ->and(MealItem::query()->count())->toBe(4 + 3);

    // one item into the same day and slot it came from: a second serving of it
    $one = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', ['client_id' => 'copy-items-0002', 'from_date' => '2026-06-16',
        'from_slot' => 'breakfast', 'to_date' => '2026-06-16', 'to_slot' => 'breakfast', 'item_ids' => [$oats->id]])->assertCreated()->json();
    expect($one['meals'])->toHaveCount(1)
        ->and($one['meals'][0]['sentence'])->toBe('80 g synthetic oats')
        ->and(collect($one['day']['slots'])->firstWhere('slot', 'breakfast')['totals']['kcal'])->toEqual(300.0 + 150.0 + 100.0 + 400.0 + 300.0);
    expect($bowl->fresh()->items()->count())->toBe(3);
});

it('refuses an item id that is not the user\'s, not in that date and slot, or not an id, and copies nothing', function () {
    $this->actingAs($this->user);
    $mine = F::meal($this->user, '2026-06-16', 'breakfast', 300.0)->items()->sole();
    $lunch = F::meal($this->user, '2026-06-16', 'lunch', 500.0)->items()->sole();
    $otherDay = F::meal($this->user, '2026-06-15', 'breakfast', 200.0)->items()->sole();
    $other = F::user();
    $theirs = F::meal($other, '2026-06-16', 'breakfast', 777.0)->items()->withoutGlobalScopes()->sole();
    $before = Meal::query()->withoutGlobalScopes()->count();
    $url = '/api/v1/nutrition/meals/copy-slot';
    $copy = fn (array $ids) => $this->actingAs($this->user)->postJson($url, ['from_date' => '2026-06-16', 'from_slot' => 'breakfast', 'to_slot' => 'dinner', 'item_ids' => $ids]);

    foreach ([[$theirs->id], [$mine->id, $theirs->id], [$lunch->id], [$otherDay->id], [$mine->id, 999999]] as $ids) {
        $copy($ids)->assertStatus(422)->assertJsonPath('errors.item_ids', ['not_found']);
    }
    $copy([])->assertStatus(422)->assertJsonPath('errors.item_ids', ['min']);
    $copy(['oats'])->assertStatus(422);
    $copy([$mine->id, $mine->id])->assertStatus(422);

    expect(Meal::query()->withoutGlobalScopes()->count())->toBe($before)
        ->and(Meal::query()->withoutGlobalScopes()->where('user_id', $other->id)->count())->toBe(1);
    // and the one of their own goes through
    $copy([$mine->id])->assertCreated()->assertJsonCount(1, 'meals')->assertJsonPath('meals.0.slot', 'dinner');
});

it('gives another user nothing: their meal and item ids are 404s and nothing changes', function () {
    $other = F::user();
    $theirs = F::meal($other, F::TODAY, 'lunch', 777.0);
    $theirItem = $theirs->items()->withoutGlobalScopes()->first();
    $theirFood = F::food($other, 'Tuđa namirnica', 100.0, 1.0, 1.0, 1.0);

    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meals/{$theirs->id}", ['slot' => 'dinner'])->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/meals/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/meal-items/{$theirItem->id}", ['amount' => 5])->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/meal-items/{$theirItem->id}")->assertNotFound();
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $theirFood->id, 'amount' => 100])
        ->assertStatus(422)->assertJsonPath('errors.food_id', ['not_found']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals/copy-slot', ['from_date' => F::TODAY, 'from_slot' => 'lunch'])
        ->assertStatus(422);

    $row = Meal::query()->withoutGlobalScopes()->find($theirs->id);
    expect($row->slot->value)->toBe('lunch')
        ->and(MealItem::query()->withoutGlobalScopes()->find($theirItem->id)->kcal)->toEqual(777.0)
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/diary')->json('logged'))->toBeFalse();
});
