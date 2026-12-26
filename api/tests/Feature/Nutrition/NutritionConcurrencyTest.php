<?php

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Writes\PlanWrites;
use App\Domain\Training\Payloads\Context;
use App\Models\Food;
use App\Models\JournalEntry;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\MealPlanWish;
use App\Models\Recipe;
use App\Models\Scopes\UserScope;
use App\Models\ShoppingListItem;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Every edit that names the version it was made against (`updated_at`) gets a 409 with the row as
| it is now when the row moved since - for foods, recipes, meal items, plan entries and shopping
| lines alike - and writes nothing; the same edit against the current version lands. And another
| user's rows never reach a read: search, suggestions, stats, wishes, plan and shopping. Two
| creates racing with one client_id (two tabs flushing one outbox) make one row, and the loser
| answers it as a replay, never a 500.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::profile($this->user);
    F::goal($this->user);
});

const NUTRITION_OLD_VERSION = '2026-06-01T08:00:00+00:00';

it('answers 409 with the row as it is now to a stale edit of any nutrition row, and writes nothing', function () {
    $food = F::food($this->user, 'Ovsene pahuljice', 370.0, 13.0, 60.0, 7.0);
    $recipe = F::recipe($this->user);
    $item = F::meal($this->user, F::TODAY, 'lunch', 500.0)->items()->withoutGlobalScopes()->first();
    $plan = MealPlan::factory()->for($this->user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $entry = MealPlanEntry::factory()->for($plan)->create(['local_date' => '2026-06-18', 'slot' => 'dinner', 'n' => 1,
        'entry_key' => MealPlanEntry::keyFor('2026-06-18', 'dinner', 1), 'title' => 'Synthetic stew', 'source_kind' => 'free',
        'sentence' => 'synthetic stew', 'servings' => 1.0, 'kcal' => 600]);
    $line = $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['client_id' => 'shop-stale-0001', 'name' => 'Kafa'])
        ->assertCreated()->json('item');

    // the plan payload hands out each entry's version, so the screen can send it back
    $week = $this->actingAs($this->user)->getJson('/api/v1/nutrition/plan?week=2026-06-18')->assertOk()->json();
    $planned = collect($week['days'])->flatMap(fn ($d) => $d['entries'])->firstWhere('id', $entry->id);
    expect($planned['updated_at'])->toBe(Stale::stamp($entry->updated_at));

    $edits = [
        ["/api/v1/nutrition/foods/{$food->id}", ['name' => 'Zob'], fn () => Food::query()->withoutGlobalScopes()->find($food->id)->name, 'Ovsene pahuljice'],
        ["/api/v1/nutrition/recipes/{$recipe->id}", ['servings' => 8], fn () => (float) Recipe::query()->withoutGlobalScopes()->find($recipe->id)->servings, 4.0],
        ["/api/v1/nutrition/meal-items/{$item->id}", ['amount' => 200], fn () => (float) MealItem::query()->withoutGlobalScopes()->find($item->id)->kcal, 500.0],
        ["/api/v1/nutrition/shopping/items/{$line['id']}", ['name' => 'Čaj'], fn () => ShoppingListItem::query()->withoutGlobalScopes()->find($line['id'])->name, 'Kafa'],
    ];
    foreach ($edits as [$url, $patch, $read, $before]) {
        $res = $this->actingAs($this->user)->patchJson($url, $patch + ['updated_at' => NUTRITION_OLD_VERSION])->assertStatus(409)->json();
        expect($res['code'])->toBe('stale')->and($res['current'])->not->toBeEmpty()
            ->and($read())->toBe($before);
    }

    // the same edits made against the version on file land
    $versions = [
        Stale::stamp(Food::query()->withoutGlobalScopes()->find($food->id)->updated_at), Stale::stamp(Recipe::query()->withoutGlobalScopes()->find($recipe->id)->updated_at),
        Stale::stamp(MealItem::query()->withoutGlobalScopes()->find($item->id)->updated_at),
        $line['updated_at'],
    ];
    foreach ($edits as $i => [$url, $patch, $read, $before]) {
        $this->actingAs($this->user)->patchJson($url, $patch + ['updated_at' => $versions[$i]])->assertOk();
        expect($read())->not->toBe($before);
    }

    // a plan entry is edited through its writer (an accepted proposal), under the same rule
    $servings = fn () => (float) MealPlanEntry::query()->withoutGlobalScopes()->find($entry->id)->servings;
    $edit = fn (string $version) => PlanWrites::updateEntry(Context::for($this->user), $entry->fresh(), ['servings' => 2, 'updated_at' => $version]);
    try {
        $edit(NUTRITION_OLD_VERSION);
        $this->fail('A stale edit of a plan entry was accepted.');
    } catch (HttpResponseException $e) {
        expect($e->getResponse()->getStatusCode())->toBe(409)
            ->and($e->getResponse()->getData(true))->toMatchArray(['code' => 'stale'])
            ->and($e->getResponse()->getData(true)['current'])->not->toBeEmpty()
            ->and($servings())->toBe(1.0);
    }
    $edit($planned['updated_at']);
    expect($servings())->toBe(2.0);

    // an unreadable version is a 422, not a silent merge
    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/foods/{$food->id}", ['name' => 'x', 'updated_at' => 'yesterday-ish'])
        ->assertStatus(422)->assertJsonPath('errors.updated_at', ['date']);
});

it('keeps another user\'s foods, meals, weights, wishes and plans out of every read', function () {
    $other = F::user();
    F::profile($other);
    F::goal($other);
    $theirFood = F::food($other, 'Ovsene pahuljice', 370.0, 13.0, 60.0, 7.0);
    F::meal($other, '2026-06-16', 'breakfast', 900.0, 30.0, 120.0, 20.0, ['sentence' => 'Ovsene pahuljice, 100 g']);
    $theirMeal = F::meal($other, '2026-06-10', 'breakfast', 700.0);
    UserScope::actingAs($other, fn () => $theirMeal->items()->first()->update(['food_id' => $theirFood->id]));
    WellnessCheckin::factory()->for($other)->create(['local_date' => '2026-06-10', 'weight_kg' => 95.0]);
    JournalEntry::factory()->for($other)->create(['local_date' => '2026-06-11', 'type' => 'weight', 'value' => 94.0, 'label' => null, 'note' => null]);
    MealPlanWish::factory()->for($other)->create(['text' => 'their wish']);
    $plan = MealPlan::factory()->for($other)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    MealPlanEntry::factory()->for($plan)->create(['local_date' => '2026-06-18', 'slot' => 'dinner', 'n' => 1,
        'entry_key' => MealPlanEntry::keyFor('2026-06-18', 'dinner', 1), 'title' => 'Their stew', 'source_kind' => 'free',
        'sentence' => '200 g ovsene pahuljice', 'servings' => 1.0]);
    ShoppingListItem::factory()->for($other)->create(['name' => 'their line', 'source' => 'manual']);

    F::meal($this->user, '2026-06-05', 'lunch', 1500.0); // mine: the stats window opens on it

    $as = fn (string $url) => $this->actingAs($this->user)->getJson($url)->assertOk()->json();

    $search = $as('/api/v1/nutrition/foods/search?q=ovsene');
    $suggest = $as('/api/v1/nutrition/foods/suggestions?slot=breakfast');
    $stats = $as('/api/v1/nutrition/stats?range=30d');
    $week = $as('/api/v1/nutrition/plan?week=2026-06-18');
    $shopping = $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/regenerate', ['week' => '2026-06-18'])->assertOk()->json('list');

    expect($search['foods'])->toBe([])->and($search['count'])->toBe(0)
        ->and($suggest['recent'])->toBe([])->and($suggest['frequent'])->toBe([])->and($suggest['favourites'])->toBe([])
        ->and(collect($stats['days'])->where('logged', true)->pluck('date')->all())->toBe(['2026-06-05'])
        ->and($stats['weight']['points'] ?? [])->toBe([])
        ->and($week['has_plan'])->toBeFalse()->and($week['wishes'])->toBe([])
        ->and(collect($week['days'])->sum(fn ($d) => count($d['entries'])))->toBe(0)
        ->and(collect($week['days'])->where('logged', true)->count())->toBe(0)
        ->and($shopping['has_plan'])->toBeFalse()->and($shopping['groups'])->toBe([])
        ->and(ShoppingListItem::query()->withoutGlobalScopes()->count())->toBe(1); // regenerating mine made nothing from theirs
});

it('answers a create that lost the race for its client_id with the row the other one made, never a 500', function () {
    // the other tab's create lands between this one's "already made?" check and its insert
    $twin = null;
    $checked = false;
    DB::listen(function (QueryExecuted $q) use (&$checked) {
        if (str_starts_with($q->sql, 'select') && str_contains($q->sql, '"client_id" = ?')) {
            $checked = true;
        }
    });
    DB::connection()->beforeStartingTransaction(function () use (&$twin, &$checked) {
        if ($twin !== null && $checked) {
            $make = $twin;
            $twin = null;
            $make();
        }
    });
    $race = function (callable $other, string $url, array $body) use (&$twin, &$checked) {
        $checked = false;
        $twin = $other;
        $res = $this->actingAs($this->user)->postJson($url, $body);
        expect($twin)->toBeNull();      // the twin was written after the check
        $res->assertOk()->assertJsonPath('replayed', true);

        return $res;
    };

    $meal = $race(fn () => Meal::factory()->for($this->user)->create(['client_id' => 'race-meal-0001', 'local_date' => F::TODAY, 'slot' => 'lunch']),
        '/api/v1/nutrition/meals', ['client_id' => 'race-meal-0001', 'kind' => 'quick', 'kcal' => 250, 'slot' => 'lunch']);
    expect(Meal::query()->where('client_id', 'race-meal-0001')->count())->toBe(1)
        ->and($meal->json('meal.id'))->toBe(Meal::query()->where('client_id', 'race-meal-0001')->value('id'));

    $race(fn () => Food::factory()->for($this->user)->create(['client_id' => 'race-food-0001', 'name' => 'Kefir']),
        '/api/v1/nutrition/foods', ['client_id' => 'race-food-0001', 'name' => 'Kefir', 'kcal' => 60]);
    expect(Food::query()->withoutGlobalScopes()->where('client_id', 'race-food-0001')->count())->toBe(1);

    $race(fn () => Recipe::factory()->for($this->user)->create(['client_id' => 'race-recipe-0001']),
        '/api/v1/nutrition/recipes', ['client_id' => 'race-recipe-0001', 'name' => 'Synthetic soup', 'servings' => 4,
            'items' => [['food_id' => F::food($this->user, 'Pirinač', 130.0, 2.7, 28.0, 0.3)->id, 'grams' => 400]]]);
    expect(Recipe::query()->where('client_id', 'race-recipe-0001')->count())->toBe(1);

    $race(fn () => MealPlanWish::factory()->for($this->user)->create(['client_id' => 'race-wish-0001', 'text' => 'Synthetic dish']),
        '/api/v1/nutrition/plan/wishes', ['client_id' => 'race-wish-0001', 'text' => 'Synthetic dish']);
    expect(MealPlanWish::query()->where('client_id', 'race-wish-0001')->count())->toBe(1);

    $race(fn () => ShoppingListItem::factory()->for($this->user)->create(['client_id' => 'race-shop-0001', 'name' => 'Kafa']),
        '/api/v1/nutrition/shopping/items', ['client_id' => 'race-shop-0001', 'name' => 'Kafa']);
    expect(ShoppingListItem::query()->where('client_id', 'race-shop-0001')->count())->toBe(1);

    // a unique key other than the client_id is no replay: it stays an error, and nothing is invented
    $checked = false;
    $twin = null;
    expect(fn () => ClientId::once('race-none-0001',
        fn () => ShoppingListItem::factory()->for($this->user)->create(['client_id' => 'race-shop-0001', 'name' => 'Kafa']),
        fn (string $key) => ShoppingListItem::query()->where('client_id', $key)->first()))
        ->toThrow(QueryException::class);
});
