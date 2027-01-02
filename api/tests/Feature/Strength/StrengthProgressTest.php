<?php

use App\Domain\Strength\LibraryWriter;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| GET /strength/exercises/{exercise}/progress: one exercise's screen. The rules have their own
| unit tests (tests/Unit/Strength); here the shape, what is null, paging and whose exercise it is.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->catalogue = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
    $this->history = F::history($this->user);
    $this->progress = fn (string $slug, string $query = '') => $this->getJson('/api/v1/strength/exercises/'.F::entry($this->user, $slug).'/progress'.$query);
});

function wireSet(?float $kg = null, ?int $reps = null, ?float $seconds = null, ?float $metres = null): array
{
    return F::wire(['weight_kg' => $kg, 'reps' => $reps, 'seconds' => $seconds, 'distance_m' => $metres, 'per_side' => false]);
}

it('ships a weighed exercise: the last session, records, the estimate and its line, earlier sessions', function () {
    $r = ($this->progress)('Back_Squat')->assertOk();

    expect(array_keys($r->json()))->toBe(['today', 'bounds', 'exercise', 'last', 'records', 'estimate', 'chart', 'sessions', 'total', 'offset', 'limit', 'has_more'])
        ->and($r->json('today'))->toBe(F::TODAY)
        ->and($r->json('bounds'))->toBe(['window_days' => 42, 'est_max_reps' => 10])
        ->and($r->json('exercise'))->toBe([
            'user_exercise_id' => F::entry($this->user, 'Back_Squat'), 'name' => 'Back Squat', 'name_sr' => 'zadnji čučanj',
            'measure' => 'weight_reps', 'per_side' => false, 'limb' => 'leg', 'added_load' => false,
            'primary_muscles' => ['quadriceps'], 'secondary_muscles' => ['glutes', 'hamstrings'],
        ]);

    // the last session: every set, the warm-up shown and never the heaviest
    expect($r->json('last'))->toBe([
        'session_id' => $this->history['last']->id,
        'client_id' => $this->history['last']->client_id,
        'activity_id' => $this->history['gym']->id,
        'local_date' => F::ago(1),
        'sets' => [
            wireSet(60, 5) + ['kind' => 'warmup', 'top' => false],
            wireSet(107.5, 5) + ['kind' => 'normal', 'top' => false],
            wireSet(107.5, 5) + ['kind' => 'normal', 'top' => false],
            wireSet(110, 3) + ['kind' => 'normal', 'top' => true],
        ],
        'top' => wireSet(110, 3),
    ]);

    // a record per repetition count nothing beats, heaviest first: only what was lifted, with the activity it was lifted in
    expect($r->json('records'))->toBe([
        ['reps' => 3, 'set' => wireSet(110, 3), 'local_date' => F::ago(1), 'activity_id' => $this->history['gym']->id],
        ['reps' => 5, 'set' => wireSet(107.5, 5), 'local_date' => F::ago(1), 'activity_id' => $this->history['gym']->id],
    ]);

    // the estimate is the line's last value: 5 x 107.5
    expect($r->json('estimate'))->toBe(['kg' => 120.94])
        ->and($r->json('chart'))->toMatchArray(['kind' => 'estimate', 'unit' => 'kg', 'days' => 365, 'ranges' => [28, 84, 182, 365], 'default_range' => 182])
        ->and($r->json('chart.points'))->toBe([
            ['local_date' => F::ago(69), 'value' => 112.5, 'breaks_before' => false, 'top' => wireSet(100, 5)],
            ['local_date' => F::ago(55), 'value' => 112.5, 'breaks_before' => false, 'top' => wireSet(100, 5)],
            ['local_date' => F::ago(27), 'value' => 115.31, 'breaks_before' => false, 'top' => wireSet(102.5, 5)],
            ['local_date' => F::ago(13), 'value' => 118.13, 'breaks_before' => false, 'top' => wireSet(105, 5)],
            ['local_date' => F::ago(1), 'value' => 120.94, 'breaks_before' => false, 'top' => wireSet(110, 3)],
        ]);

    // the sessions before the last one, newest first
    expect(array_column($r->json('sessions'), 'local_date'))->toBe([F::ago(13), F::ago(27), F::ago(55), F::ago(69)])
        ->and($r->json('sessions.0'))->toMatchArray([
            'activity_id' => null,
            'sets' => array_fill(0, 3, wireSet(105, 5) + ['kind' => 'normal', 'top' => true]),
            'top' => wireSet(105, 5),
        ])
        ->and(array_keys($r->json('sessions.0')))->toBe(['session_id', 'client_id', 'activity_id', 'local_date', 'sets', 'top'])
        ->and([$r->json('total'), $r->json('offset'), $r->json('limit'), $r->json('has_more')])->toBe([4, 0, 10, false]);
});

it('pages the earlier sessions', function () {
    $r = ($this->progress)('Back_Squat', '?offset=1&limit=2')->assertOk();
    expect(array_column($r->json('sessions'), 'local_date'))->toBe([F::ago(27), F::ago(55)])
        ->and([$r->json('total'), $r->json('offset'), $r->json('limit'), $r->json('has_more')])->toBe([4, 1, 2, true])
        // the rest of the screen does not move with the page
        ->and($r->json('last.local_date'))->toBe(F::ago(1))
        ->and($r->json('chart.points'))->toHaveCount(5);

    $end = ($this->progress)('Back_Squat', '?offset=3&limit=500')->assertOk();
    expect(array_column($end->json('sessions'), 'local_date'))->toBe([F::ago(69)])
        ->and([$end->json('limit'), $end->json('has_more')])->toBe([50, false])
        ->and(($this->progress)('Back_Squat', '?offset=-4&limit=abc')->assertOk()->json('limit'))->toBe(10);
});

it('ships a hold in seconds, with no estimate and no zero for a weight it never had', function () {
    $r = ($this->progress)('Plank')->assertOk();

    expect($r->json('exercise'))->toMatchArray(['measure' => 'time', 'per_side' => false, 'added_load' => true, 'name_sr' => null])
        ->and($r->json('estimate'))->toBeNull()
        ->and($r->json('chart'))->toMatchArray(['kind' => 'top', 'unit' => 's'])
        ->and($r->json('chart.points'))->toBe([
            ['local_date' => F::ago(27), 'value' => 60, 'breaks_before' => false, 'top' => wireSet(seconds: 60)],
            ['local_date' => F::ago(1), 'value' => 75, 'breaks_before' => false, 'top' => wireSet(seconds: 75)],
        ])
        ->and($r->json('last.sets'))->toBe([
            wireSet(seconds: 75) + ['kind' => 'normal', 'top' => true],
            wireSet(seconds: 60) + ['kind' => 'normal', 'top' => false],
        ])
        ->and($r->json('records'))->toBe([['reps' => null, 'set' => wireSet(seconds: 75), 'local_date' => F::ago(1), 'activity_id' => $this->history['gym']->id]])
        ->and($r->json('total'))->toBe(1);
});

it('ships a bodyweight exercise in repetitions and a carry in kilograms', function () {
    $pull = ($this->progress)('Pullups')->assertOk();
    expect($pull->json('exercise'))->toMatchArray(['measure' => 'reps', 'added_load' => true])
        ->and($pull->json('estimate'))->toBeNull()
        ->and($pull->json('chart'))->toMatchArray(['kind' => 'top', 'unit' => 'reps'])
        ->and(array_column($pull->json('chart.points'), 'value'))->toBe([8, 8, 10, 10, 10])
        // the first ten, not the latest; its session has no activity, so neither has the record
        ->and($pull->json('records'))->toBe([['reps' => null, 'set' => wireSet(reps: 10), 'local_date' => F::ago(27), 'activity_id' => null]]);

    $carry = ($this->progress)('Farmers_Walk')->assertOk();
    expect($carry->json('exercise.measure'))->toBe('distance')
        ->and($carry->json('chart'))->toMatchArray(['kind' => 'top', 'unit' => 'kg'])
        ->and($carry->json('chart.points.0'))->toMatchArray(['value' => 48, 'top' => wireSet(48, metres: 40)])
        // done once: a first time, not a record
        ->and($carry->json('records'))->toBe([])
        ->and($carry->json('sessions'))->toBe([])
        ->and($carry->json('last.top'))->toBe(wireSet(48, metres: 40));
});

it('drops the headline of a lift left alone for more than 42 days and keeps its chart', function () {
    $r = ($this->progress)('Standing_Military_Press')->assertOk();

    expect($r->json('estimate'))->toBeNull()
        ->and($r->json('chart.kind'))->toBe('estimate')
        ->and($r->json('chart.points'))->toHaveCount(1)
        ->and($r->json('last.local_date'))->toBe(F::ago(199));
});

it('reads a tested single on file as a set of its day: a point and a record, not a session', function () {
    (new LibraryWriter($this->user))->createMax(['exercise' => 'Back_Squat', 'local_date' => F::ago(20), 'weight_kg' => 125]);
    $r = ($this->progress)('Back_Squat')->assertOk();

    expect(array_column($r->json('chart.points'), 'local_date'))->toBe([F::ago(69), F::ago(55), F::ago(27), F::ago(20), F::ago(13), F::ago(1)])
        ->and($r->json('chart.points.3'))->toBe(['local_date' => F::ago(20), 'value' => 125, 'breaks_before' => false, 'top' => wireSet(125, 1)])
        // the single is the best of the 42 days ending yesterday
        ->and($r->json('estimate'))->toBe(['kg' => 125])
        // a max on file was set in no activity
        ->and($r->json('records.0'))->toBe(['reps' => 1, 'set' => wireSet(125, 1), 'local_date' => F::ago(20), 'activity_id' => null])
        ->and($r->json('total'))->toBe(4)
        ->and(array_column($r->json('sessions'), 'local_date'))->not->toContain(F::ago(20));
});

it('answers an exercise that was never trained with an empty screen', function () {
    $entry = F::book($this->user, $this->catalogue['Goblet_Squat']);
    $r = $this->getJson("/api/v1/strength/exercises/{$entry->id}/progress")->assertOk();

    expect($r->json('exercise'))->toMatchArray(['user_exercise_id' => $entry->id, 'name' => 'Goblet Squat', 'measure' => 'weight_reps'])
        ->and($r->json('last'))->toBeNull()
        ->and($r->json('estimate'))->toBeNull()
        ->and($r->json('records'))->toBe([])
        ->and($r->json('chart.points'))->toBe([])
        ->and($r->json('sessions'))->toBe([])
        ->and([$r->json('total'), $r->json('has_more')])->toBe([0, false]);
});

it('finds an exercise by the client id of its book entry', function () {
    $id = F::entry($this->user, 'Plank');
    UserExercise::query()->whereKey($id)->update(['client_id' => $cid = F::uuid()]);

    $this->getJson("/api/v1/strength/exercises/{$cid}/progress")->assertOk()->assertJsonPath('exercise.user_exercise_id', $id);
});

it('answers 404 for another user\'s exercise and for one that does not exist', function () {
    $id = F::entry($this->user, 'Back_Squat');
    UserExercise::query()->whereKey($id)->update(['client_id' => $cid = F::uuid()]);
    $this->getJson('/api/v1/strength/exercises/999999/progress')->assertNotFound();
    $this->getJson('/api/v1/strength/exercises/'.F::uuid().'/progress')->assertNotFound();
    $this->getJson('/api/v1/strength/exercises/Back_Squat/progress')->assertNotFound();

    freshGuards();
    $other = F::user();
    $this->actingAs($other);
    $this->getJson("/api/v1/strength/exercises/{$id}/progress")->assertNotFound();
    $this->getJson("/api/v1/strength/exercises/{$cid}/progress")->assertNotFound();

    // their own entry for the same catalogue exercise holds nothing of the first user's
    $own = F::book($other, $this->catalogue['Back_Squat']);
    $r = $this->getJson("/api/v1/strength/exercises/{$own->id}/progress")->assertOk();
    expect($r->json('last'))->toBeNull()
        ->and($r->json('chart.points'))->toBe([])
        ->and($r->json('records'))->toBe([]);

    freshGuards();
    $this->getJson("/api/v1/strength/exercises/{$id}/progress")->assertUnauthorized();
});
