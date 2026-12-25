<?php

declare(strict_types=1);

use App\Domain\Strength\Direction;
use App\Domain\Strength\Measure;
use Tests\Unit\Strength\Lift;

/*
| Up, level or down: the last 42 days against the 42 before, with the rule book's own examples.
| `Lift::window(n, sets)` is n sessions each holding those sets.
*/

function estimated(array $before, array $now, array $beforeMaxes = [], array $nowMaxes = []): ?string
{
    return Direction::of(Measure::of('weight_reps', estimated: true), $before, $now, $beforeMaxes, $nowMaxes);
}

it('reads the rule book\'s four lifts', function () {
    // bench: 5 x 87.5 (98.4) then 6 x 87.5 (101.6) in four sessions, +3.2 %
    expect(estimated(Lift::window(2, Lift::kg(87.5, 5)), Lift::window(4, Lift::kg(87.5, 6))))->toBe('up')
        // deadlift: 3 x 150 then 3 x 130, 13 % less at the same three
        ->and(estimated(Lift::window(2, Lift::kg(150.0, 3)), Lift::window(4, Lift::kg(130.0, 3))))->toBe('down')
        // squat: 5 x 110 then 5 x 90 in three sessions
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(3, Lift::kg(90.0, 5))))->toBe('down')
        // front squat: two sessions before, one now
        ->and(estimated(Lift::window(2, Lift::kg(80.0, 5)), Lift::window(1, Lift::kg(80.0, 5))))->toBeNull()
        ->and(estimated(Lift::window(1, Lift::kg(80.0, 5)), Lift::window(4, Lift::kg(90.0, 5))))->toBeNull();
});

it('says down only at a repetition count both windows share', function () {
    // 160 x 1, then six weeks of 140 x 3: -7.4 %, no shared count
    expect(estimated(Lift::window(2, Lift::kg(160.0, 1)), Lift::window(6, Lift::kg(140.0, 3))))->toBe('level')
        // ... and still level when the window before also had 140 x 3
        ->and(estimated([[Lift::kg(160.0, 1)], [Lift::kg(140.0, 3)]], Lift::window(6, Lift::kg(140.0, 3))))->toBe('level')
        // 140 x 5, then 120 x 8: -5.4 %, no shared count
        ->and(estimated(Lift::window(2, Lift::kg(140.0, 5)), Lift::window(6, Lift::kg(120.0, 8))))->toBe('level')
        // 110 x 5, then weekly 90 x 5: -18 % on both
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(6, Lift::kg(90.0, 5))))->toBe('down')
        // 110 x 5 to 100 x 3 shares nothing
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(3, Lift::kg(100.0, 3))))->toBe('level')
        // the price of the rule: the same five at 5 % less or more is down, because less was lifted
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(6, Lift::kg(100.0, 5))))->toBe('down');
});

it('compares only each session\'s top set, so an unmarked warm-up fakes no shared count', function () {
    $eights = [Lift::kg(100.0, 5), Lift::kg(120.0, 8), Lift::kg(120.0, 8)];

    expect(estimated(Lift::window(2, Lift::kg(140.0, 5)), Lift::window(6, $eights)))->toBe('level');
});

it('needs every shared count to be lighter', function () {
    $before = [[Lift::kg(110.0, 5)], [Lift::kg(120.0, 3)]];
    $now = [[Lift::kg(90.0, 5)], [Lift::kg(90.0, 5)], [Lift::kg(118.0, 3)]];

    // the best estimate of the last window (118 x 3, 124.9) is within 5 % of 127.1: level
    expect(estimated($before, $now))->toBe('level');

    $before = [[Lift::kg(110.0, 5)], [Lift::kg(130.0, 3)]];
    // 137.6 before; now 124.9 is 9 % less, the fives are 18 % lighter, the threes 9 %: down
    expect(estimated($before, $now))->toBe('down');

    // the threes 14 % lighter (127.1 against 148.2) but the fives within 5 %: not every count fell
    $before = [[Lift::kg(140.0, 3)], [Lift::kg(100.0, 5)]];
    $now = [[Lift::kg(98.0, 5)], [Lift::kg(98.0, 5)], [Lift::kg(98.0, 5)], [Lift::kg(120.0, 3)]];
    expect(estimated($before, $now))->toBe('level');
});

it('gives no answer, not level, to a fall seen in fewer than three sessions', function () {
    // 5 x 110 then 5 x 90: down with three sessions, nothing to say with two
    expect(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(3, Lift::kg(90.0, 5))))->toBe('down')
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(2, Lift::kg(90.0, 5))))->toBeNull()
        // two sessions are enough for the other two answers
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(2, Lift::kg(110.0, 5))))->toBe('level')
        ->and(estimated(Lift::window(2, Lift::kg(110.0, 5)), Lift::window(2, Lift::kg(115.0, 5))))->toBe('up')
        // and a fall that is no "down" (no shared count) stays level with two
        ->and(estimated(Lift::window(2, Lift::kg(160.0, 1)), Lift::window(2, Lift::kg(140.0, 3))))->toBe('level');

    // the same in every other measure
    $two = fn (Measure $measure, array $before, array $now) => Direction::of($measure, Lift::window(2, $before), Lift::window(2, $now));
    expect($two(Measure::of('weight_reps'), Lift::kg(40.0, 12), Lift::kg(40.0, 10)))->toBeNull()
        ->and($two(Measure::of('weight_reps'), Lift::kg(40.0, 12), Lift::kg(40.0, 12)))->toBe('level')
        ->and($two(Measure::of('reps'), Lift::reps(10), Lift::reps(8)))->toBeNull()
        ->and($two(Measure::of('reps'), Lift::reps(10), Lift::reps(9)))->toBe('level')
        ->and($two(Measure::of('time'), Lift::hold(60.0), Lift::hold(50.0)))->toBeNull()
        ->and($two(Measure::of('time'), Lift::hold(60.0), Lift::hold(55.0)))->toBe('level')
        ->and($two(Measure::of('distance', loaded: true), Lift::carry(40.0, 48.0), Lift::carry(40.0, 40.0)))->toBeNull()
        ->and($two(Measure::of('distance', loaded: true), Lift::carry(40.0, 48.0), Lift::carry(40.0, 48.0)))->toBe('level')
        ->and($two(Measure::of('distance'), Lift::carry(100.0), Lift::carry(90.0)))->toBeNull();
});

it('says up for more weight at the same repetitions, however little', function () {
    // 5 x 101 after 5 x 100 is +1 % on the estimate, under the 2.5 %, but more on the bar
    expect(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(101.0, 5))))->toBe('up')
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(101.0, 4))))->toBe('level')
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(100.0, 5))))->toBe('level')
        // one good set among the last window's is enough
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), [[Lift::kg(90.0, 5)], [Lift::kg(90.0, 5)], [Lift::kg(100.0, 6)]]))->toBe('up');
});

it('counts a max on file as a set for the estimate, never as a session', function () {
    $single = [Lift::kg(130.0, 1)];

    // against a tested 130 before, 5 x 105 (118.1) is no rise
    expect(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(105.0, 5)), $single))->toBe('level')
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(105.0, 5))))->toBe('up')
        // a tested single in the last window is a rise
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(2, Lift::kg(100.0, 5)), [], $single))->toBe('up')
        // but it does not make a second session
        ->and(estimated(Lift::window(2, Lift::kg(100.0, 5)), Lift::window(1, Lift::kg(100.0, 5)), [], $single))->toBeNull();
});

it('reads a weighed set of more than ten repetitions by its kilograms and repetitions', function () {
    $measure = Measure::of('weight_reps');
    $of = fn (array $now, int $sessions = 3) => Direction::of($measure, Lift::window(2, Lift::kg(40.0, 12)), Lift::window($sessions, $now));

    expect($of(Lift::kg(40.0, 13)))->toBe('up')          // its kg and one more repetition
        ->and($of(Lift::kg(42.5, 10)))->toBe('up')       // more kg with at most two fewer
        ->and($of(Lift::kg(42.5, 9)))->toBe('level')
        ->and($of(Lift::kg(40.0, 12)))->toBe('level')
        ->and($of(Lift::kg(40.0, 11)))->toBe('level')
        ->and($of(Lift::kg(40.0, 10)))->toBe('down')     // the same kg and two fewer
        ->and($of(Lift::kg(38.0, 12)))->toBe('down')     // 5 % less kg without more repetitions
        ->and($of(Lift::kg(38.0, 13)))->toBe('level')
        ->and($of(Lift::kg(39.0, 12)))->toBe('level')
        ->and($of(Lift::kg(40.0, 10), 2))->toBeNull()    // two sessions are too few to say down, and it is not level
        ->and(Direction::of($measure, Lift::window(1, Lift::kg(40.0, 12)), Lift::window(3, Lift::kg(40.0, 13))))->toBeNull();
});

it('reads unweighed repetitions', function () {
    $measure = Measure::of('reps');
    $of = fn (int $before, int $now, int $sessions = 3) => Direction::of($measure, Lift::window(2, Lift::reps($before)), Lift::window($sessions, Lift::reps($now)));

    expect($of(10, 11))->toBe('up')
        ->and($of(10, 10))->toBe('level')
        ->and($of(10, 9))->toBe('level')
        ->and($of(10, 8))->toBe('down')       // two fewer (10 % would be one)
        ->and($of(30, 28))->toBe('level')     // 10 % of thirty is three
        ->and($of(30, 27))->toBe('down')
        ->and($of(10, 8, 2))->toBeNull();     // a fall in two sessions is no answer
});

it('reads a hold at the weight of the best one before, or more', function () {
    $measure = Measure::of('time');
    $of = fn (array $before, array $now) => Direction::of($measure, Lift::window(2, $before), Lift::window(3, $now));

    expect($of(Lift::hold(60.0), Lift::hold(65.0)))->toBe('up')            // five seconds (5 % would be three)
        ->and($of(Lift::hold(60.0), Lift::hold(64.0)))->toBe('level')
        ->and($of(Lift::hold(120.0), Lift::hold(125.0)))->toBe('level')    // 5 % of two minutes is six
        ->and($of(Lift::hold(120.0), Lift::hold(126.0)))->toBe('up')
        ->and($of(Lift::hold(60.0), Lift::hold(50.0)))->toBe('down')       // ten seconds
        ->and($of(Lift::hold(60.0), Lift::hold(51.0)))->toBe('level')
        ->and($of(Lift::hold(120.0), Lift::hold(109.0)))->toBe('level')    // 10 % of two minutes is twelve
        ->and($of(Lift::hold(120.0), Lift::hold(108.0)))->toBe('down')
        // a weighted hold before: only holds with that weight or more are compared
        ->and($of(Lift::hold(60.0, 10.0), [Lift::hold(90.0), Lift::hold(66.0, 10.0)]))->toBe('up')
        ->and($of(Lift::hold(60.0, 10.0), Lift::hold(120.0)))->toBe('level');
});

it('reads a carry by its kilograms and metres', function () {
    $measure = Measure::of('distance', loaded: true);
    $of = fn (array $now) => Direction::of($measure, Lift::window(2, Lift::carry(40.0, 48.0)), Lift::window(3, $now));

    expect($of(Lift::carry(40.0, 56.0)))->toBe('up')        // more kg over the same metres
        ->and($of(Lift::carry(30.0, 56.0)))->toBe('level')  // more kg, but not as far
        ->and($of(Lift::carry(44.0, 48.0)))->toBe('up')     // 10 % more metres at its kg
        ->and($of(Lift::carry(43.0, 48.0)))->toBe('level')
        ->and($of(Lift::carry(40.0, 40.0)))->toBe('down')   // less kg and no farther
        ->and($of(Lift::carry(50.0, 40.0)))->toBe('level')  // less kg, farther
        ->and($of(Lift::carry(36.0, 48.0)))->toBe('down')   // 10 % fewer metres at the same kg
        ->and($of(Lift::carry(37.0, 48.0)))->toBe('level');

    // an unweighed carry is its metres
    $plain = Measure::of('distance');
    expect(Direction::of($plain, Lift::window(2, Lift::carry(100.0)), Lift::window(3, Lift::carry(110.0))))->toBe('up')
        ->and(Direction::of($plain, Lift::window(2, Lift::carry(100.0)), Lift::window(3, Lift::carry(90.0))))->toBe('down');
});

/** Unweighed sessions of one set each, by the set's value: repetitions, seconds or metres. */
function bests(string $metric, array $before, array $now): ?string
{
    $sessions = fn (array $values) => array_map(fn (int $value) => [match ($metric) {
        'reps' => Lift::reps($value),
        'time' => Lift::hold((float) $value),
        'distance' => Lift::carry((float) $value),
    }], $values);

    return Direction::of(Measure::of($metric), $sessions($before), $sessions($now));
}

it('does not call ordinary sessions a fall because of one odd set before them', function () {
    // a day's total written as one set: the typical best is 6 before and 5.5 now
    expect(bests('reps', [6, 5, 7, 6, 80], [5, 5, 8, 6]))->toBe('level')
        // one test of the maximum: 12.5, then 12
        ->and(bests('reps', [15, 10, 10, 30], [12, 15, 10]))->toBe('level')
        // one long hold and one long carry
        ->and(bests('time', [30, 30, 120], [30, 30, 30]))->toBe('level')
        ->and(bests('distance', [100, 100, 1000], [100, 100, 100]))->toBe('level')
        // it is no fall with two sessions either, so it is level there too and not "too few to say"
        ->and(bests('reps', [6, 5, 7, 6, 80], [5, 6]))->toBe('level');
});

it('still calls it down when the typical best fell as well', function () {
    expect(bests('reps', [10, 11, 10], [7, 8, 7]))->toBe('down')
        ->and(bests('time', [60, 60, 62], [45, 48, 45]))->toBe('down')
        ->and(bests('distance', [100, 100, 105], [80, 85, 80]))->toBe('down')
        // an odd set before does not hide a real fall: 10 then 7
        ->and(bests('reps', [10, 11, 10, 9, 80], [7, 8, 7]))->toBe('down')
        // and a fall seen in two sessions is still no answer
        ->and(bests('reps', [10, 11, 10], [7, 8]))->toBeNull();
});

it('does not call it down on the typical best alone', function () {
    // two weak sessions of three, and one as good as ever
    expect(bests('reps', [12, 12, 12], [12, 8, 8]))->toBe('level')
        ->and(bests('time', [60, 60, 60], [60, 40, 40]))->toBe('level')
        ->and(bests('distance', [100, 100, 100], [100, 60, 60]))->toBe('level');
});

it('asks the typical best for the same margin as the best', function () {
    // the best falls by enough in every line; the typical best by just enough, then by just too little
    expect(bests('reps', [10, 10, 12], [8, 8, 10]))->toBe('down')               // two fewer
        ->and(bests('reps', [10, 10, 12], [9, 9, 10]))->toBe('level')
        ->and(bests('reps', [30, 30, 40], [27, 27, 30]))->toBe('down')          // 10 % of thirty is three
        ->and(bests('reps', [30, 30, 40], [28, 28, 30]))->toBe('level')
        ->and(bests('time', [60, 60, 80], [50, 50, 60]))->toBe('down')          // ten seconds
        ->and(bests('time', [60, 60, 80], [51, 51, 60]))->toBe('level')
        ->and(bests('time', [120, 120, 150], [108, 108, 120]))->toBe('down')    // 10 % of two minutes is twelve
        ->and(bests('time', [120, 120, 150], [109, 109, 120]))->toBe('level')
        ->and(bests('distance', [100, 100, 150], [90, 90, 100]))->toBe('down')  // 10 %
        ->and(bests('distance', [100, 100, 150], [91, 91, 100]))->toBe('level');
});

it('takes the mean of the middle two of an even number of sessions', function () {
    // 10 and 12 are typically 11: nine is two fewer, 9.5 is not
    expect(bests('reps', [10, 12], [9, 9, 9]))->toBe('down')
        ->and(bests('reps', [10, 12], [9, 9, 10, 10]))->toBe('level')
        // so with a single ordinary session beside it an odd set is half of the typical best
        ->and(bests('reps', [6, 80], [5, 5, 8]))->toBe('down');
});

it('still says up for one better set, odd or not', function () {
    expect(bests('reps', [6, 5, 7, 6], [80, 5, 5, 8]))->toBe('up')
        ->and(bests('reps', [6, 6, 7], [6, 8, 6]))->toBe('up')
        ->and(bests('time', [30, 30, 30], [30, 120, 30]))->toBe('up')
        ->and(bests('distance', [100, 100, 100], [100, 1000, 100]))->toBe('up');
});

it('gives a session no say in the typical best without a hold at the weight compared, or with nothing done', function () {
    $hold = Measure::of('time');
    $light = [Lift::hold(20.0)];

    // the best before is 60 s at 10 kg: the short holds without a weight do not make it typically 20 s
    expect(Direction::of($hold, [[Lift::hold(60.0, 10.0)], $light, $light], Lift::window(3, Lift::hold(50.0, 10.0))))->toBe('down')
        // and the long ones without a weight do not make the last window typically 90 s
        ->and(Direction::of($hold, Lift::window(2, Lift::hold(60.0, 10.0)), [[Lift::hold(50.0, 10.0)], [Lift::hold(90.0)], [Lift::hold(90.0)]]))->toBe('down')
        // one odd hold at the weight itself is an odd one like any other
        ->and(Direction::of($hold, [...Lift::window(2, Lift::hold(30.0, 10.0)), [Lift::hold(120.0, 10.0)]], Lift::window(3, Lift::hold(30.0, 10.0))))->toBe('level')
        // no seconds and no metres are not a session's best
        ->and(bests('time', [60, 0, 0], [50, 50, 50]))->toBe('down')
        ->and(bests('distance', [100, 0, 0], [90, 90, 90]))->toBe('down');
});

it('joins the loaded and the unloaded series of an added-load exercise', function () {
    expect(Direction::either('up', 'down'))->toBe('up')
        ->and(Direction::either('down', 'up'))->toBe('up')
        ->and(Direction::either('down', 'level'))->toBe('down')
        ->and(Direction::either(null, 'down'))->toBe('down')
        ->and(Direction::either('level', null))->toBe('level')
        ->and(Direction::either('level', 'level'))->toBe('level')
        ->and(Direction::either(null, null))->toBeNull();
});
