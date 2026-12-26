<?php

use App\Models\Meal;
use App\Models\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoNutrition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The demo season's food half (mp:demo-seed): synthetic, reproducible, and every screen's states
| on it - waiting sentences, unlogged days, a plan with eaten / swapped / skipped / not logged
| entries, a shopping list - through the real endpoints.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
});

it('seeds the same food log for the same seed and day, and every nutrition screen reads it', function () {
    $today = CarbonImmutable::parse(F::TODAY, 'Europe/Belgrade');
    $a = F::user();
    F::profile($a, ['weight_kg' => 72.5]);
    $counts = (new DemoNutrition(20261113, $today))->seed($a);
    $b = F::user();
    F::profile($b, ['weight_kg' => 72.5]);
    $again = (new DemoNutrition(20261113, $today))->seed($b);

    expect($counts)->toBe($again)
        ->and($counts['foods'])->toBeGreaterThanOrEqual(60)
        ->and($counts['recipes'])->toBe(10)
        ->and($counts['meals'])->toBeGreaterThan(200)
        ->and($counts['pending'])->toBeGreaterThanOrEqual(3)
        ->and($counts['quick'])->toBeGreaterThanOrEqual(1)
        ->and($counts['unlogged_days'])->toBe(5)
        ->and($counts['feast_days'])->toBe(3)
        ->and($counts['weights'])->toBeGreaterThanOrEqual(6)
        ->and($counts['shopping_items'])->toBeGreaterThan(10);
    $sentences = fn ($u) => UserScope::actingAs($u, fn () => Meal::query()->orderBy('local_date')->orderBy('time')->orderBy('id')->pluck('sentence')->all());
    expect($sentences($a))->toBe($sentences($b));

    $this->actingAs($a);
    $diary = $this->getJson('/api/v1/nutrition/diary')->assertOk()->json();
    expect($diary['logged'])->toBeTrue()
        ->and($diary['unparsed'])->toBe(1)
        ->and($diary['energy']['goal_source'])->toBe('athlete')
        ->and($diary['macros']['protein_g']['goal'])->toBe(145); // 2.0 g/kg of 72.5 kg

    // a celebration goes over the goal (kcal and fat): the over state has something to draw
    $feast = $this->getJson('/api/v1/nutrition/diary/'.$today->subDays(8)->format('Y-m-d'))->assertOk()->json();
    expect($feast['energy']['over'])->toBeTrue()
        ->and($feast['macros']['fat_g']['over'])->toBeTrue();

    $plan = $this->getJson('/api/v1/nutrition/plan')->assertOk()->json();
    expect($plan['has_plan'])->toBeTrue()
        ->and($plan['counts']['eaten'])->toBeGreaterThan(0)
        ->and($plan['counts']['skipped'])->toBe(1)
        ->and($plan['counts']['unlogged'])->toBeGreaterThan(0)
        ->and($plan['cookings'])->toHaveCount(2)
        ->and(collect($plan['wishes'])->pluck('kcal')->filter()->count())->toBe(2); // the third says why not

    $next = $this->getJson('/api/v1/nutrition/plan?week='.$today->addDays(7)->format('Y-m-d'))->assertOk()->json();
    expect($next['has_plan'])->toBeTrue()->and($next['counts']['open'])->toBeGreaterThan(20);

    $shop = $this->getJson('/api/v1/nutrition/shopping')->assertOk()->json();
    expect($shop['counts']['checked'])->toBe(3)->and($shop['stale'])->toBeFalse();

    $stats = $this->getJson('/api/v1/nutrition/stats?range=6w')->assertOk()->json();
    expect($stats['balance']['days_not_logged'])->toBeGreaterThanOrEqual(5)
        ->and($stats['weight']['n'])->toBeGreaterThan(3);

    $this->getJson('/api/v1/nutrition/foods/suggestions?slot=breakfast')->assertOk()->assertJsonCount(5, 'favourites');
    $this->getJson('/api/v1/nutrition/foods/search?q=sir')->assertOk();
    $this->getJson('/api/v1/nutrition/recipes')->assertOk()->assertJsonPath('count', 10);
});
