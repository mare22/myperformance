<?php

declare(strict_types=1);

use App\Domain\Strength\HardSets;
use App\Domain\Strength\Rules;
use Tests\Unit\Strength\Lift;

/*
| A hard set is one near the limit. The first three tests are the examples the rule was written
| for; then its eight clauses one by one, the edges of its look-backs, and the exercises that give
| no hard set at all.
*/

/** @return list<int> hard sets per session */
function hard(array $sessions, bool $addedLoad = false, bool $band = false, bool $trains = true): array
{
    return HardSets::count($sessions, $addedLoad, $band, $trains);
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

it('lets unweighed repetitions count again once the last weighed set is 182 days back', function () {
    $air = [Lift::reps(10), Lift::reps(10)];

    // a weighed set 181 days before the session is still "the real one": the air squats are none
    expect(hard([Lift::session(182, Lift::kg(60.0, 5)), Lift::session(1, $air)]))->toBe([1, 0])
        // a day older and the exercise is done unweighed: each set against the most of them
        ->and(hard([Lift::session(183, Lift::kg(60.0, 5)), Lift::session(1, $air)]))->toBe([1, 2]);
});

it('looks back 182 days for the longest hold and for the best carry, not a day more', function () {
    $hold = [Lift::hold(60.0)];
    $loaded = [Lift::carry(20.0, 70.0)];
    $unloaded = [Lift::carry(60.0)];

    // 60 s is under 70 % of 100 s, 70 kg under 80 % of 100 kg, 60 m under 70 % of 100 m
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
    'a stretch, by its pattern' => ['istezanje', 'stretching', false],
    'a stretch of the user\'s own (a pattern, no category)' => ['istezanje', null, false],
    'cardio under a leg pattern' => ['noge', 'cardio', false],
    'cardio under the hip pattern' => ['kuk', 'cardio', false],
    'cardio under the squat pattern' => ['cucanj', 'cardio', false],
    'a lift under the same leg pattern' => ['noge', 'strength', true],
    'a hold that is no stretch' => ['trup', 'strength', true],
    'a movement of the user\'s own, with neither' => [null, null, true],
]);

it('finds the stretches and the cardio of the shipped catalogue, and nothing else', function () {
    $catalogue = json_decode((string) file_get_contents(__DIR__.'/../../../database/catalogue/exercises.json'), true, 512, JSON_THROW_ON_ERROR);
    $out = array_values(array_filter($catalogue['exercises'], fn (array $e) => ! Rules::trainsMuscles($e['pattern'] ?? null, $e['category'] ?? null)));
    $by = array_count_values(array_map(fn (array $e) => in_array($e['pattern'], Rules::NO_HARD_SET_PATTERNS, true) ? 'pattern '.$e['pattern'] : 'category '.$e['category'], $out));
    ksort($by);

    expect($by)->toBe(['category cardio' => 15, 'pattern istezanje' => 123])
        // every stretch of the catalogue is one by its pattern: its category adds none
        ->and(count(array_filter($catalogue['exercises'], fn (array $e) => ($e['category'] ?? null) === 'stretching')))->toBe(123)
        // cardio is no pattern: its rows sit under the patterns of the lifts
        ->and(array_values(array_unique(array_column(array_filter($out, fn (array $e) => $e['category'] === 'cardio'), 'pattern'))))->toEqualCanonicalizing(['noge', 'kuk', 'cucanj']);
});
