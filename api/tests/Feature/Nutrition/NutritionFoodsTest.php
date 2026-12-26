<?php

use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use App\Models\Meal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Namirnice and the add flow's lookups: search (diacritics folded both ways, own foods first,
| prefix before contains), suggestions per slot, favourites, and the pantry's writes with the
| source rank (a weaker source never overwrites a stronger one, and the refusal is reported).
| Another user's foods are never found and their ids are 404s; shared foods are read-only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('finds a food whatever the diacritics, in both directions, own foods first and prefix before contains', function () {
    $ginger = F::food($this->user, 'Đumbir', 80.0, 1.8, 18.0, 0.8);
    $turkey = F::food($this->user, 'Ćureća prsa', 110.0, 23.0, 0.0, 1.5);
    $yog = F::food($this->user, 'Grčki jogurt', 97.0, 9.0, 4.0, 5.0);
    $plain = Food::factory()->shared()->create(['key' => 'jogurt', 'name' => 'Jogurt', 'kcal' => 61.0, 'protein_g' => 3.5, 'carb_g' => 4.7, 'fat_g' => 3.2]);
    $other = F::user();
    F::food($other, 'Djumbir sirup', 300.0, 0.0, 75.0, 0.0);

    $names = fn (string $q) => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q='.urlencode($q))->assertOk()->json('foods'))->pluck('name')->all();

    expect($names('djumbir'))->toBe(['Đumbir'])          // dj finds đ, never another user's food
        ->and($names('đumbir'))->toBe(['Đumbir'])
        ->and($names('cureca'))->toBe(['Ćureća prsa'])    // c finds ć
        ->and($names('ĆUREĆA'))->toBe(['Ćureća prsa'])
        ->and($names('jog'))->toBe(['Grčki jogurt', 'Jogurt']) // own first, then the shared catalogue
        ->and($names('zzz'))->toBe([]);

    $row = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=jogurt')->json('foods.1');
    expect($row)->toMatchArray(['own' => false, 'source' => $plain->source->value])
        ->and($row['per_100g']['kcal'])->toEqual(61.0);
});

it('ranks a name that starts with the text before one that only contains it', function () {
    F::food($this->user, 'Sir gauda', 356.0, 25.0, 2.0, 27.0);
    F::food($this->user, 'Mladi sir', 98.0, 11.0, 3.0, 4.5);
    F::food($this->user, 'Pasirani paradajz', 30.0, 1.5, 5.0, 0.2);

    $names = collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=sir')->json('foods'))->pluck('name')->all();

    expect($names)->toBe(['Sir gauda', 'Mladi sir', 'Pasirani paradajz']);
});

it('suggests what was eaten lately in a slot, the most frequent, and the favourites, with the last serving', function () {
    $oats = F::food($this->user, 'Ovsene pahuljice', 380.0, 13.0, 60.0, 7.0);
    $rice = F::food($this->user, 'Pirinač', 130.0, 2.7, 28.0, 0.3);
    $nuts = F::food($this->user, 'Bademi', 600.0, 21.0, 20.0, 50.0);
    foreach (['2026-06-10', '2026-06-14', '2026-06-16'] as $d) {
        $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'date' => $d, 'slot' => 'breakfast', 'food_id' => $oats->id, 'amount' => $d === '2026-06-16' ? 70 : 60])->assertCreated();
    }
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'date' => '2026-06-16', 'slot' => 'lunch', 'food_id' => $rice->id, 'amount' => 200])->assertCreated();
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/foods/{$nuts->id}/favourite")->assertOk();
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/foods/{$nuts->id}/favourite")->assertOk(); // idempotent

    $res = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/suggestions?slot=breakfast')->assertOk()->json();

    expect(collect($res['recent'])->pluck('name')->all())->toBe(['Ovsene pahuljice'])
        ->and($res['recent'][0]['last_used'])->toMatchArray(['amount' => 70.0, 'unit' => 'g', 'date' => '2026-06-16', 'slot' => 'breakfast'])
        ->and(collect($res['frequent'])->pluck('name')->all())->toBe(['Ovsene pahuljice'])
        ->and(collect($res['favourites'])->pluck('name')->all())->toBe(['Bademi'])
        ->and($res['favourites'][0]['favourite'])->toBeTrue()
        ->and(FoodFavourite::query()->count())->toBe(1);

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/foods/{$nuts->id}/favourite")->assertOk()->assertJson(['favourite' => false]);
    expect(FoodFavourite::query()->count())->toBe(0);
});

it('creates a food of one\'s own with its portions, idempotently by client_id', function () {
    $body = ['client_id' => 'food-0000-0001', 'name' => 'Integralni hleb', 'kcal' => '247', 'protein_g' => '9,5', 'carb_g' => '41', 'fat_g' => '3,4',
        'fiber_g' => 7, 'portions' => [['unit' => 'Kriška', 'grams' => '38']]];

    $res = $this->actingAs($this->user)->postJson('/api/v1/nutrition/foods', $body)->assertCreated()->json();
    $again = $this->actingAs($this->user)->postJson('/api/v1/nutrition/foods', $body)->assertOk()->json();

    expect($res['food'])->toMatchArray(['name' => 'Integralni hleb', 'own' => true, 'source' => 'athlete', 'key' => 'integralni-hleb'])
        ->and($res['food']['per_100g'])->toMatchArray(['kcal' => 247.0, 'protein_g' => 9.5, 'fiber_g' => 7.0, 'salt_g' => null])
        ->and($res['food']['portions'][0])->toMatchArray(['unit' => 'kriška', 'grams' => 38.0, 'source' => 'athlete'])
        ->and($again['food']['id'])->toBe($res['food']['id'])
        ->and(Food::ownedBy($this->user)->count())->toBe(1);

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/foods', ['name' => 'Typo', 'kcal' => 2470])
        ->assertStatus(422)->assertJsonPath('errors.kcal', ['between']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/foods', ['name' => 'Typo', 'kcal' => 900, 'protein_g' => 80, 'fat_g' => 80])
        ->assertStatus(422)->assertJsonPath('errors.protein_g', ['macros_over_100g']);
    // carbohydrate by difference holds the fibre: a nut's numbers from a food table pass
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/foods', ['name' => 'Bademi', 'kcal' => 579, 'protein_g' => 21.2, 'carb_g' => 21.6, 'fat_g' => 49.9, 'fiber_g' => 12.5])
        ->assertCreated();
});

it('never lets a weaker source overwrite a stronger one, and says what it refused', function () {
    $food = F::food($this->user, 'Kikiriki puter', 588.0, 25.0, 20.0, 50.0, ['source' => 'label']);
    F::portion($food, 'kašika', 16.0, 'athlete');

    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/foods/{$food->id}", [
        'source' => 'web', 'kcal' => 600, 'name' => 'Kikiriki puter, kremasti', 'portions' => [['unit' => 'kašika', 'grams' => 20], ['unit' => 'kesica', 'grams' => 30]],
    ])->assertOk()->json();

    expect($res['food'])->toMatchArray(['name' => 'Kikiriki puter, kremasti', 'source' => 'label'])
        ->and($res['food']['per_100g']['kcal'])->toEqual(588.0)
        ->and(collect($res['refused'])->pluck('field')->all())->toBe(['kcal', 'portions.kašika'])
        ->and($res['refused'][0])->toMatchArray(['reason' => 'weaker_source', 'current_source' => 'label'])
        ->and(collect($res['food']['portions'])->pluck('grams', 'unit')->all())->toEqual(['kašika' => 16.0, 'kesica' => 30.0]);

    // the athlete's own number outranks the label
    $res = $this->actingAs($this->user)->patchJson("/api/v1/nutrition/foods/{$food->id}", ['kcal' => 595])->assertOk()->json();
    expect($res['refused'])->toBe([])
        ->and($res['food'])->toMatchArray(['source' => 'athlete'])
        ->and($res['food']['per_100g']['kcal'])->toEqual(595.0);
});

it('lists the pantry with filters and pages, and retires a food out of search', function () {
    $a = F::food($this->user, 'Banana', 89.0, 1.1, 23.0, 0.3);
    F::portion($a, 'kom', 120.0);
    F::food($this->user, 'Jabuka', 52.0, 0.3, 14.0, 0.2, ['source' => 'label']);
    F::food($this->user, 'Kruška', 57.0, 0.4, 15.0, 0.1);

    $page = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?limit=2')->assertOk()->json();
    expect($page)->toMatchArray(['count' => 2, 'total' => 3, 'has_more' => true])
        ->and(collect($page['foods'])->pluck('name')->all())->toBe(['Banana', 'Jabuka']);

    expect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?has_portions=1')->json('total'))->toBe(1)
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?source=label')->json('foods.0.name'))->toBe('Jabuka')
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?source=nonsense&has_portions=maybe')->json('filters.unreadable'))->toBe(['source', 'has_portions']);

    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/foods/{$a->id}")->assertOk()->assertJsonPath('food.archived', true);
    expect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=banana')->json('foods'))->toBe([])
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?archived=1')->json('total'))->toBe(1);
    $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$a->id}/restore")->assertOk()->assertJsonPath('food.archived', false);
});

it('shows where a food was used lately, newest first, and searches the pantry with one\'s own foods first', function () {
    $oats = F::food($this->user, 'Ovsene pahuljice', 380.0, 13.0, 60.0, 7.0);
    F::portion($oats, 'šolja', 80.0);
    foreach (['2026-06-08', '2026-06-09', '2026-06-10', '2026-06-11', '2026-06-12', '2026-06-16'] as $i => $d) {
        $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'date' => $d, 'slot' => $i % 2 ? 'snack' : 'breakfast', 'food_id' => $oats->id, 'amount' => 40 + $i])->assertCreated();
    }
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'date' => '2026-06-17', 'slot' => 'lunch', 'food_id' => $oats->id, 'amount' => 1, 'unit' => 'šolja'])->assertCreated();
    $other = F::user();
    $theirs = F::food($other, 'Ovas', 370.0, 12.0, 60.0, 6.0);

    $food = $this->actingAs($this->user)->getJson("/api/v1/nutrition/foods/{$oats->id}")->assertOk()->json();

    expect($food['recent_uses'])->toHaveCount(5)
        ->and($food['recent_uses'][0])->toMatchArray(['date' => '2026-06-17', 'slot' => 'lunch', 'amount' => 1.0, 'unit' => 'šolja', 'grams' => 80.0])
        ->and($food['recent_uses'][0]['kcal'])->toEqual(304.0)
        ->and(collect($food['recent_uses'])->pluck('date')->all())->toBe(['2026-06-17', '2026-06-16', '2026-06-12', '2026-06-11', '2026-06-10'])
        ->and(Meal::query()->whereKey($food['recent_uses'][0]['meal_id'])->exists())->toBeTrue();
    $this->actingAs($this->user)->getJson("/api/v1/nutrition/foods/{$theirs->id}")->assertNotFound();

    Food::factory()->shared()->create(['key' => 'ovas-ljuspice', 'name' => 'Ovas, ljuspice', 'kcal' => 375.0]);
    F::food($this->user, 'Zob', 370.0, 12.0, 60.0, 6.0, ['aliases' => ['ovas']]);
    $names = collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?q=ovas')->assertOk()->json('foods'))->pluck('name')->all();

    expect($names)->toBe(['Zob', 'Ovas, ljuspice']); // one's own (by alias) before the shared catalogue's name match
});

it('keeps the shared catalogue read-only and another user\'s foods out of reach', function () {
    $shared = Food::factory()->shared()->create(['key' => 'so', 'name' => 'So', 'kcal' => 0.0]);
    $other = F::user();
    $theirs = F::food($other, 'Njihova namirnica', 100.0, 5.0, 5.0, 5.0);

    $this->actingAs($this->user)->getJson("/api/v1/nutrition/foods/{$shared->id}")->assertOk();
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/foods/{$shared->id}", ['kcal' => 10])->assertForbidden()->assertJson(['code' => 'shared_food_readonly']);
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/foods/{$shared->id}")->assertForbidden();
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/foods/{$shared->id}/favourite")->assertOk(); // a star on a shared food is one's own row

    foreach ([['getJson', ''], ['patchJson', ''], ['deleteJson', ''], ['putJson', '/favourite'], ['deleteJson', '/favourite'], ['postJson', '/restore']] as [$method, $suffix]) {
        $this->actingAs($this->user)->{$method}("/api/v1/nutrition/foods/{$theirs->id}{$suffix}", ['kcal' => 1])->assertNotFound();
    }
    // their star on their food stays where it is
    $theirStar = FoodFavourite::factory()->for($other)->create(['food_id' => $theirs->id]);
    $this->actingAs($this->user)->deleteJson("/api/v1/nutrition/foods/{$theirs->id}/favourite")->assertNotFound();
    expect(FoodFavourite::query()->withoutGlobalScopes()->whereKey($theirStar->id)->exists())->toBeTrue();
    expect(Food::query()->withoutGlobalScopes()->find($theirs->id)->kcal)->toEqual(100.0)
        ->and(Food::query()->withoutGlobalScopes()->find($shared->id)->kcal)->toEqual(0.0)
        ->and(FoodPortion::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods')->json('total'))->toBe(1);

    // their portion on a shared food is not a unit of mine: logging with it is a 422, nothing written
    $bread = Food::factory()->shared()->create(['key' => 'hleb', 'name' => 'Hleb', 'kcal' => 250.0, 'protein_g' => 8.0, 'carb_g' => 50.0, 'fat_g' => 2.0]);
    $theirSlice = FoodPortion::factory()->for($bread)->create(['unit' => 'kriska', 'grams' => 30.0, 'source' => 'athlete', 'user_id' => $other->id]);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $bread->id, 'amount' => 2, 'portion_id' => $theirSlice->id, 'slot' => 'breakfast'])
        ->assertStatus(422)->assertJsonPath('errors.portion_id', ['not_found']);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $bread->id, 'amount' => 2, 'unit' => 'kriska', 'slot' => 'breakfast'])
        ->assertStatus(422)->assertJsonPath('errors.unit', ['unknown_unit']);
    expect(Meal::query()->withoutGlobalScopes()->where('user_id', $this->user->id)->count())->toBe(0);
});
