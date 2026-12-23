<?php

use App\Models\MealPlanWish;
use App\Models\Recipe;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Recepti: a recipe is a template - energy per serving exact, mass per serving and per 100 g only
| once the cooked dish was weighed; version moves when what a serving is changes; deleting
| retires it; the heart is a wish for next week. Another user's recipes are 404s.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->rice = F::food($this->user, 'Pirinač', 360.0, 7.0, 79.0, 0.6);
    $this->chicken = F::food($this->user, 'Piletina', 120.0, 23.0, 0.0, 2.5);
    $this->oil = F::food($this->user, 'Maslinovo ulje', 884.0, 0.0, 0.0, 100.0);
    F::portion($this->oil, 'kašika', 10.0);
});

it('costs a recipe from pantry foods: per serving exact, per 100 g only with the cooked weight', function () {
    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', [
        'client_id' => 'recipe-00000001', 'name' => 'Piletina sa pirinčem', 'servings' => 4,
        'items' => [['food_id' => $this->rice->id, 'grams' => 400], ['food_id' => $this->chicken->id, 'grams' => '800'],
            ['food_id' => $this->oil->id, 'amount' => 2, 'unit' => 'kašika']],
    ])->assertCreated()->json('recipe');

    expect($res)->toMatchArray(['name' => 'Piletina sa pirinčem', 'servings' => 4, 'status' => 'parsed', 'loggable' => true, 'version' => 1, 'cooked_g' => null,
        'per_100g' => null, 'serving_g' => null, 'raw_g' => 1220.0, 'lines' => 3, 'lines_costed' => 3])
        ->and($res['per_serving'])->toMatchArray(['kcal' => 644.2, 'protein_g' => 53.0]) // (1440 + 960 + 176.8) / 4
        ->and($res['mass_basis'])->toMatchArray(['code' => 'raw', 'raw_serving_g' => 305.0])
        ->and($res['caveats'])->toContain('serving_mass_unknown')
        ->and($res['items'][2])->toMatchArray(['unit' => 'kašika', 'grams' => 20.0, 'kcal' => 176.8]);

    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', ['client_id' => 'recipe-00000001', 'name' => 'x', 'servings' => 1, 'items' => [['food_id' => $this->rice->id, 'grams' => 1]]])
        ->assertOk()->json();
    expect($again['replayed'])->toBeTrue()->and(Recipe::query()->count())->toBe(1);

    $weighed = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/recipes/{$res['id']}", ['cooked_g' => '1600', 'updated_at' => $res['updated_at']])
        ->assertOk()->json('recipe');
    expect($weighed)->toMatchArray(['cooked_g' => 1600, 'serving_g' => 400.0, 'version' => 2])
        ->and($weighed['per_100g']['kcal'])->toEqual(161.1)
        ->and($weighed['mass_basis']['code'])->toBe('cooked');
});

it('refuses a recipe line the pantry cannot weigh, and an empty one', function () {
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', ['name' => 'X', 'servings' => 2, 'items' => [['food_id' => $this->rice->id, 'amount' => 1, 'unit' => 'šolja']]])
        ->assertStatus(422)->assertJsonPath('errors', ['items.0.unit' => ['unknown_unit']]);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', ['name' => 'X', 'servings' => 0, 'items' => []])
        ->assertStatus(422)->assertJsonStructure(['errors' => ['servings', 'items']]);
});

it('retires a recipe on delete and keeps the heart (the wish for next week) one wish', function () {
    $recipe = F::recipe($this->user);

    $this->actingAs($this->user)->putJson("/api/v1/nutrition/recipes/{$recipe->id}/wish")->assertCreated();
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/recipes/{$recipe->id}/wish")->assertOk();
    expect(MealPlanWish::query()->count())->toBe(1)
        ->and($this->actingAs($this->user)->getJson("/api/v1/nutrition/recipes/{$recipe->id}")->json('wished'))->toBeTrue()
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/recipes')->json('recipes.0.wished'))->toBeTrue();

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/recipes/{$recipe->id}/wish")->assertOk();
    expect(MealPlanWish::query()->count())->toBe(0);

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/recipes/{$recipe->id}")->assertOk()->assertJsonPath('recipe.archived', true);
    expect($this->actingAs($this->user)->getJson('/api/v1/nutrition/recipes')->json('count'))->toBe(0)
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/recipes?archived=1')->json('count'))->toBe(1);
});

it('gives another user nothing: their recipe ids are 404s and their foods cannot be an ingredient', function () {
    $other = F::user();
    $theirs = F::recipe($other);
    $theirFood = F::food($other, 'Tuđe brašno', 350.0, 10.0, 70.0, 1.0);

    $this->actingAs($this->user)->getJson("/api/v1/nutrition/recipes/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/recipes/{$theirs->id}", ['servings' => 8])->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/recipes/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/recipes/{$theirs->id}/wish")->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/recipes/{$theirs->id}/wish")->assertNotFound();
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'recipe', 'recipe_id' => $theirs->id])
        ->assertStatus(422)->assertJsonPath('errors.recipe_id', ['not_found']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', ['name' => 'X', 'servings' => 2, 'items' => [['food_id' => $theirFood->id, 'grams' => 100]]])
        ->assertStatus(422)->assertJsonPath('errors', ['items.0.food_id' => ['not_found']]);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', ['recipe_id' => $theirs->id])->assertStatus(422);

    expect(Recipe::query()->withoutGlobalScopes()->find($theirs->id)->servings)->toEqual(4.0)
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/recipes')->json('count'))->toBe(0);
});
