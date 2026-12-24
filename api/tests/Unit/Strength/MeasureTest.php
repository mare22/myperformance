<?php

declare(strict_types=1);

use App\Domain\Strength\Measure;
use App\Domain\Strength\Rules;
use App\Domain\Strength\SetMath;
use Tests\Unit\Strength\Lift;

/*
| What a set and an exercise are measured in, the top set of a session and the estimate: the
| rule book's terms on the code's own metrics.
*/

it('estimates a one-rep max from sets of one to ten repetitions only', function () {
    expect(round(SetMath::estimate(140.0, 3)))->toBe(148.0)
        ->and(round(SetMath::estimate(87.5, 5), 1))->toBe(98.4)
        ->and(round(SetMath::estimate(87.5, 6), 1))->toBe(101.6)
        ->and(SetMath::estimate(160.0, 1))->toBe(160.0)
        ->and(SetMath::estimate(80.0, 10))->not->toBeNull()
        ->and(SetMath::estimate(80.0, 11))->toBeNull()
        ->and(SetMath::estimate(80.0, 0))->toBeNull();
});

it('reads a set by the first measure that fits', function () {
    $of = fn (array $set, bool $addedLoad = false) => Measure::ofSet($set, $addedLoad)?->key();

    expect($of(Lift::carry(40.0, 48.0)))->toBe('distance|loaded')
        ->and($of(Lift::carry(40.0)))->toBe('distance')
        ->and($of(Lift::hold(60.0)))->toBe('time')
        ->and($of(Lift::hold(30.0, 10.0)))->toBe('time')
        ->and($of(Lift::kg(100.0, 5)))->toBe('weight_reps|estimated')
        ->and($of(Lift::kg(100.0, 10)))->toBe('weight_reps|estimated')
        ->and($of(Lift::kg(60.0, 11)))->toBe('weight_reps')
        ->and($of(Lift::kg(20.0, 5), true))->toBe('weight_reps')
        ->and($of(Lift::reps(12)))->toBe('reps')
        ->and($of(Lift::kg(24.0, 8, perSide: true)))->toBe('weight_reps|side|estimated')
        ->and($of(Lift::set([])))->toBeNull()
        ->and($of(Lift::set(['weight_kg' => 50.0])))->toBeNull();
});

it('measures an exercise by what most of its recent working sets are', function () {
    $sessions = [
        Lift::session(100, Lift::times(9, Lift::reps(12))),
        Lift::session(30, [Lift::kg(60.0, 12), Lift::kg(60.0, 12), Lift::kg(80.0, 5)]),
        Lift::session(10, [Lift::kg(60.0, 12), Lift::kg(80.0, 5), Lift::kg(80.0, 5), Lift::kg(40.0, 5, kind: 'warmup')]),
    ];

    // day 100 is outside the 84 days; of the rest three sets are of 12 and three of 5 or fewer: a
    // tie, so the last session's commonest decides, and its warm-up is not counted
    expect(Measure::ofExercise($sessions, false, Lift::TODAY)->key())->toBe('weight_reps|estimated');

    $sessions[] = Lift::session(5, Lift::times(2, Lift::kg(60.0, 12)));
    expect(Measure::ofExercise($sessions, false, Lift::TODAY)->key())->toBe('weight_reps');
});

it('counts the sets of day 84 for the measure and none of day 85', function () {
    $lifts = Lift::session(10, Lift::times(3, Lift::kg(80.0, 5)));

    // nine unweighed sets on the last day of the two windows outnumber the three weighed ones ...
    expect(Measure::ofExercise([Lift::session(84, Lift::times(9, Lift::reps(12))), $lifts], false, Lift::TODAY)->key())->toBe('reps')
        // ... and a day earlier they are not counted at all
        ->and(Measure::ofExercise([Lift::session(85, Lift::times(9, Lift::reps(12))), $lifts], false, Lift::TODAY)->key())->toBe('weight_reps|estimated')
        // today is day 1 and counts
        ->and(Measure::ofExercise([$lifts, Lift::session(1, Lift::times(9, Lift::reps(12)))], false, Lift::TODAY)->key())->toBe('reps');
});

it('falls back to the last session with a working set when nothing is recent', function () {
    $old = [Lift::session(200, Lift::times(3, Lift::hold(45.0))), Lift::session(150, [Lift::reps(8, kind: 'warmup')])];

    expect(Measure::ofExercise($old, false, Lift::TODAY)->key())->toBe('time')
        ->and(Measure::ofExercise([], false, Lift::TODAY))->toBeNull();
});

it('keeps per-side and two-sided sets, and weighed and unweighed ones, apart', function () {
    $sessions = [Lift::session(3, [
        Lift::kg(24.0, 8, perSide: true), Lift::kg(24.0, 8, perSide: true), Lift::kg(60.0, 8), Lift::reps(20),
    ])];
    $measure = Measure::ofExercise($sessions, false, Lift::TODAY);

    expect($measure->series())->toBe('weight_reps|side')
        ->and($measure->perSide)->toBeTrue()
        ->and($measure->holds(Lift::kg(60.0, 8)))->toBeFalse()
        ->and($measure->holds(Lift::reps(20)))->toBeFalse()
        // the heavier two-sided set is another series: the top set is the per-side one
        ->and($measure->top($sessions[0]['sets'])['set']['weight_kg'])->toBe(24.0);
});

it('picks the top set of a session in the order of its measure', function () {
    $top = fn (Measure $m, array $sets) => $m->top($sets)['index'] ?? null;

    // weight and reps: most kg, then reps
    expect($top(Measure::of('weight_reps'), [Lift::kg(100.0, 5), Lift::kg(110.0, 2), Lift::kg(110.0, 3), Lift::kg(110.0, 3)]))->toBe(2)
        // unweighed: most reps
        ->and($top(Measure::of('reps'), [Lift::reps(8), Lift::reps(11), Lift::reps(9)]))->toBe(1)
        // a hold: most kg, then seconds
        ->and($top(Measure::of('time'), [Lift::hold(90.0), Lift::hold(40.0, 10.0), Lift::hold(45.0, 10.0)]))->toBe(2)
        // a carry: most kg, then metres
        ->and($top(Measure::of('distance', loaded: true), [Lift::carry(60.0, 40.0), Lift::carry(30.0, 48.0), Lift::carry(40.0, 48.0)]))->toBe(2)
        // a warm-up never leads, however heavy
        ->and($top(Measure::of('weight_reps'), [Lift::kg(120.0, 1, kind: 'warmup'), Lift::kg(100.0, 5)]))->toBe(1)
        ->and($top(Measure::of('weight_reps'), [Lift::kg(120.0, 1, kind: 'warmup')]))->toBeNull();
});

it('tints every working set that matches the top set', function () {
    $weighed = Measure::of('weight_reps', estimated: true);

    expect($weighed->leads([Lift::kg(100.0, 5, kind: 'warmup'), Lift::kg(140.0, 3), Lift::kg(140.0, 3), Lift::kg(130.0, 5)]))
        ->toBe([false, true, true, false])
        // the same weight for fewer repetitions is still the heaviest on the bar
        ->and($weighed->leads([Lift::kg(60.0, 5), Lift::kg(60.0, 5), Lift::kg(60.0, 4)]))->toBe([true, true, true])
        ->and(Measure::of('time')->leads([Lift::hold(75.0), Lift::hold(60.0), Lift::hold(75.0)]))->toBe([true, false, true])
        ->and(Measure::of('reps')->leads([Lift::reps(10), Lift::kg(20.0, 12)]))->toBe([true, false]);
});

it('names the unit an exercise is drawn in', function () {
    expect(Measure::of('weight_reps')->unit())->toBe('kg')
        ->and(Measure::of('reps')->unit())->toBe('reps')
        ->and(Measure::of('time')->unit())->toBe('s')
        ->and(Measure::of('distance')->unit())->toBe('m')
        ->and(Measure::of('distance', loaded: true)->unit())->toBe('kg')
        ->and(Measure::of('distance', loaded: true)->value(Lift::carry(40.0, 48.0)))->toBe(48.0)
        ->and(Measure::of('time')->value(Lift::hold(75.0, 10.0)))->toBe(75.0)
        ->and(Measure::of('unknown')->metric)->toBe('weight_reps');
});

it('knows an added-load exercise by its equipment or by its place on the list', function () {
    expect(Rules::addedLoad('body only', 'Pullups'))->toBeTrue()
        ->and(Rules::addedLoad('body only', null))->toBeTrue()          // a movement of the user's own
        ->and(Rules::addedLoad('other', 'Weighted_Pull_Ups'))->toBeTrue()
        ->and(Rules::addedLoad('other', 'Farmers_Walk'))->toBeFalse()
        ->and(Rules::addedLoad('barbell', 'Back_Squat'))->toBeFalse()
        ->and(Rules::addedLoad(null, null))->toBeFalse();

    // every id on the list is an exercise of the catalogue the app ships
    $catalogue = json_decode((string) file_get_contents(__DIR__.'/../../../database/catalogue/exercises.json'), true, 512, JSON_THROW_ON_ERROR);
    expect(array_diff(Rules::ADDED_LOAD, array_column($catalogue['exercises'], 'id')))->toBe([]);
});
