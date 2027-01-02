<?php

declare(strict_types=1);

use App\Domain\Strength\Progress;
use Tests\Unit\Strength\Lift;

/*
| One exercise as the page reads it: the estimate line and its headline, regular, records from the
| second session on, the trend, and what a max on file is and is not.
*/

/**
 * @param  list<array<string, mixed>>  $sessions
 * @param  list<array{0: int, 1: float, 2: int}>  $maxes  [day, kg, reps]
 */
function progress(array $sessions, array $maxes = [], string $metric = 'weight_reps', bool $addedLoad = false, bool $band = false): Progress
{
    $maxes = array_map(fn (array $m) => ['local_date' => Lift::day($m[0]), 'weight_kg' => $m[1], 'reps' => $m[2]], $maxes);

    return new Progress($sessions, $maxes, $metric, $addedLoad, $band, Lift::TODAY);
}

it('draws the rolling best estimate and breaks the line after more than 42 days', function () {
    $p = progress([
        Lift::session(120, Lift::kg(100.0, 5)),                        // 112.5
        Lift::session(100, [Lift::kg(90.0, 5), Lift::kg(60.0, 12)]),   // 101.25: the line holds the 112.5 of 20 days before
        Lift::session(78, Lift::kg(90.0, 5)),                          // 42 days after the first: it has left the window
        Lift::session(35, Lift::kg(95.0, 5)),                          // 43 days later: a break
        Lift::session(30, Lift::kg(60.0, 12)),                         // no estimate from twelve repetitions: no point
        Lift::session(1, Lift::kg(92.5, 5)),                           // 34 days later: no break, the 106.9 still holds
    ]);
    $line = $p->line();

    expect(array_column($line, 'local_date'))->toBe([Lift::day(120), Lift::day(100), Lift::day(78), Lift::day(35), Lift::day(1)])
        ->and(array_map(fn (array $point) => round($point['value'], 2), $line))->toBe([112.5, 112.5, 101.25, 106.88, 106.88])
        ->and(array_column($line, 'breaks_before'))->toBe([false, false, false, true, false])
        // the real set of each day, never the estimate
        ->and($line[1]['top']['weight_kg'])->toBe(90.0)
        ->and($p->estimated())->toBeTrue()
        ->and(round($p->estimate(), 2))->toBe(106.88);
});

it('drops the headline once the last estimate is more than 42 days old', function () {
    $at = fn (int $day) => progress([Lift::session($day + 7, Lift::kg(100.0, 5)), Lift::session($day, Lift::kg(100.0, 5))])->estimate();

    expect($at(1))->toBe(112.5)
        ->and($at(43))->toBe(112.5)      // 42 days old
        ->and($at(44))->toBeNull()       // 43 days old
        ->and(progress([])->estimate())->toBeNull();
});

it('cuts the chart to its last days and keeps the whole line behind it', function () {
    $p = progress([Lift::session(400, Lift::kg(80.0, 5)), Lift::session(366, Lift::kg(90.0, 5)), Lift::session(365, Lift::kg(85.0, 5)), Lift::session(2, Lift::kg(90.0, 5))]);

    expect($p->line())->toHaveCount(4)
        ->and(array_column($p->points(365), 'local_date'))->toBe([Lift::day(365), Lift::day(2)])
        // the first point of the chart keeps the value the day before it gave it (5 x 90, 101.25)
        ->and($p->points(365)[0]['value'])->toBe(101.25)
        ->and($p->points(365)[0]['top']['weight_kg'])->toBe(85.0)
        ->and($p->points(365)[1]['breaks_before'])->toBeTrue();
});

it('draws every other exercise as its top set, with no estimate', function () {
    $plank = progress([Lift::session(20, [Lift::hold(60.0), Lift::hold(45.0)]), Lift::session(3, [Lift::hold(75.0), Lift::hold(60.0)])], metric: 'time');
    $pullUp = progress([Lift::session(20, [Lift::kg(10.0, 5), Lift::kg(10.0, 4)]), Lift::session(3, [Lift::kg(12.5, 5), Lift::kg(10.0, 5)])], addedLoad: true);
    $high = progress([Lift::session(20, Lift::times(3, Lift::kg(40.0, 15))), Lift::session(3, Lift::times(3, Lift::kg(42.5, 15)))]);

    expect($plank->estimated())->toBeFalse()
        ->and($plank->estimate())->toBeNull()
        ->and($plank->measure()->unit())->toBe('s')
        ->and(array_column($plank->line(), 'value'))->toBe([60.0, 75.0])
        // a weight on top of body mass estimates nothing
        ->and($pullUp->estimated())->toBeFalse()
        ->and($pullUp->estimate())->toBeNull()
        ->and(array_column($pullUp->line(), 'value'))->toBe([10.0, 12.5])
        // and neither do sets of more than ten repetitions
        ->and($high->estimated())->toBeFalse()
        ->and(array_column($high->line(), 'value'))->toBe([40.0, 42.5]);
});

it('is regular with five sessions in 182 days or two in the last 28', function () {
    $regular = fn (array $days) => progress(Lift::sessions($days, Lift::kg(60.0, 5)))->regular();

    expect($regular([182, 150, 120, 90, 60]))->toBeTrue()
        ->and($regular([183, 150, 120, 90, 60]))->toBeFalse()
        ->and($regular([28, 1]))->toBeTrue()
        ->and($regular([29, 1]))->toBeFalse()
        ->and($regular([1]))->toBeFalse()             // a one-off never enters
        ->and($regular([]))->toBeFalse();
});

it('has records from the second session on', function () {
    $once = progress([Lift::session(5, Lift::times(3, Lift::kg(60.0, 5)))]);
    $twice = progress([Lift::session(12, Lift::kg(60.0, 5)), Lift::session(5, [Lift::kg(62.5, 5), Lift::kg(50.0, 12)])]);

    expect($once->records())->toBe([])
        ->and($once->newRecord())->toBeNull()
        ->and(array_column($twice->records(), 'reps'))->toBe([5, 12])
        ->and($twice->newRecord()['set']['weight_kg'])->toBe(62.5)
        ->and($twice->newRecord()['local_date'])->toBe(Lift::day(5));
});

it('announces no record that was set on the first day: it beat nothing', function () {
    // 5 x 100 the first time, 5 x 90 a week later: the 100 is in the table and is not news
    $fell = progress([Lift::session(12, Lift::kg(100.0, 5)), Lift::session(5, Lift::kg(90.0, 5))]);
    expect(array_map(fn (array $r) => [$r['set']['weight_kg'], $r['local_date']], $fell->records()))->toBe([[100.0, Lift::day(12)]])
        ->and($fell->newRecord())->toBeNull();

    // two sessions on the first day are still the first day
    $sameDay = progress([['session_id' => 1] + Lift::session(12, Lift::kg(100.0, 5)), ['session_id' => 2] + Lift::session(12, Lift::kg(102.5, 5))]);
    expect($sameDay->records())->toHaveCount(1)
        ->and($sameDay->newRecord())->toBeNull();

    // a max on file from before the first session beat nothing either; one set after it did
    $tested = progress([Lift::session(12, Lift::kg(100.0, 5)), Lift::session(5, Lift::kg(100.0, 5))], [[20, 120.0, 1]]);
    expect(array_column($tested->records(), 'reps'))->toBe([1, 5])
        ->and($tested->newRecord())->toBeNull();
    $later = progress([Lift::session(12, Lift::kg(100.0, 5)), Lift::session(5, Lift::kg(100.0, 5))], [[3, 120.0, 1]]);
    expect($later->newRecord()['set']['weight_kg'])->toBe(120.0)
        ->and($later->newRecord()['local_date'])->toBe(Lift::day(3));

    // the day after the first is news, and only what was beaten since: 5 x 102.5, not the old 12 x 80
    $rose = progress([Lift::session(12, [Lift::kg(100.0, 5), Lift::kg(80.0, 12)]), Lift::session(11, Lift::kg(102.5, 5))]);
    expect(array_column($rose->records(), 'reps'))->toBe([5, 12])
        ->and($rose->newRecord()['set']['weight_kg'])->toBe(102.5)
        ->and($rose->newRecord()['local_date'])->toBe(Lift::day(11));
});

it('names the activity a record was set in, and none for a max on file', function () {
    $p = progress([
        ['activity_id' => 7] + Lift::session(30, Lift::kg(100.0, 5)),
        Lift::session(20, Lift::kg(90.0, 8)),
        // the same five again: the record stays with the session that did it first
        ['activity_id' => 9] + Lift::session(10, [Lift::kg(100.0, 5), Lift::kg(80.0, 12)]),
    ], [[15, 120.0, 1]]);

    expect(array_map(fn (array $r) => [$r['reps'], $r['activity_id']], $p->records()))->toBe([[1, null], [5, 7], [8, null], [12, 9]])
        ->and($p->newRecord()['activity_id'])->toBeNull();
});

it('counts a max on file as a set of its day, never as a session', function () {
    $sessions = [Lift::session(60, Lift::kg(100.0, 5)), Lift::session(50, Lift::kg(100.0, 5)), Lift::session(10, Lift::kg(100.0, 5))];
    $p = progress($sessions, [[20, 130.0, 1], [10, 105.0, 3]]);

    // a day that holds only a max is a point of the line; a max on a session's day joins its sets
    expect(array_column($p->line(), 'local_date'))->toBe([Lift::day(60), Lift::day(50), Lift::day(20), Lift::day(10)])
        ->and(round($p->line()[2]['value'], 2))->toBe(130.0)
        ->and($p->line()[2]['top']['weight_kg'])->toBe(130.0)
        ->and($p->line()[3]['top']['weight_kg'])->toBe(105.0)
        ->and(round($p->estimate(), 2))->toBe(130.0)
        // a record like any set that was done
        ->and(array_column($p->records(), 'reps'))->toBe([1, 3, 5])
        // but there are three sessions, one of them in the last 28 days: not regular, and one
        // session in the last window is no direction
        ->and($p->sessions())->toHaveCount(3)
        ->and($p->regular())->toBeFalse()
        ->and($p->direction())->toBeNull()
        ->and($p->trend())->toBeNull();
});

it('sends a trend only beside a direction: one value per day trained in the last 84 days', function () {
    $p = progress([
        Lift::session(90, Lift::kg(80.0, 5)),
        Lift::session(70, Lift::kg(87.5, 5)), Lift::session(50, Lift::kg(87.5, 5)),
        Lift::session(30, [Lift::kg(87.5, 6), Lift::kg(60.0, 5, kind: 'warmup')]), Lift::session(2, Lift::kg(87.5, 6)),
    ]);

    expect($p->direction())->toBe('up')
        ->and($p->trend())->toBe([98.44, 98.44, 101.61, 101.61]);

    $thin = progress([Lift::session(70, Lift::kg(87.5, 5)), Lift::session(30, Lift::kg(87.5, 6)), Lift::session(2, Lift::kg(87.5, 6))]);
    expect($thin->direction())->toBeNull()
        ->and($thin->trend())->toBeNull();

    $plank = progress(Lift::sessions([70, 50, 30, 2], Lift::hold(60.0)), metric: 'time');
    expect($plank->direction())->toBe('level')
        ->and($plank->trend())->toBe([60.0, 60.0, 60.0, 60.0]);
});

it('counts day 42 in the last window, days 43 to 84 in the one before, and day 85 in neither', function () {
    $on = fn (array $days) => progress(array_map(fn (int $day) => Lift::session($day, Lift::kg($day > 42 ? 80.0 : 85.0, 5)), $days));

    // two sessions in each window, at the four edges: 5 x 80 (90.0) then 5 x 85 (95.63)
    expect($on([84, 43, 42, 1])->direction())->toBe('up')
        ->and($on([84, 43, 42, 1])->trend())->toBe([90.0, 90.0, 95.63, 95.63])
        // day 85 is before the window before: one session there is too few
        ->and($on([85, 43, 42, 1])->direction())->toBeNull()
        ->and($on([85, 43, 42, 1])->trend())->toBeNull()
        // day 43 is not in the last window: one session there is too few
        ->and($on([84, 44, 43, 1])->direction())->toBeNull()
        // day 42 is not in the window before
        ->and($on([84, 42, 41, 1])->direction())->toBeNull();

    // the trend ends at day 84: a session on day 85 is no value of it
    $p = progress([Lift::session(85, Lift::kg(60.0, 5)), ...array_map(fn (int $day) => Lift::session($day, Lift::kg($day > 42 ? 80.0 : 85.0, 5)), [84, 43, 42, 1])]);
    expect($p->direction())->toBe('up')
        ->and($p->trend())->toBe([90.0, 90.0, 95.63, 95.63])
        ->and(array_column($p->line(), 'local_date'))->toHaveCount(5);
});

it('sends no trend for a fall seen in two sessions, as it has no direction', function () {
    $thin = progress([...Lift::sessions([70, 50], Lift::kg(110.0, 5)), ...Lift::sessions([30, 2], Lift::kg(90.0, 5))]);
    $seen = progress([...Lift::sessions([70, 50], Lift::kg(110.0, 5)), ...Lift::sessions([30, 16, 2], Lift::kg(90.0, 5))]);

    expect($thin->direction())->toBeNull()
        ->and($thin->trend())->toBeNull()
        ->and($seen->direction())->toBe('down')
        ->and($seen->trend())->toBe([123.75, 123.75, 101.25, 101.25, 101.25]);
});

it('gives a band exercise no direction', function () {
    $sessions = [...Lift::sessions([70, 50], Lift::reps(12)), ...Lift::sessions([30, 20, 2], Lift::reps(15))];

    expect(progress($sessions, metric: 'reps', band: true)->direction())->toBeNull()
        ->and(progress($sessions, metric: 'reps')->direction())->toBe('up');
});

it('reads an added-load exercise in both its series', function () {
    // the loaded sets hold while the unloaded ones rise: up
    $sessions = [
        ...Lift::sessions([70, 50], [Lift::kg(10.0, 5), Lift::kg(10.0, 5), Lift::reps(10)]),
        ...Lift::sessions([30, 20, 2], [Lift::kg(10.0, 5), Lift::kg(10.0, 5), Lift::reps(12)]),
    ];
    expect(progress($sessions, addedLoad: true)->direction())->toBe('up');

    // the loaded sets fall and nothing rises: down
    $sessions = [
        ...Lift::sessions([70, 50], [Lift::kg(20.0, 5), Lift::kg(20.0, 5), Lift::reps(10)]),
        ...Lift::sessions([30, 20, 2], [Lift::kg(15.0, 5), Lift::kg(15.0, 5), Lift::reps(10)]),
    ];
    expect(progress($sessions, addedLoad: true)->direction())->toBe('down');
});

it('draws the trend of an added-load exercise from the series that gave its direction', function () {
    // measured in kilograms (most sets are loaded), up because the unloaded sets rose: the line
    // is the repetitions that rose, not the kilograms that held
    $p = progress([
        ...Lift::sessions([70, 50], [Lift::kg(10.0, 5), Lift::kg(10.0, 5), Lift::reps(10)]),
        ...Lift::sessions([30, 20, 2], [Lift::kg(10.0, 5), Lift::kg(10.0, 5), Lift::reps(12)]),
    ], addedLoad: true);
    expect($p->measure()->unit())->toBe('kg')
        ->and($p->direction())->toBe('up')
        ->and($p->trend())->toBe([10.0, 10.0, 12.0, 12.0, 12.0]);

    // measured in repetitions (most sets are unloaded) and those fell, up because more weight was
    // added: the line is the kilograms, never the falling repetitions beside "up"
    $p = progress([
        ...Lift::sessions([70, 50], [Lift::reps(12), Lift::reps(12), Lift::kg(10.0, 5)]),
        ...Lift::sessions([30, 20, 2], [Lift::reps(9), Lift::reps(9), Lift::kg(12.5, 5)]),
    ], addedLoad: true);
    expect($p->measure()->unit())->toBe('reps')
        ->and($p->direction())->toBe('up')
        ->and($p->trend())->toBe([10.0, 10.0, 12.5, 12.5, 12.5]);

    // down from the loaded series while the unloaded one holds: the kilograms
    $p = progress([
        ...Lift::sessions([70, 50], [Lift::reps(10), Lift::reps(10), Lift::kg(20.0, 5)]),
        ...Lift::sessions([30, 20, 2], [Lift::reps(10), Lift::reps(10), Lift::kg(15.0, 5)]),
    ], addedLoad: true);
    expect($p->measure()->unit())->toBe('reps')
        ->and($p->direction())->toBe('down')
        ->and($p->trend())->toBe([20.0, 20.0, 15.0, 15.0, 15.0]);

    // both say the same: the series the exercise is measured in
    $p = progress([
        ...Lift::sessions([70, 50], [Lift::reps(10), Lift::reps(10), Lift::kg(10.0, 5)]),
        ...Lift::sessions([30, 20, 2], [Lift::reps(12), Lift::reps(12), Lift::kg(12.5, 5)]),
    ], addedLoad: true);
    expect($p->direction())->toBe('up')
        ->and($p->trend())->toBe([10.0, 10.0, 12.0, 12.0, 12.0]);

    // only one series has enough sessions to say anything: that one
    $p = progress([
        ...Lift::sessions([70, 50], [Lift::kg(10.0, 5), Lift::kg(10.0, 5)]),
        ...Lift::sessions([30, 20], [Lift::kg(10.0, 5), Lift::kg(10.0, 5)]),
        Lift::session(2, [Lift::kg(10.0, 5), Lift::kg(10.0, 5), Lift::reps(15)]),
    ], addedLoad: true);
    expect($p->direction())->toBe('level')
        ->and($p->trend())->toBe([10.0, 10.0, 10.0, 10.0, 10.0]);
});

it('reads a session in its own commonest measure when it has no set of the exercise\'s', function () {
    $p = progress([
        ...Lift::sessions([30, 20, 10], Lift::times(3, Lift::kg(80.0, 5))),
        Lift::session(2, [Lift::reps(20), Lift::reps(25)]),
    ]);
    $last = $p->reading($p->last()['sets']);

    expect($p->measure()->metric)->toBe('weight_reps')
        ->and($last['top']['reps'])->toBe(25)
        ->and($last['leads'])->toBe([false, true])
        ->and($p->reading([Lift::kg(40.0, 5, kind: 'warmup')]))->toBe(['top' => null, 'leads' => [false]]);
});

it('reads nothing dated after today and takes its measure from the metric when it has no set', function () {
    $p = progress([Lift::session(0, Lift::kg(100.0, 5)), Lift::session(-3, Lift::kg(100.0, 5))], [[0, 150.0, 1]], metric: 'time');

    expect($p->sessions())->toBe([])
        ->and($p->last())->toBeNull()
        ->and($p->measure()->metric)->toBe('time')
        ->and($p->line())->toBe([])
        ->and($p->records())->toBe([])
        ->and($p->direction())->toBeNull();
});

it('puts sessions in the order they happened', function () {
    $evening = ['time' => '18:00', 'session_id' => 4] + Lift::session(5, Lift::kg(60.0, 5));
    $morning = ['time' => '07:30', 'session_id' => 9] + Lift::session(5, Lift::kg(50.0, 5));
    $untimed = ['session_id' => 7] + Lift::session(5, Lift::kg(40.0, 5));
    $earlier = Lift::session(8, Lift::kg(30.0, 5));

    expect(array_column(progress([$evening, $untimed, $earlier, $morning])->sessions(), 'session_id'))->toBe([$earlier['session_id'], 7, 9, 4]);
});
