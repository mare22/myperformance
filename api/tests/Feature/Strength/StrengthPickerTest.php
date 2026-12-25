<?php

use App\Domain\Strength\LibraryWriter;
use App\Models\Exercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| GET /strength/exercises: the picker of the exercises card. The user's trained exercises, most
| recent first; with a query the whole book and catalogue; each row says how an empty card of it
| starts.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

function picked(array $query = []): array
{
    return test()->getJson('/api/v1/strength/exercises?'.http_build_query($query))->assertOk()->json('exercises');
}

it('lists the trained exercises, the most recent first, whatever is trained most often', function () {
    foreach (['2026-05-20', '2026-05-27', '2026-06-03'] as $day) {
        F::log($this->user, $day, ['Back_Squat' => F::sets(3, 5, 80.0)]);
    }
    F::log($this->user, '2026-06-10', ['Plank' => [['seconds' => 60]]]);
    F::log($this->user, '2025-01-15', ['Goblet_Squat' => F::sets(1, 10, 20.0)]);
    F::log($this->user, '2026-06-14', ['Pullups' => F::sets(2, 8)]);
    // in the book and never trained: named, not done
    (new LibraryWriter($this->user))->createEntry(['exercise' => 'Farmers_Walk']);

    $rows = picked();
    expect(array_column($rows, 'exercise_id'))->toBe(['Pullups', 'Plank', 'Back_Squat', 'Goblet_Squat'])
        ->and(array_column($rows, 'last_date'))->toBe(['2026-06-14', '2026-06-10', '2026-06-03', '2025-01-15'])
        ->and(array_column(picked(['limit' => 2]), 'exercise_id'))->toBe(['Pullups', 'Plank']);
    $this->getJson('/api/v1/strength/exercises?limit=2')->assertJsonPath('q', '')->assertJsonPath('limit', 2);
    $this->getJson('/api/v1/strength/exercises?limit=500')->assertJsonPath('limit', 50);
    $this->getJson('/api/v1/strength/exercises?q[]=x&limit=abc')->assertOk()->assertJsonPath('q', '')->assertJsonPath('limit', 20);
});

it('says how an empty card of an exercise starts', function () {
    F::log($this->user, '2026-06-03', ['Bulgarian_Split_Squat' => F::sets(3, 10, 24.0), 'Pullups' => F::sets(1, 8)]);
    F::log($this->user, '2026-06-10', ['Bulgarian_Split_Squat' => [['reps' => 10, 'weight_kg' => 24], ['reps' => 8, 'weight_kg' => 24, 'per_side' => true], ['reps' => 8, 'weight_kg' => 24, 'per_side' => true]]]);
    Exercise::query()->create(['slug' => 'Band_Pull_Apart', 'name_en' => 'Band Pull Apart', 'aliases' => [], 'category' => 'strength', 'equipment' => 'bands',
        'metric' => 'weight_reps', 'primary_muscles' => ['shoulders'], 'secondary_muscles' => [], 'source' => 'synthetic']);

    Exercise::query()->create(['slug' => 'Dips_-_Chest_Version', 'name_en' => 'Dips - Chest Version', 'aliases' => [], 'category' => 'strength', 'equipment' => 'other',
        'metric' => 'weight_reps', 'primary_muscles' => ['chest'], 'secondary_muscles' => [], 'source' => 'synthetic']);

    // as most of its sets were the last time
    expect(picked()[0])->toBe(['user_exercise_id' => F::entry($this->user, 'Bulgarian_Split_Squat'), 'exercise_id' => 'Bulgarian_Split_Squat',
        'name' => 'Bulgarian Split Squat', 'name_sr' => 'bugarski čučanj', 'muscle' => 'quadriceps', 'limb' => 'leg', 'count' => 'reps', 'per_side' => true,
        'added_load' => false, 'load' => null, 'last_date' => '2026-06-10'])
        // the load of an exercise without a weight on any set
        ->and(picked(['q' => 'pullups'])[0])->toMatchArray(['load' => 'bodyweight', 'added_load' => true, 'per_side' => false, 'last_date' => '2026-06-03'])
        ->and(picked(['q' => 'dips'])[0])->toMatchArray(['load' => 'bodyweight', 'added_load' => true, 'count' => 'reps', 'last_date' => null])
        ->and(picked(['q' => 'band pull'])[0])->toMatchArray(['load' => 'band', 'limb' => 'arm', 'count' => 'reps', 'user_exercise_id' => null, 'last_date' => null])
        ->and(picked(['q' => 'plank'])[0])->toMatchArray(['count' => 'time', 'limb' => 'side', 'load' => 'bodyweight'])
        ->and(picked(['q' => 'farmer'])[0])->toMatchArray(['count' => 'distance', 'load' => null])
        ->and(picked(['q' => 'bench press'])[0])->toMatchArray(['limb' => null, 'load' => null]);
});

it('searches the book and the catalogue, the trained ones first', function () {
    F::log($this->user, '2026-06-10', ['Goblet_Squat' => F::sets(1, 10, 20.0)]);
    F::book($this->user, $this->cat['Plank'], ['daska']);

    expect(array_column(picked(['q' => 'squat']), 'exercise_id'))->toContain('Back_Squat', 'Bulgarian_Split_Squat')
        ->and(picked(['q' => 'squat'])[0]['exercise_id'])->toBe('Goblet_Squat')
        ->and(array_column(picked(['q' => 'DASKA']), 'exercise_id'))->toBe(['Plank'])
        ->and(picked(['q' => 'nothing like it']))->toBe([]);
});
