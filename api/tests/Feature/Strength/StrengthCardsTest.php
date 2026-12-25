<?php

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\SessionWriter;
use App\Models\Activity;
use App\Models\Exercise;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| `cards` of a gym activity's session (GET /strength/activities/{id}): the sets grouped by
| movement whatever lines they were read from, each card with its headline, totals and medal. The
| coach's tools answer the same session without them.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->cat = F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

/** The cards of an activity's session, as the screen receives them. */
function cardsOf(Activity $gym): array
{
    return test()->getJson("/api/v1/strength/activities/{$gym->id}")->assertOk()->json('session.cards');
}

/** A session on a gym activity of that day, made of [slug => sets]; the activity. */
function gymDay(string $date, array $exercises, string $time = '18:00'): Activity
{
    $gym = F::gym(test()->user, $date, $time);
    F::log(test()->user, $date, $exercises, ['activity_id' => $gym->id]);

    return $gym;
}

/** One more catalogue row, with the equipment and the muscle a test needs. */
function row(string $slug, ?string $equipment, array $primary, string $metric = 'weight_reps'): Exercise
{
    return Exercise::query()->create(['slug' => $slug, 'name_en' => str_replace('_', ' ', $slug), 'aliases' => [], 'category' => 'strength',
        'equipment' => $equipment, 'metric' => $metric, 'primary_muscles' => $primary, 'secondary_muscles' => [], 'source' => 'synthetic']);
}

it('ships a card with everything the screen draws', function () {
    gymDay('2026-06-08', ['Back_Squat' => F::sets(3, 5, 80.0)]);
    $gym = gymDay('2026-06-15', ['Back_Squat' => [
        ['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 82.5], ['reps' => 4, 'weight_kg' => 82.5, 'rpe' => 9]]]);

    $set = ['reps' => 5, 'weight_kg' => 82.5, 'seconds' => null, 'distance_m' => null, 'kind' => 'normal', 'rpe' => null, 'record' => true];
    $entry = F::entry($this->user, 'Back_Squat');
    $line = StrengthSession::query()->where('activity_id', $gym->id)->sole()->exercises()->sole()->id;
    expect(cardsOf($gym))->toBe([[
        'key' => "ue:{$entry}:reps", 'line_ids' => [$line], 'ref' => "ue:{$entry}", 'user_exercise_id' => $entry, 'exercise_id' => 'Back_Squat',
        'name' => 'Back Squat', 'name_sr' => 'zadnji čučanj', 'muscle' => 'quadriceps', 'limb' => 'leg',
        'count' => 'reps', 'per_side' => false, 'added_load' => false, 'load' => 'weight',
        'totals' => ['sets' => 3, 'reps' => 14, 'seconds' => null, 'distance_m' => null],
        'headline' => ['unit' => 'kg', 'value' => 82.5, 'record' => true],
        'sets' => [
            array_replace($set, ['weight_kg' => 40, 'kind' => 'warmup', 'record' => false]), $set, array_replace($set, ['reps' => 4, 'rpe' => 9, 'record' => false]),
        ],
    ]]);
});

it('reads every kind of exercise as the same card', function () {
    row('Band_Pull_Apart', 'bands', ['shoulders']);
    row('Dips_-_Chest_Version', 'other', ['chest']);
    $gym = gymDay('2026-06-15', [
        'Barbell_Bench_Press_-_Medium_Grip' => [['reps' => 8], ['reps' => 6]],
        'Pullups' => [['reps' => 8], ['reps' => 7]],
        'Plank' => [['seconds' => 60], ['seconds' => 45]],
        'Bulgarian_Split_Squat' => [['reps' => 10, 'weight_kg' => 24, 'per_side' => true], ['reps' => 10, 'weight_kg' => 24, 'per_side' => true]],
        'Farmers_Walk' => [['distance_m' => 40, 'weight_kg' => 48], ['distance_m' => 40, 'weight_kg' => 48]],
        'Band_Pull_Apart' => [['reps' => 20]],
        'Dips_-_Chest_Version' => [['reps' => 10]],
    ]);
    $cards = collect(cardsOf($gym))->keyBy('name');
    $short = fn (string $name) => [$cards[$name]['count'], $cards[$name]['load'], $cards[$name]['limb'], $cards[$name]['added_load'],
        $cards[$name]['headline']['unit'], $cards[$name]['headline']['value']];

    // a bench press without its kilograms is a gap, not "body weight", and one bar has no sides
    expect($short('Barbell Bench Press - Medium Grip'))->toBe(['reps', null, null, false, 'reps', 14])
        ->and($short('Pullups'))->toBe(['reps', 'bodyweight', 'arm', true, 'reps', 15])
        // the body's own weight as well, though the catalogue files it under "other"
        ->and($short('Dips - Chest Version'))->toBe(['reps', 'bodyweight', 'arm', true, 'reps', 10])
        ->and($short('Plank'))->toBe(['time', 'bodyweight', 'side', true, 's', 105])
        ->and($short('Bulgarian Split Squat'))->toBe(['reps', 'weight', 'leg', false, 'kg', 24])
        ->and($cards['Bulgarian Split Squat'])->toMatchArray(['per_side' => true, 'totals' => ['sets' => 2, 'reps' => 20, 'seconds' => null, 'distance_m' => null]])
        ->and($short("Farmer's Walk"))->toBe(['distance', 'weight', 'arm', false, 'kg', 48])
        ->and($cards["Farmer's Walk"]['totals']['distance_m'])->toBe(80)
        ->and($short('Band Pull Apart'))->toBe(['reps', 'band', 'arm', false, 'reps', 20]);
    // the first time of everything: no medal anywhere
    expect($cards->pluck('headline.record')->unique()->all())->toBe([false])
        ->and($cards->pluck('sets')->flatten(1)->pluck('record')->unique()->all())->toBe([false]);
});

it('puts a movement the parser read from several lines on one card, and gives a line nobody resolved its own', function () {
    $gym = F::gym($this->user, '2026-06-15');
    $session = F::write($this->user, ['activity_id' => $gym->id, 'sentence' => "čučanj 2x5 80\nzgibovi 8\ntriput 90\nneko čudo 3x10"]);
    $sets = fn (int $n, int $reps, ?float $kg = null) => F::sets($n, $reps, $kg);
    UserScope::actingAs($this->user, fn () => (new SessionWriter($this->user))->applyParse($session, ['items' => [
        ['line' => 'čučanj 2x5 80', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => $sets(2, 5, 80.0)],
        ['line' => 'zgibovi 8', 'exercise' => 'Pullups', 'metric' => 'reps', 'basis' => 'text', 'sets' => $sets(1, 8)],
        ['line' => 'triput 90', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => $sets(1, 3, 90.0)],
        ['line' => 'neko čudo 3x10', 'name' => 'Odd Thing', 'metric' => 'reps', 'basis' => 'text', 'sets' => $sets(3, 10)],
    ]]));
    // the book entry goes, the line keeps its words
    UserExercise::query()->where('name', 'Odd Thing')->sole()->delete();

    $cards = cardsOf($gym);
    $lines = $session->exercises()->pluck('id')->all();
    expect(array_column($cards, 'name'))->toBe(['Back Squat', 'Pullups', 'Odd Thing'])
        ->and($cards[0]['line_ids'])->toBe([$lines[0], $lines[2]])
        ->and(array_column($cards[0]['sets'], 'weight_kg'))->toBe([80, 80, 90])
        ->and($cards[0]['totals'])->toMatchArray(['sets' => 3, 'reps' => 13])
        ->and($cards[2])->toMatchArray(['key' => "line:{$lines[3]}:reps", 'ref' => null, 'user_exercise_id' => null, 'exercise_id' => null,
            'muscle' => null, 'limb' => 'side', 'load' => null]);
});

it('marks the record of the day, and keeps it when a later session beats it', function () {
    $first = gymDay('2026-06-01', ['Back_Squat' => F::sets(3, 5, 80.0), 'Pullups' => F::sets(1, 8)]);
    $second = gymDay('2026-06-08', ['Back_Squat' => [...F::sets(2, 5, 80.0), ...F::sets(2, 5, 85.0)], 'Pullups' => [['reps' => 8], ['reps' => 11]]]);
    $third = gymDay('2026-06-15', ['Back_Squat' => F::sets(3, 5, 90.0), 'Pullups' => F::sets(2, 9)]);
    $marks = fn (Activity $gym) => array_map(fn (array $c) => array_keys(array_filter(array_column($c['sets'], 'record'))), cardsOf($gym));

    // the first of the equal sets; the first day has none; ten pull-ups less than the day before have none
    expect($marks($first))->toBe([[], []])
        ->and($marks($second))->toBe([[2], [1]])
        ->and($marks($third))->toBe([[0], []]);
    $second = cardsOf($second);
    expect($second[0]['headline'])->toBe(['unit' => 'kg', 'value' => 85, 'record' => true])
        // a total of repetitions is no record, whatever set it has in it
        ->and($second[1]['headline'])->toBe(['unit' => 'reps', 'value' => 19, 'record' => false]);
});

it('holds the record against a max on file, and reads weight added to the body beside the body alone', function () {
    gymDay('2026-06-01', ['Back_Squat' => F::sets(1, 1, 100.0), 'Pullups' => F::sets(3, 8)]);
    UserScope::actingAs($this->user, fn () => (new LibraryWriter($this->user))->createMax(['exercise' => 'Back_Squat', 'local_date' => '2026-06-03', 'weight_kg' => 120]));
    $gym = gymDay('2026-06-08', ['Back_Squat' => F::sets(1, 1, 110.0), 'Pullups' => [['reps' => 8], ['reps' => 5, 'weight_kg' => 10], ['reps' => 5, 'weight_kg' => 15]]]);

    [$squat, $pullups] = cardsOf($gym);
    expect($squat['headline'])->toBe(['unit' => 'kg', 'value' => 110, 'record' => false])
        ->and($pullups)->toMatchArray(['added_load' => true, 'load' => 'weight', 'headline' => ['unit' => 'kg', 'value' => 15, 'record' => true]])
        ->and(array_column($pullups['sets'], 'record'))->toBe([false, false, true]);
});

it('heads the card with the work, not with a warm-up that was heavier', function () {
    gymDay('2026-06-01', ['Barbell_Deadlift' => F::sets(1, 5, 90.0)]);
    $gym = gymDay('2026-06-08', ['Barbell_Deadlift' => [['reps' => 1, 'weight_kg' => 120, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 100]]]);
    $card = cardsOf($gym)[0];
    expect($card['headline'])->toBe(['unit' => 'kg', 'value' => 100, 'record' => true])
        ->and(array_column($card['sets'], 'record'))->toBe([false, true])
        ->and($card['totals']['reps'])->toBe(6);
});

it('offers "per side" on one bar only where the sets were done so', function () {
    $gym = gymDay('2026-06-08', ['Standing_Military_Press' => [['reps' => 8, 'weight_kg' => 20], ['reps' => 8, 'weight_kg' => 20, 'per_side' => true]]]);
    $cards = cardsOf($gym);
    expect(array_column($cards, 'limb'))->toBe([null, 'arm'])
        ->and(array_column($cards, 'per_side'))->toBe([false, true])
        ->and($cards[0]['line_ids'])->toBe($cards[1]['line_ids'])
        ->and($cards[0]['key'])->not->toBe($cards[1]['key']);
});

it('reads the history of all the cards at once, however many there are', function () {
    gymDay('2026-06-01', ['Back_Squat' => F::sets(1, 5, 80.0), 'Pullups' => F::sets(1, 8), 'Plank' => [['seconds' => 30]], 'Goblet_Squat' => F::sets(1, 10, 20.0)]);
    $one = gymDay('2026-06-08', ['Back_Squat' => F::sets(1, 5, 80.0)]);
    $four = gymDay('2026-06-15', ['Back_Squat' => F::sets(1, 5, 85.0), 'Pullups' => F::sets(1, 9), 'Plank' => [['seconds' => 45]], 'Goblet_Squat' => F::sets(1, 10, 24.0)]);
    $queries = function (Activity $gym): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cards = cardsOf($gym);
        DB::disableQueryLog();
        expect(collect($cards)->pluck('sets.0.record')->unique()->all())->toBe([count($cards) > 1]);

        return count(DB::getQueryLog());
    };
    expect($queries($four))->toBe($queries($one));
});

it('spares the coach the cards: they repeat the lines it reads', function () {
    $gym = gymDay('2026-06-15', ['Plank' => [['seconds' => 45]]]);
    $session = StrengthSession::query()->where('activity_id', $gym->id)->sole();
    $token = McpFixture::token($this->user);

    $activity = McpFixture::read($token, 'activity', ['id' => $gym->id])['strength'];
    $strength = McpFixture::read($token, 'strength', ['view' => 'session', 'id' => $session->id]);
    foreach ([$activity, $strength] as $read) {
        expect($read)->not->toHaveKey('cards')->and($read['exercises'])->toHaveCount(1);
    }
});
