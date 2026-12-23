<?php

use App\Domain\Strength\LibraryWriter;
use App\Domain\Strength\Payloads\ExerciseHistoryPayload;
use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Strength\StrengthError;
use App\Domain\Training\Payloads\Context;
use App\Models\StrengthMax;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Strength\StrengthFixture as F;

/*
| The max cards (MaxesPayload, what the coach's strength tool answers): a one-rep max only from a
| single on file (a tested max or a logged one-rep working set; the heaviest weight wins, a test
| over a logged single at the same weight), with its percentage table 40-100 %; without a single
| the heaviest set, with the caveat that it is not a max, and no table. Never an estimate.
| Warm-ups and bodyweight sets never enter a card. And the exercise history
| (ExerciseHistoryPayload): rows of the actual sets, the heaviest-set series.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    F::catalogue();
    $this->user = F::user();
    $this->actingAs($this->user);
});

function logLift(string $date, string $slug, array $sets): array
{
    return test()->postJson('/api/v1/strength/sessions', ['local_date' => $date, 'exercises' => [['exercise' => $slug, 'sets' => $sets]]])
        ->assertCreated()->json();
}

/** A tested max, written the way the demo season writes one. */
function testMax(array $input): StrengthMax
{
    return (new LibraryWriter(test()->user))->createMax($input)[0];
}

/** The maxes payload as its reader receives it. */
function maxes(): array
{
    return F::wire(MaxesPayload::build(Context::for(test()->user)));
}

function maxCard(string $slug): ?array
{
    return collect(maxes()['cards'])->firstWhere('exercise_id', $slug);
}

it('gives the heaviest set, with the caveat that it is not a one-rep max, and no table when no single is on file', function () {
    logLift('2026-06-01', 'Barbell_Bench_Press_-_Medium_Grip', [['reps' => 5, 'weight_kg' => 65], ['reps' => 5, 'weight_kg' => 70]]);
    logLift('2026-06-08', 'Barbell_Bench_Press_-_Medium_Grip', [['reps' => 1, 'weight_kg' => 90, 'kind' => 'warmup'], ['reps' => 3, 'weight_kg' => 72.5]]);

    $card = maxCard('Barbell_Bench_Press_-_Medium_Grip');
    expect($card['one_rm'])->toBeNull()                         // a warm-up single is no max
        ->and($card['percentages'])->toBe([])
        ->and($card['heavy'])->toBeNull()
        ->and($card['heaviest'])->toMatchArray(['weight_kg' => 72.5, 'reps' => 3, 'local_date' => '2026-06-08'])
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['no_single']);
});

it('reads the one-rep max from a single on file and prints 40-100 % rounded to 2,5 kg', function () {
    logLift('2026-06-01', 'Back_Squat', [['reps' => 5, 'weight_kg' => 100], ['reps' => 1, 'weight_kg' => 115]]);
    testMax(['exercise' => 'Back_Squat', 'local_date' => '2026-06-05', 'weight_kg' => 120, 'note' => 'test dan']);

    $p = maxes();
    $card = collect($p['cards'])->firstWhere('exercise_id', 'Back_Squat');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 120, 'reps' => 1, 'source' => 'tested', 'local_date' => '2026-06-05'])
        ->and($card['heaviest_differs'])->toBeFalse()
        ->and(array_column($card['percentages'], 'pct'))->toBe(range(40, 100, 5))
        ->and($card['percentages'][0])->toMatchArray(['pct' => 40, 'kg' => 47.5, 'exact_kg' => 48.0, 'heavy' => false])
        ->and($card['percentages'][12])->toMatchArray(['pct' => 100, 'kg' => 120, 'heavy' => true])
        ->and($card['percentages'][8]['plates'])->toEqual([25, 10, 2.5])   // 80 %: 96 -> 95 kg = 20 + 2 x 37,5
        ->and($card['heavy']['threshold_kg'])->toEqual(96.0)
        ->and($card['heavy']['last']['local_date'])->toBe('2026-06-05')
        ->and($card['caveats'])->toBe([]);
    expect($p['percent_steps'])->toBe(range(40, 100, 5))->and($p['key_lifts'][0])->toBe('Back_Squat');

    // a logged single heavier than the test wins (the heaviest weight, not the source)
    logLift('2026-06-12', 'Back_Squat', [['reps' => 1, 'weight_kg' => 122.5]]);
    $card = maxCard('Back_Squat');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 122.5, 'source' => 'logged'])
        ->and($card['latest_test_differs'])->toBeTrue()
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['logged_single']);
});

it('prefers a test over a logged single at the same weight and warns when a heavier set exists', function () {
    logLift('2026-06-01', 'Barbell_Deadlift', [['reps' => 1, 'weight_kg' => 140]]);
    testMax(['exercise' => 'Barbell_Deadlift', 'local_date' => '2026-05-20', 'weight_kg' => 140]);
    logLift('2026-06-10', 'Barbell_Deadlift', [['reps' => 2, 'weight_kg' => 145]]);

    $card = maxCard('Barbell_Deadlift');
    expect($card['one_rm'])->toMatchArray(['weight_kg' => 140, 'source' => 'tested'])
        ->and($card['one_rm_dates'])->toBe(['tested' => ['2026-05-20'], 'logged' => ['2026-06-01']])
        ->and($card['heaviest'])->toMatchArray(['weight_kg' => 145, 'reps' => 2])
        ->and(collect($card['caveats'])->pluck('code')->all())->toBe(['heavier_set']);
});

it('keeps bodyweight sets (null kg) off the cards and makes a card for any exercise with a tested max', function () {
    logLift('2026-06-01', 'Pullups', [['reps' => 8], ['reps' => 8]]);
    $none = maxes();
    expect($none['cards'])->toBe([])->and(collect($none['caveats'])->pluck('code'))->toContain('no_cards');

    testMax(['exercise' => 'Goblet_Squat', 'local_date' => '2026-06-02', 'weight_kg' => 40]);
    $cards = maxes()['cards'];
    expect(collect($cards)->pluck('exercise_id')->all())->toBe(['Goblet_Squat'])
        ->and($cards[0]['key_lift'])->toBeFalse()
        ->and($cards[0]['percentages'][0]['plates'])->toBeNull();   // not a barbell
});

it('writes a tested max once per client_id and refuses one in the future or without a weight', function () {
    $writer = new LibraryWriter($this->user);
    $body = ['client_id' => F::uuid(), 'exercise' => 'Back_Squat', 'local_date' => '2026-06-10', 'weight_kg' => 110];
    [$max, $created] = $writer->createMax($body);
    [$again, $createdAgain] = $writer->createMax($body);
    expect($created)->toBeTrue()
        ->and($createdAgain)->toBeFalse()
        ->and($again->id)->toBe($max->id)
        ->and($max->tested)->toBeTrue()
        ->and($max->reps)->toBe(1)
        ->and(maxCard('Back_Squat')['one_rm']['weight_kg'])->toEqual(110);
    expect(fn () => $writer->createMax(['exercise' => 'Back_Squat', 'local_date' => '2026-06-20', 'weight_kg' => 100]))
        ->toThrow(fn (StrengthError $e) => expect($e->status)->toBe(422)->and($e->extra['errors']['local_date'])->toBe(['future']));
    expect(fn () => $writer->createMax(['exercise' => 'Back_Squat', 'local_date' => '2026-06-10', 'weight_kg' => 0]))
        ->toThrow(fn (StrengthError $e) => expect($e->status)->toBe(422)->and($e->extra['errors']['weight_kg'])->toBe(['positive']));
    expect(StrengthMax::query()->count())->toBe(1);
});

it('draws an exercise\'s history as rows of actual sets and a heaviest-set series', function () {
    logLift('2026-05-25', 'Back_Squat', [['reps' => 5, 'weight_kg' => 40, 'kind' => 'warmup'], ['reps' => 5, 'weight_kg' => 90], ['reps' => 5, 'weight_kg' => 90]]);
    logLift('2026-06-01', 'Back_Squat', [['reps' => 3, 'weight_kg' => 95], ['reps' => 3, 'weight_kg' => 95], ['reps' => 3, 'weight_kg' => 95]]);
    $last = logLift('2026-06-08', 'Back_Squat', [['reps' => 8, 'weight_kg' => 80], ['reps' => 1, 'weight_kg' => 105]]);
    $book = $last['exercises'][0]['user_exercise_id'];

    $history = fn (array $query) => F::wire(ExerciseHistoryPayload::build(Context::for($this->user), UserExercise::query()->findOrFail($book), $query));
    $h = $history(['limit' => '2']);
    expect($h['sessions'])->toHaveCount(2)
        ->and($h['has_more'])->toBeTrue()
        ->and($h['sessions'][0]['local_date'])->toBe('2026-06-08')
        ->and($h['sessions'][1]['groups'][0])->toMatchArray(['count' => 3, 'reps' => 3, 'weight_kg' => 95])
        ->and($h['plot']['unit'])->toBe('kg')
        ->and($h['plot']['one_rm_kg'])->toEqual(105)
        ->and(array_column($h['series']['top'], 'value'))->toEqual([90, 95, 105])
        ->and(array_column($h['series']['reps'], 'value'))->toBe([10, 9, 9])
        ->and($h['series']['volume'][0]['value'])->toEqual(200 + 900)
        ->and($h['sessions'][0]['pct_of_max'])->toBe(100)
        ->and($h['card']['one_rm']['weight_kg'])->toEqual(105);
    $records = collect($h['records'])->keyBy('reps');
    expect($records[1]['weight_kg'])->toEqual(105)->and($records[3]['weight_kg'])->toEqual(95)->and($records[5]['weight_kg'])->toEqual(90);
    expect($history(['offset' => '2', 'limit' => '2'])['sessions'][0]['local_date'])->toBe('2026-05-25');
});
