<?php

use App\Domain\Strength\Payloads\OverviewPayload;
use App\Domain\Training\Payloads\Context;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| GET /strength/overview: the Strength page in one payload. The rules have their own unit tests
| (tests/Unit/Strength); here the shape, what is null, whose data it is and what it costs.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

it('answers an account without a session with an empty page and no zeros', function () {
    $r = $this->getJson('/api/v1/strength/overview')->assertOk();

    $r->assertJsonPath('today', F::TODAY)
        ->assertJsonPath('last_session', null)
        ->assertJsonPath('new_records', [])
        ->assertJsonPath('exercises', [])
        ->assertJsonPath('pins_chosen', false)
        ->assertJsonCount(17, 'muscles');
    expect($r->json('bounds'))->toBe([
        'full_sets' => 6, 'fresh_days' => 7, 'fading_days' => 14, 'max_pins' => 5, 'window_days' => 42,
        'est_max_reps' => 10, 'hard_rpe' => 6, 'hard_reps_left' => 4, 'date_after_days' => 60,
    ]);
    foreach ($r->json('muscles') as $row) {
        expect(array_keys($row))->toBe(['muscle', 'group', 'pinned', 'last_date', 'days', 'hard_sets', 'state'])
            ->and([$row['last_date'], $row['days'], $row['hard_sets'], $row['state']])->toBe([null, null, null, null]);
    }
    // nothing trained: the first five of the page's order stand in
    expect(collect($r->json('muscles'))->where('pinned', true)->pluck('muscle')->all())
        ->toBe(['quadriceps', 'hamstrings', 'glutes', 'calves', 'adductors']);
});

it('ships the page: muscles, the last session, new records and every exercise, newest first', function () {
    $history = F::history($this->user);
    $id = fn (string $slug) => F::entry($this->user, $slug);

    $r = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect(array_keys($r->json()))->toBe(['today', 'bounds', 'muscles', 'pins_chosen', 'last_session', 'new_records', 'exercises']);

    // the last session and its exercises in the order they were done
    expect($r->json('last_session'))->toBe([
        'id' => $history['last']->id,
        'client_id' => $history['last']->client_id,
        'local_date' => F::ago(1),
        'time' => '18:30',
        'activity_id' => $history['gym']->id,
        'user_exercise_ids' => [$id('Back_Squat'), $id('Barbell_Bench_Press_-_Medium_Grip'), $id('Plank')],
    ]);

    // every exercise with a set: the last session's in its order, then by age
    $rows = collect($r->json('exercises'));
    expect($rows->pluck('user_exercise_id')->all())->toBe([
        $id('Back_Squat'), $id('Barbell_Bench_Press_-_Medium_Grip'), $id('Plank'), $id('Pullups'), $id('Farmers_Walk'), $id('Standing_Military_Press'),
    ]);
    $squat = $rows->firstWhere('name', 'Back Squat');
    expect(array_keys($squat))->toBe([
        'user_exercise_id', 'name', 'name_sr', 'measure', 'per_side', 'added_load', 'primary_muscles', 'secondary_muscles',
        'aliases', 'last_date', 'days', 'top', 'direction', 'trend', 'regular',
    ])
        ->and($squat)->toMatchArray([
            'name_sr' => 'zadnji čučanj', 'measure' => 'weight_reps', 'per_side' => false, 'added_load' => false,
            'primary_muscles' => ['quadriceps'], 'secondary_muscles' => ['glutes', 'hamstrings'],
            'last_date' => F::ago(1), 'days' => 1, 'direction' => 'up', 'regular' => true,
            // the heaviest working set, not the longest one and never the warm-up
            'top' => ['weight_kg' => 110, 'reps' => 3, 'seconds' => null, 'distance_m' => null, 'per_side' => false],
            // one estimate per day trained in the last 84 days
            'trend' => [112.5, 112.5, 115.31, 118.13, 120.94],
        ]);

    expect($rows->firstWhere('name', 'Pullups'))->toMatchArray([
        'measure' => 'reps', 'added_load' => true, 'days' => 8, 'direction' => 'up', 'trend' => [8, 8, 10, 10, 10], 'regular' => true,
        'top' => ['weight_kg' => null, 'reps' => 10, 'seconds' => null, 'distance_m' => null, 'per_side' => false],
    ])
        ->and($rows->firstWhere('name', "Farmer's Walk"))->toMatchArray([
            'measure' => 'distance', 'days' => 99, 'regular' => false,
            'top' => ['weight_kg' => 48, 'reps' => null, 'seconds' => null, 'distance_m' => 40, 'per_side' => false],
        ])
        ->and($rows->firstWhere('name', 'Standing Military Press'))->toMatchArray(['days' => 199, 'last_date' => F::ago(199), 'regular' => false]);

    // the records of the last 42 days, one per exercise, newest first; a first session sets none
    expect($r->json('new_records'))->toBe([
        ['user_exercise_id' => $id('Back_Squat'), 'name' => 'Back Squat', 'name_sr' => 'zadnji čučanj', 'local_date' => F::ago(1),
            'set' => ['weight_kg' => 110, 'reps' => 3, 'seconds' => null, 'distance_m' => null, 'per_side' => false]],
        ['user_exercise_id' => $id('Plank'), 'name' => 'Plank', 'name_sr' => null, 'local_date' => F::ago(1),
            'set' => ['weight_kg' => null, 'reps' => null, 'seconds' => 75, 'distance_m' => null, 'per_side' => false]],
        ['user_exercise_id' => $id('Pullups'), 'name' => 'Pullups', 'name_sr' => 'zgibovi', 'local_date' => F::ago(27),
            'set' => ['weight_kg' => null, 'reps' => 10, 'seconds' => null, 'distance_m' => null, 'per_side' => false]],
    ]);
});

it('says nothing where it cannot know: null, never 0', function () {
    F::history($this->user);
    $r = $this->getJson('/api/v1/strength/overview')->assertOk();
    $rows = collect($r->json('exercises'));

    // done once: no direction and no line; done twice in a month: regular, but still no direction
    expect($rows->firstWhere('name', 'Barbell Bench Press - Medium Grip'))->toMatchArray(['direction' => null, 'trend' => null, 'regular' => false, 'days' => 1])
        ->and($rows->firstWhere('name', 'Plank'))->toMatchArray([
            'measure' => 'time', 'direction' => null, 'trend' => null, 'regular' => true,
            'top' => ['weight_kg' => null, 'reps' => null, 'seconds' => 75, 'distance_m' => null, 'per_side' => false],
        ]);

    $muscles = collect($r->json('muscles'))->keyBy('muscle');
    // a muscle counts only where it is a primary one: the squat's glutes and hamstrings stay untouched
    foreach (['hamstrings', 'glutes', 'calves', 'neck', 'biceps', 'triceps', 'traps', 'lower back'] as $never) {
        expect($muscles[$never])->toMatchArray(['last_date' => null, 'days' => null, 'hard_sets' => null, 'state' => null, 'pinned' => false]);
    }
    expect($muscles['quadriceps'])->toBe(['muscle' => 'quadriceps', 'group' => 'legs', 'pinned' => true, 'last_date' => F::ago(1), 'days' => 1, 'hard_sets' => 3, 'state' => 'fresh'])
        ->and($muscles['chest'])->toMatchArray(['group' => 'chest_shoulders', 'days' => 1, 'hard_sets' => 3, 'state' => 'fresh'])
        ->and($muscles['abdominals'])->toMatchArray(['group' => 'core', 'days' => 1, 'hard_sets' => 2, 'state' => 'fresh'])
        ->and($muscles['lats'])->toMatchArray(['group' => 'back', 'last_date' => F::ago(8), 'days' => 8, 'hard_sets' => 2, 'state' => 'fading'])
        ->and($muscles['forearms'])->toMatchArray(['group' => 'arms', 'days' => 99, 'hard_sets' => 1, 'state' => 'stale'])
        ->and($muscles['shoulders'])->toMatchArray(['days' => 199, 'hard_sets' => 3, 'state' => 'stale', 'pinned' => false])
        // not chosen yet: the five with the most hard sets in half a year, the press of 199 days ago not among them
        ->and($r->json('pins_chosen'))->toBeFalse()
        ->and($muscles->where('pinned', true)->keys()->all())->toBe(['quadriceps', 'abdominals', 'lats', 'chest', 'forearms']);
});

it('reads a session logged today and ignores one without sets', function () {
    F::history($this->user);
    // a session with nothing in it is unknown: it neither counts nor becomes the last session
    $this->postJson('/api/v1/strength/sessions', ['local_date' => F::TODAY, 'time' => '06:00'])->assertCreated();
    $before = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect($before->json('last_session.local_date'))->toBe(F::ago(1));

    $today = F::log($this->user, F::TODAY, ['Pullups' => F::sets(3, 11)], ['time' => '07:10']);
    $r = $this->getJson('/api/v1/strength/overview')->assertOk();

    expect($r->json('last_session'))->toMatchArray(['id' => $today->id, 'local_date' => F::TODAY, 'time' => '07:10', 'activity_id' => null])
        ->and($r->json('exercises.0'))->toMatchArray(['name' => 'Pullups', 'days' => 0, 'last_date' => F::TODAY])
        ->and(collect($r->json('muscles'))->firstWhere('muscle', 'lats'))->toMatchArray(['days' => 0, 'hard_sets' => 3, 'state' => 'fresh']);
});

it('shows nothing of another user\'s gym', function () {
    F::history($this->user);
    freshGuards();
    $this->actingAs(F::user());

    $r = $this->getJson('/api/v1/strength/overview')->assertOk();
    expect($r->json('exercises'))->toBe([])
        ->and($r->json('last_session'))->toBeNull()
        ->and($r->json('new_records'))->toBe([])
        ->and(collect($r->json('muscles'))->whereNotNull('last_date')->all())->toBe([]);
});

it('needs a signed-in user', function () {
    freshGuards();
    $this->getJson('/api/v1/strength/overview')->assertUnauthorized();
});

it('reads the whole history in a handful of queries, however long it is', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        OverviewPayload::build(Context::for($this->user));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $empty = $count();
    F::history($this->user);
    $lived = $count();
    foreach ([3, 4, 5] as $age) {
        F::log($this->user, F::ago($age), ['Goblet_Squat' => F::sets(3, 8, 24.0), 'Bulgarian_Split_Squat' => [['reps' => 8, 'weight_kg' => 20, 'per_side' => true]]]);
    }

    expect($lived)->toBe($empty)
        ->and($count())->toBe($empty)
        ->and($empty)->toBeLessThanOrEqual(6);
});
