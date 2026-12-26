<?php

declare(strict_types=1);

use App\Domain\Strength\HardSets;
use App\Domain\Strength\Rules;
use Tests\Unit\Strength\Lift;

/*
| A hard set is one near the limit. The first three tests are the examples the rule was written
| for; then its eight clauses one by one, the typical best an unweighed set is judged against, the
| edges of the look-backs, and the exercises that give no hard set at all.
*/

/** @return list<int> hard sets per session */
function hard(array $sessions, bool $addedLoad = false, bool $band = false, bool $trains = true): array
{
    return HardSets::count($sessions, $addedLoad, $band, $trains);
}

/**
 * One session a week, oldest first and the last of them on day 8, each holding its entry of
 * $each (one set, or a list of them).
 *
 * @param  list<array<string, mixed>|list<array<string, mixed>>>  $each
 * @return list<array<string, mixed>>
 */
function weekly(array $each): array
{
    return array_map(fn (array $sets, int $i) => Lift::session(8 + 7 * (count($each) - 1 - $i), $sets), $each, array_keys($each));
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

it('cuts a single of an earlier day for a set of repetitions', function () {
    $test = Lift::session(15, [Lift::kg(50.0, 5), Lift::kg(70.0, 3), Lift::kg(85.0, 1), Lift::kg(90.0, 1), Lift::kg(100.0, 1)]);
    $fives = [Lift::kg(75.0, 5), Lift::kg(72.5, 5), Lift::kg(70.0, 5)];

    // on its own day the hundred counts in full (103.3), so the ramp up to it stays easy; a later
    // day's fives are judged against 90 % of that, 93: at 72.5 kg 3.5 more were possible, at 70 kg 4.9
    expect(HardSets::mark([$test, Lift::session(1, $fives)], false, false))
        ->toBe([[false, false, false, true, true], [true, true, false]])
        // a double is cut too; a triple says enough about repetitions to count in full
        ->and(hard([Lift::session(15, Lift::kg(100.0, 2)), Lift::session(1, $fives)]))->toBe([1, 1])
        ->and(hard([Lift::session(15, Lift::kg(100.0, 3)), Lift::session(1, $fives)]))->toBe([1, 0])
        // and a light single of a later day is judged against the hundred as it was: 7.8 left, not 3.9
        ->and(hard([$test, Lift::session(1, Lift::times(4, Lift::kg(80.0, 1)))]))->toBe([2, 0])
        // a test later on the same day is not an earlier one
        ->and(hard([Lift::session(1, $fives), Lift::session(1, Lift::kg(100.0, 1))]))->toBe([0, 1]);
});

it('gives the cut single its share at every number of repetitions', function () {
    $day = [Lift::kg(77.5, 3), Lift::kg(75.0, 3), Lift::kg(65.0, 10), Lift::kg(62.5, 10), Lift::kg(60.0, 12)];
    $after = fn (array $sets) => HardSets::mark([Lift::session(15, Lift::kg(100.0, 1)), Lift::session(1, $sets)], false, false)[1];

    expect($after($day))->toBe([true, false, true, false, false])
        // exactly four left counts: 93 / 62 allows fifteen
        ->and($after([Lift::kg(62.0, 11), Lift::kg(62.0, 10)]))->toBe([true, false])
        // the week after the test, light on purpose
        ->and($after([...Lift::times(3, Lift::kg(60.0, 5)), Lift::kg(65.0, 5), Lift::kg(70.0, 3)]))->toBe(array_fill(0, 5, false))
        // singles and doubles are judged against the hundred in full
        ->and($after([Lift::kg(80.0, 1), Lift::kg(87.5, 1), Lift::kg(85.0, 2)]))->toBe([false, false, false])
        ->and($after([Lift::kg(90.0, 1), Lift::kg(87.5, 2)]))->toBe([true, true])
        // a logged RPE still comes first
        ->and($after([Lift::kg(75.0, 5, rpe: 5.5), Lift::kg(50.0, 5, rpe: 7.0)]))->toBe([false, true]);
});

it('counts the single in full on its own day, whichever session comes first', function () {
    $fives = Lift::times(2, Lift::kg(75.0, 5));

    expect(HardSets::mark([Lift::session(1, $fives), Lift::session(1, Lift::kg(100.0, 1))], false, false))->toBe([[false, false], [true]])
        ->and(HardSets::mark([Lift::session(1, Lift::kg(100.0, 1)), Lift::session(1, $fives)], false, false))->toBe([[true], [false, false]]);
});

it('cuts a single for 42 days and leaves a heavier set of repetitions the reference', function () {
    $fives = [Lift::kg(82.5, 5), Lift::kg(80.0, 5), Lift::kg(75.0, 5), Lift::kg(60.0, 5)];

    // 90 x 5 is worth 105, more than the cut single
    expect(HardSets::mark([Lift::session(15, [Lift::kg(100.0, 1), Lift::kg(90.0, 5)]), Lift::session(1, $fives)], false, false)[1])
        ->toBe([true, false, false, false])
        ->and(hard([Lift::session(42, Lift::kg(100.0, 1)), Lift::session(1, [Lift::kg(75.0, 5), Lift::kg(60.0, 5)])]))->toBe([1, 1])
        // out of the window, a set is judged against its own day
        ->and(hard([Lift::session(43, Lift::kg(100.0, 1)), Lift::session(1, [Lift::kg(60.0, 5)])]))->toBe([1, 1])
        // a warm-up single is no reference at all
        ->and(hard([Lift::session(15, [Lift::kg(100.0, 1, kind: 'warmup'), Lift::kg(50.0, 5)]), Lift::session(1, Lift::kg(50.0, 5))]))->toBe([1, 1]);
});

it('does not take the light days between heavy ones for the measure', function () {
    // the reason the capacity is not a median: one heavy day, then three light ones
    $light = Lift::kg(70.0, 5);

    expect(hard([Lift::session(10, Lift::times(3, Lift::kg(100.0, 5))), Lift::session(8, $light), Lift::session(5, $light), Lift::session(1, [$light, $light])]))
        ->toBe([3, 0, 0, 0]);
});

it('cuts a single per side and with a band, and never looks at one of an added-load exercise', function () {
    $single = Lift::session(15, Lift::kg(40.0, 1));

    expect(hard([Lift::session(15, Lift::kg(40.0, 1, perSide: true)), Lift::session(1, [Lift::kg(30.0, 5, perSide: true), Lift::kg(27.5, 5, perSide: true)])]))->toBe([1, 1])
        ->and(HardSets::mark([$single, Lift::session(1, [Lift::reps(15), Lift::kg(30.0, 5)])], false, true)[1])->toBe([false, true])
        ->and(HardSets::mark([$single, Lift::session(1, [Lift::kg(2.5, 3), Lift::reps(10)])], true, false)[1])->toBe([true, true]);
});

it('counts repetitions past thirty as thirty', function () {
    // 40 x 20 kg counts as 30 x 20 kg, a capacity of 40 and not 46.7, so 5 x 35 kg beside it is
    // still near the limit (40.8 of its own) and 5 x 30 kg is not
    expect(hard([Lift::session(1, [Lift::kg(20.0, 40), Lift::kg(35.0, 5), Lift::kg(30.0, 5)])]))->toBe([2]);
});

it('counts every weighed set of an added-load exercise and the long unweighed ones', function () {
    $sessions = [
        Lift::session(30, [Lift::reps(10), Lift::reps(7), Lift::reps(6)]),
        Lift::session(1, [Lift::kg(5.0, 3), Lift::kg(10.0, 1), Lift::reps(10), Lift::reps(7), Lift::reps(6), Lift::reps(8, kind: 'warmup')]),
    ];

    // unweighed: ten is the most of either session, and 70 % of it is seven
    expect(hard($sessions, addedLoad: true))->toBe([2, 4]);
});

it('judges unweighed repetitions against the typical best of 182 days', function () {
    $last = Lift::session(1, [Lift::reps(12), Lift::reps(9), Lift::reps(8)]);

    // the sessions' bests are 10, 14 and 12: the middle one is twelve, and 70 % of it is 8.4
    expect(hard([Lift::session(20, Lift::reps(10)), Lift::session(10, Lift::reps(14)), $last]))->toBe([1, 1, 2])
        // a thirty 181 days before the session is one of two bests: typically 21, and 70 % of it is 14.7 ...
        ->and(hard([Lift::session(182, Lift::reps(30)), $last]))->toBe([1, 0])
        // ... and a day older it is none: the twelve is judged against itself
        ->and(hard([Lift::session(183, Lift::reps(30)), $last]))->toBe([1, 2]);
});

it('counts every band set', function () {
    $sessions = [Lift::session(5, [Lift::reps(30)]), Lift::session(1, [Lift::reps(5), Lift::reps(5), Lift::reps(5, kind: 'warmup')])];

    expect(hard($sessions, band: true))->toBe([1, 2])
        ->and(hard($sessions))->toBe([1, 0]);
});

it('judges a hold against the typical longest one at its weight or more', function () {
    $sessions = [
        Lift::session(20, [Lift::hold(60.0), Lift::hold(20.0, 10.0)]),
        Lift::session(1, [
            Lift::hold(60.0), Lift::hold(42.0), Lift::hold(41.0),
            Lift::hold(20.0, 10.0), Lift::hold(14.0, 10.0), Lift::hold(13.0, 10.0),
            Lift::hold(5.0, 20.0),
        ]),
    ];

    // unweighed: both sessions' longest is 60 s, and 70 % of it is 42; with 10 kg: 20 s in both,
    // 70 % of it is 14; the first hold at 20 kg is its own best
    expect(HardSets::mark($sessions, false, false))->toBe([[true, true], [true, true, false, true, true, false, true]]);
});

it('gives a session with no hold at that weight or more no say', function () {
    $sessions = [
        Lift::session(30, Lift::hold(100.0)),
        Lift::session(20, Lift::hold(90.0)),
        Lift::session(10, Lift::hold(30.0, 10.0)),
        Lift::session(1, [Lift::hold(30.0, 10.0), Lift::hold(21.0, 10.0), Lift::hold(20.0, 10.0), Lift::hold(45.0)]),
    ];

    // with 10 kg only the last two sessions have a best, 30 s both: 70 % of it is 21. Unweighed,
    // all four have one (100, 90, 30 and 45 s): typically 67.5 s, and 45 s is under 70 % of that
    expect(HardSets::mark($sessions, false, false))->toBe([[true], [true], [true], [true, true, false, false]]);
});

it('judges a carry by its weight, and an unweighed one by its metres', function () {
    $sessions = [
        Lift::session(20, [Lift::carry(40.0, 50.0), Lift::carry(100.0)]),
        Lift::session(1, [Lift::carry(20.0, 40.0), Lift::carry(200.0, 39.0), Lift::carry(100.0), Lift::carry(70.0), Lift::carry(69.0)]),
    ];

    // 80 % of 50 kg is 40, whatever the distance; unweighed, both sessions' farthest is 100 m,
    // and 70 % of it is 70
    expect(HardSets::mark($sessions, false, false))->toBe([[true, true], [true, false, true, true, false]]);
});

it('counts a per-side set once', function () {
    expect(hard([Lift::session(1, Lift::times(3, Lift::kg(24.0, 8, perSide: true)))]))->toBe([3]);
});

/*
| The typical best is the median of the sessions' bests, so that one odd set does not decide.
*/

it('keeps the ordinary sets hard after a day\'s total was written as one set', function () {
    $ordinary = fn (int $reps) => Lift::times(4, Lift::reps($reps));
    $before = weekly([$ordinary(6), $ordinary(5), $ordinary(7), $ordinary(6), Lift::reps(80), $ordinary(5), $ordinary(5), $ordinary(8), $ordinary(6)]);
    $last = Lift::session(1, [Lift::reps(6), Lift::reps(6), Lift::reps(8), Lift::reps(8)]);

    // the bests are 6, 5, 7, 6, 80, 5, 5, 8, 6 and 8: typically six (5.5 on the second day), so a
    // set is hard from 4.2 up, before the eighty and after it, and the eighty on its own day
    expect(hard([...$before, $last], addedLoad: true))->toBe([4, 4, 4, 4, 1, 4, 4, 4, 4, 4])
        // twenty sets of three, the day after the eighty or today, are many and none of them near the limit
        ->and(hard([...array_slice($before, 0, 5), Lift::session(35, Lift::times(20, Lift::reps(3))), ...array_slice($before, 5), $last], addedLoad: true))
        ->toBe([4, 4, 4, 4, 1, 0, 4, 4, 4, 4, 4])
        ->and(hard([...$before, Lift::session(1, Lift::times(20, Lift::reps(3)))], addedLoad: true)[9])->toBe(0);
});

it('keeps the ordinary sets hard after one test of the maximum', function () {
    $before = weekly([Lift::reps(15), Lift::reps(10), Lift::reps(10), Lift::reps(30), Lift::reps(12), Lift::reps(15)]);

    // the bests are 15, 10, 10, 30, 12, 15 and 10: typically twelve, and 70 % of it is 8.4
    expect(hard([...$before, Lift::session(1, Lift::times(7, Lift::reps(10)))], addedLoad: true))->toBe([1, 1, 1, 1, 1, 1, 7]);
});

it('takes the mean of the middle two of an even number of sessions', function () {
    $sessions = [...weekly([Lift::reps(100), Lift::reps(25), Lift::reps(24)]), Lift::session(1, Lift::times(4, Lift::reps(25)))];

    // of 24, 25, 25 and 100 the middle two are 25 and 25: a set is hard from 17.5 up. The second
    // session has only the hundred beside it: typically 62.5, and 25 is under 70 % of that
    expect(hard($sessions))->toBe([1, 0, 1, 4])
        // eleven is over 70 % of the 15.5 between twenty and eleven, ten under 70 % of the 15 between twenty and ten
        ->and(hard([Lift::session(8, Lift::reps(20)), Lift::session(1, Lift::reps(11))]))->toBe([1, 1])
        ->and(hard([Lift::session(8, Lift::reps(20)), Lift::session(1, Lift::reps(10))]))->toBe([1, 0]);
});

it('follows a steady progression', function () {
    $before = weekly([Lift::reps(5), Lift::reps(6), Lift::reps(7), Lift::reps(8), Lift::reps(9)]);

    // the bests are 5 to 10, typically 7.5: the tens are hard, and a set of three is under the 5.25
    expect(HardSets::mark([...$before, Lift::session(1, [Lift::reps(10), Lift::reps(10), Lift::reps(3)])], false, false))
        ->toBe([[true], [true], [true], [true], [true], [true, true, false]]);
});

it('keeps the ordinary holds hard after one long hold', function () {
    $ordinary = Lift::times(4, Lift::hold(30.0));
    $before = weekly([$ordinary, $ordinary, $ordinary, Lift::hold(120.0), $ordinary, $ordinary]);

    // the longest of each session is 30 s six times and 120 s once: typically 30 s, and 70 % of it is 21
    expect(HardSets::mark([...$before, Lift::session(1, [...Lift::times(5, Lift::hold(30.0)), Lift::hold(10.0)])], false, false)[6])
        ->toBe([true, true, true, true, true, false])
        ->and(hard($before))->toBe([4, 4, 4, 1, 4, 4]);
});

it('keeps the ordinary unweighed carries hard after one long carry', function () {
    $before = weekly([Lift::carry(100.0), Lift::carry(100.0), Lift::carry(1000.0), Lift::carry(100.0)]);

    // typically 100 m: 70 m is hard, 69 m is not
    expect(HardSets::mark([...$before, Lift::session(1, [Lift::carry(100.0), Lift::carry(70.0), Lift::carry(69.0)])], false, false)[4])
        ->toBe([true, true, false]);
});

it('judges the first session of an exercise against itself', function () {
    expect(HardSets::mark([Lift::session(1, [Lift::reps(10), Lift::reps(7), Lift::reps(6)])], false, false))->toBe([[true, true, false]])
        ->and(HardSets::mark([Lift::session(1, [Lift::hold(60.0), Lift::hold(42.0), Lift::hold(41.0)])], false, false))->toBe([[true, true, false]])
        ->and(HardSets::mark([Lift::session(1, [Lift::carry(100.0), Lift::carry(70.0), Lift::carry(69.0)])], false, false))->toBe([[true, true, false]]);
});

it('lets unweighed repetitions count again once the last weighed set is 182 days back', function () {
    $air = [Lift::reps(10), Lift::reps(10)];

    // a weighed set 181 days before the session is still "the real one": the air squats are none
    expect(hard([Lift::session(182, Lift::kg(60.0, 5)), Lift::session(1, $air)]))->toBe([1, 0])
        // a day older and the exercise is done unweighed: each set against the ten of its own session
        ->and(hard([Lift::session(183, Lift::kg(60.0, 5)), Lift::session(1, $air)]))->toBe([1, 2]);
});

it('looks back 182 days for the holds and the carries, not a day more', function () {
    $hold = [Lift::hold(50.0)];
    $loaded = [Lift::carry(20.0, 70.0)];
    $unloaded = [Lift::carry(50.0)];

    // 50 s is under 70 % of the 75 s between 100 s and 50 s, 70 kg under 80 % of 100 kg, 50 m
    // under 70 % of the 75 m between 100 m and 50 m
    expect(hard([Lift::session(182, Lift::hold(100.0)), Lift::session(1, $hold)]))->toBe([1, 0])
        ->and(hard([Lift::session(183, Lift::hold(100.0)), Lift::session(1, $hold)]))->toBe([1, 1])
        ->and(hard([Lift::session(182, Lift::carry(20.0, 100.0)), Lift::session(1, $loaded)]))->toBe([1, 0])
        ->and(hard([Lift::session(183, Lift::carry(20.0, 100.0)), Lift::session(1, $loaded)]))->toBe([1, 1])
        ->and(hard([Lift::session(182, Lift::carry(100.0)), Lift::session(1, $unloaded)]))->toBe([1, 0])
        ->and(hard([Lift::session(183, Lift::carry(100.0)), Lift::session(1, $unloaded)]))->toBe([1, 1]);
});

it('reads a band exercise that is also done with weight as any weighed exercise', function () {
    $sessions = [
        Lift::session(10, Lift::times(2, Lift::kg(20.0, 10))),
        Lift::session(1, [Lift::reps(15), Lift::reps(15), Lift::kg(20.0, 10), Lift::kg(10.0, 10)]),
    ];

    // its unweighed sets are the ones before the real ones (never), and a weighed set is judged
    // by what the weight allows: ten at 20 kg is the limit, ten at 10 kg leaves forty
    expect(HardSets::mark($sessions, false, true))->toBe([[true, true], [false, false, true, false]])
        // without a weighed set on file every band set counts
        ->and(hard([Lift::session(1, [Lift::reps(15), Lift::reps(15)])], band: true))->toBe([2]);
});

it('counts no hold of no seconds and no carry over no metres', function () {
    $sets = [Lift::hold(0.0), Lift::hold(0.0, 10.0), Lift::carry(0.0), Lift::carry(0.0, 50.0)];

    expect(HardSets::mark([Lift::session(1, $sets)], false, false))->toBe([[false, false, false, false]])
        // beside real ones too
        ->and(HardSets::mark([Lift::session(1, [Lift::hold(0.0), Lift::hold(30.0), Lift::carry(0.0, 50.0), Lift::carry(20.0, 50.0)])], false, false))
        ->toBe([[false, true, false, true]]);
});

it('takes no hold of no seconds and no carry over no metres for a session\'s best', function () {
    // two sessions that were not done leave the two real ones: 30 is under 70 % of the 45 between 60 and 30
    expect(hard([Lift::session(30, Lift::hold(0.0)), Lift::session(20, Lift::hold(0.0)), Lift::session(10, Lift::hold(60.0)), Lift::session(1, Lift::hold(30.0))]))
        ->toBe([0, 0, 1, 0])
        ->and(hard([Lift::session(30, Lift::carry(0.0)), Lift::session(20, Lift::carry(0.0)), Lift::session(10, Lift::carry(60.0)), Lift::session(1, Lift::carry(30.0))]))
        ->toBe([0, 0, 1, 0]);
});

it('gives no hard set to an exercise that trains no muscle near its limit', function (?string $pattern, ?string $category, bool $trains) {
    $sessions = [
        Lift::session(8, [Lift::hold(30.0), Lift::hold(30.0), Lift::hold(30.0)]),
        Lift::session(1, [Lift::hold(45.0), Lift::carry(2000.0), Lift::reps(100), Lift::reps(20, rpe: 9.0)]),
    ];

    expect(Rules::trainsMuscles($pattern, $category))->toBe($trains)
        ->and(hard($sessions, trains: Rules::trainsMuscles($pattern, $category)))->toBe($trains ? [3, 4] : [0, 0])
        // one flag per set either way
        ->and(HardSets::mark($sessions, false, false, Rules::trainsMuscles($pattern, $category))[1])->toHaveCount(4);
})->with([
    'a stretch, by its pattern' => ['stretching', 'stretching', false],
    'a stretch of the user\'s own (a pattern, no category)' => ['stretching', null, false],
    'cardio under a leg pattern' => ['legs', 'cardio', false],
    'cardio under the hip pattern' => ['hinge', 'cardio', false],
    'cardio under the squat pattern' => ['squat', 'cardio', false],
    'a lift under the same leg pattern' => ['legs', 'strength', true],
    'a hold that is no stretch' => ['core', 'strength', true],
    'a movement of the user\'s own, with neither' => [null, null, true],
]);

it('finds the stretches and the cardio of the shipped catalogue, and nothing else', function () {
    $catalogue = json_decode((string) file_get_contents(__DIR__.'/../../../database/catalogue/exercises.json'), true, 512, JSON_THROW_ON_ERROR);
    $out = array_values(array_filter($catalogue['exercises'], fn (array $e) => ! Rules::trainsMuscles($e['pattern'] ?? null, $e['category'] ?? null)));
    $by = array_count_values(array_map(fn (array $e) => in_array($e['pattern'], Rules::NO_HARD_SET_PATTERNS, true) ? 'pattern '.$e['pattern'] : 'category '.$e['category'], $out));
    ksort($by);

    expect($by)->toBe(['category cardio' => 15, 'pattern stretching' => 123])
        // every stretch of the catalogue is one by its pattern: its category adds none
        ->and(count(array_filter($catalogue['exercises'], fn (array $e) => ($e['category'] ?? null) === 'stretching')))->toBe(123)
        // cardio is no pattern: its rows sit under the patterns of the lifts
        ->and(array_values(array_unique(array_column(array_filter($out, fn (array $e) => $e['category'] === 'cardio'), 'pattern'))))->toEqualCanonicalizing(['legs', 'hinge', 'squat']);
});
