<?php

use App\Models\HrZone;
use App\Models\NutritionGoal;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The two steps of the first-run setup that write through the profile's own endpoints, as the
| screen sends them. "Dalje" accepts what is on the screen: on the heart-rate step the estimate
| from the age becomes the maximum heart rate with the five zones it gives, on the nutrition-goal
| step the goal that is chosen ("keep my weight" when untouched) becomes the first goal.
| "Preskoči" sends nothing. The end of the setup says "saved" or "skipped" for the two from what
| the API holds afterwards: `zones.hr.valid_from` of GET /profile/training and `goal` of
| GET /profile/nutrition-goal, both null until something was written. Synthetic athletes only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = User::factory()->firstRun()->create(['timezone' => 'Europe/Belgrade', 'week_start' => 'monday']);
    Bus::fake();
});

/** The body the profile step saves: 35 on the day of the test, so an estimated maximum of 185. */
const FIRST_RUN_BODY = ['sex' => 'F', 'birthdate' => '1990-07-01', 'height_cm' => 168, 'weight_kg' => 61.5];

/**
 * The zones the heart-rate step sends for a maximum: computed on the screen from the shares the
 * API sent, without names or labels.
 *
 * @param  list<float>  $shares
 * @return list<array{label: null, lo: int, hi: int|null}>
 */
function firstRunZones(int $max, array $shares): array
{
    $starts = [0, ...array_map(fn (float $share) => (int) round($max * $share), $shares)];
    $zones = [];
    foreach ($starts as $i => $lo) {
        $zones[] = ['label' => null, 'lo' => $lo, 'hi' => $starts[$i + 1] ?? null];
    }

    return $zones;
}

it('reads both steps as skipped while nothing was written, whatever the profile step saved', function () {
    $this->actingAs($this->user);
    $new = $this->getJson('/api/v1/profile/training')->assertOk()->json();
    expect($new['zones']['hr']['valid_from'])->toBeNull()->and($new['max_hr_estimate'])->toBeNull();
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('goal', null);

    // the profile step alone: an estimate to offer, and still nothing of the two steps on file
    $this->putJson('/api/v1/profile/anchors', FIRST_RUN_BODY + ['updated_at' => null])->assertOk()
        ->assertJsonPath('max_hr_estimate', ['bpm' => 185, 'age' => 35])
        ->assertJsonPath('anchors.max_hr', null)
        ->assertJsonPath('zones.hr.valid_from', null);
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('goal', null)->assertJsonPath('estimate.missing', []);
    expect(HrZone::query()->withoutGlobalScope(UserScope::class)->count())->toBe(0)
        ->and(NutritionGoal::query()->withoutGlobalScope(UserScope::class)->count())->toBe(0);
});

it('takes the estimate as the maximum heart rate with the five zones it gives', function () {
    $this->actingAs($this->user);
    $offered = $this->putJson('/api/v1/profile/anchors', FIRST_RUN_BODY + ['updated_at' => null])->assertOk()->json();
    $max = $offered['max_hr_estimate']['bpm'];
    $zones = firstRunZones($max, $offered['zones']['hr']['scheme']['shares']);

    // "Dalje": the maximum, named with the profile as it was read, then the set
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => $max, 'updated_at' => $offered['anchors']['updated_at']])->assertOk()
        ->assertJsonPath('anchors.max_hr', 185)
        ->assertJsonPath('zones.hr.valid_from', null);
    $saved = $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $zones])->assertOk()->json();

    expect($saved['zones']['hr']['valid_from'])->toBe(F::TODAY)
        ->and(array_map(fn (array $zone) => [$zone['lo'], $zone['hi']], $saved['zones']['hr']['zones']))
        ->toBe([[0, 109], [109, 144], [144, 161], [161, 179], [179, null]])
        ->and($saved['anchors']['hr_basis'])->toBe('max_hr');
    $this->getJson('/api/v1/profile/training')->assertOk()
        ->assertJsonPath('zones.hr.valid_from', F::TODAY)
        ->assertJsonPath('anchors.max_hr', 185);
});

it('writes the zones alone for a maximum that is on file without any', function () {
    $this->actingAs($this->user);
    $profile = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 198, 'updated_at' => null])->assertOk()
        ->assertJsonPath('zones.hr.valid_from', null)->json();

    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => firstRunZones(198, $profile['zones']['hr']['scheme']['shares'])])->assertOk()
        ->assertJsonPath('zones.hr.valid_from', F::TODAY)
        ->assertJsonPath('zones.hr.zones.1.lo', 117)->assertJsonPath('zones.hr.zones.4.lo', 192)
        ->assertJsonPath('anchors.max_hr', 198)->assertJsonPath('anchors.hr_basis', 'max_hr');
});

it('makes the first goal of "keep my weight" as it stands, and of a pace without an estimate', function () {
    // untouched: the screen names only the goal it read, which is none
    $this->actingAs($this->user)->putJson('/api/v1/profile/nutrition-goal', ['updated_at' => null])->assertOk()
        ->assertJsonPath('goal.valid_from', F::TODAY)
        ->assertJsonPath('goal.adjustment_kcal', 0)
        ->assertJsonPath('goal.base_kcal', null);
    $this->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('goal.adjustment_kcal', 0);

    // a direction at its pace, on a profile too empty for the estimate: stored, with no daily number yet
    freshGuards();
    $other = User::factory()->firstRun()->create(['timezone' => 'Europe/Belgrade']);
    $paces = $this->actingAs($other)->getJson('/api/v1/profile/nutrition-goal')->assertOk()->assertJsonPath('estimate.kcal', null)->json('paces');
    $moderate = collect($paces)->firstWhere('key', 'moderate')['kcal'];
    $this->putJson('/api/v1/profile/nutrition-goal', ['adjustment_kcal' => -$moderate, 'updated_at' => null])->assertOk()
        ->assertJsonPath('goal.adjustment_kcal', -500)
        ->assertJsonPath('day.kcal', null);
});
