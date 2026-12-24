<?php

declare(strict_types=1);

use App\Domain\Strength\HardSets;
use Tests\Unit\Strength\Lift;

/*
| A hard set is one near the limit. The first three tests are the examples the rule was written
| for; the rest are its eight clauses one by one.
*/

/** @return list<int> hard sets per session */
function hard(array $sessions, bool $addedLoad = false, bool $band = false): array
{
    return HardSets::count($sessions, $addedLoad, $band);
}

it('counts none of ten unloaded squats by someone who squats with a bar', function () {
    $sessions = [
        Lift::session(20, Lift::times(5, Lift::kg(80.0, 5))),
        Lift::session(3, [Lift::reps(10)]),
        // ... and none of the air squats before the real ones
        Lift::session(1, [Lift::reps(10), Lift::reps(10), ...Lift::times(5, Lift::kg(80.0, 5))]),
    ];

    expect(hard($sessions))->toBe([5, 0, 5]);
});

it('counts all five of 5 x 5 x 80 kg near the limit', function () {
    expect(hard([Lift::session(1, Lift::times(5, Lift::kg(80.0, 5)))]))->toBe([5]);
});

it('counts only the last few of a ladder of ten sets, five kilos more each time', function () {
    $ladder = array_map(fn (int $i) => Lift::kg(40.0 + 5 * $i, 5), range(0, 9));
    $flags = HardSets::mark([Lift::session(1, $ladder)], false, false)[0];

    // the capacity is 85 x (1 + 5/30) = 99.2: at 80 kg that allows seven, at 75 kg nearly ten
    expect($flags)->toBe([false, false, false, false, false, false, false, false, true, true]);
});

it('never counts a warm-up and believes a logged RPE', function () {
    $sets = [
        Lift::kg(100.0, 5, kind: 'warmup'),
        Lift::kg(100.0, 5, kind: 'warmup', rpe: 9.0),
        Lift::kg(100.0, 5, rpe: 5.5),
        Lift::kg(60.0, 5, rpe: 6.0),
        Lift::kg(100.0, 5),
        Lift::reps(3, rpe: 8.0),
    ];

    expect(HardSets::mark([Lift::session(1, $sets)], false, false)[0])->toBe([false, false, false, true, true, true]);
});

it('judges a weighed set against the best of the 42 days ending on its session', function () {
    $light = Lift::times(3, Lift::kg(60.0, 5));

    // 5 x 60 leaves far more than four when 5 x 100 was done 41 days earlier ...
    expect(hard([Lift::session(42, Lift::kg(100.0, 5)), Lift::session(1, $light)]))->toBe([1, 0])
        // ... and is judged against itself once that set is 42 days back
        ->and(hard([Lift::session(43, Lift::kg(100.0, 5)), Lift::session(1, $light)]))->toBe([1, 3])
        // a later, heavier session changes nothing about an earlier one
        ->and(hard([Lift::session(10, $light), Lift::session(1, Lift::kg(100.0, 5))]))->toBe([3, 1]);
});

it('counts repetitions past thirty as thirty', function () {
    // 40 x 20 kg counts as 30 x 20 kg, a capacity of 40 and not 46.7, so 5 x 35 kg beside it is
    // still near the limit (40.8 of its own) and 5 x 30 kg is not
    expect(hard([Lift::session(1, [Lift::kg(20.0, 40), Lift::kg(35.0, 5), Lift::kg(30.0, 5)])]))->toBe([2]);
});

it('counts every weighed set of an added-load exercise and the long unweighed ones', function () {
    $sessions = [
        Lift::session(30, [Lift::reps(10), Lift::reps(7), Lift::reps(6)]),
        Lift::session(1, [Lift::kg(5.0, 3), Lift::kg(10.0, 1), Lift::reps(7), Lift::reps(6), Lift::reps(8, kind: 'warmup')]),
    ];

    // unweighed: 70 % of the ten is seven
    expect(hard($sessions, addedLoad: true))->toBe([2, 3]);
});

it('judges unweighed repetitions against the most in 182 days', function () {
    $sessions = [Lift::session(183, Lift::reps(30)), Lift::session(1, [Lift::reps(12), Lift::reps(9), Lift::reps(8)])];

    // the thirty is too old to count: twelve is the most, and 70 % of it is 8.4
    expect(hard($sessions))->toBe([1, 2])
        ->and(hard([Lift::session(182, Lift::reps(30)), $sessions[1]]))->toBe([1, 0]);
});

it('counts every band set', function () {
    $sessions = [Lift::session(5, [Lift::reps(30)]), Lift::session(1, [Lift::reps(5), Lift::reps(5), Lift::reps(5, kind: 'warmup')])];

    expect(hard($sessions, band: true))->toBe([1, 2])
        ->and(hard($sessions))->toBe([1, 0]);
});

it('judges a hold against the longest one at its weight or more', function () {
    $sessions = [
        Lift::session(20, [Lift::hold(60.0), Lift::hold(20.0, 10.0)]),
        Lift::session(1, [Lift::hold(42.0), Lift::hold(41.0), Lift::hold(14.0, 10.0), Lift::hold(13.0, 10.0), Lift::hold(5.0, 20.0)]),
    ];

    // unweighed: 70 % of 60 s is 42; with 10 kg: 70 % of 20 s is 14; the first hold at 20 kg is its own best
    expect(HardSets::mark($sessions, false, false))->toBe([[true, true], [true, false, true, false, true]]);
});

it('judges a carry by its weight, and an unweighed one by its metres', function () {
    $sessions = [
        Lift::session(20, [Lift::carry(40.0, 50.0), Lift::carry(100.0)]),
        Lift::session(1, [Lift::carry(20.0, 40.0), Lift::carry(200.0, 39.0), Lift::carry(70.0), Lift::carry(69.0)]),
    ];

    // 80 % of 50 kg is 40, whatever the distance; 70 % of 100 m is 70
    expect(HardSets::mark($sessions, false, false))->toBe([[true, true], [true, false, true, false]]);
});

it('counts a per-side set once', function () {
    expect(hard([Lift::session(1, Lift::times(3, Lift::kg(24.0, 8, perSide: true)))]))->toBe([3]);
});
