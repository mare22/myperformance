<?php

declare(strict_types=1);

use App\Domain\Strength\Measure;
use App\Domain\Strength\Progress;
use Tests\Unit\Strength\Lift;

/*
| A session's medal (Progress::medal): the one set of it that was a record on that day.
*/

/**
 * The medal of the session of day $day among $sessions: the index of its set, or null.
 *
 * @param  list<array<string, mixed>>  $sessions
 * @param  list<array{local_date: string, weight_kg: float, reps: int}>  $maxes
 */
function medal(array $sessions, int $day, string $metric = 'weight_reps', bool $perSide = false, bool $addedLoad = false, array $maxes = []): ?int
{
    $session = array_values(array_filter($sessions, fn (array $s) => $s['local_date'] === Lift::day($day)))[0];

    return (new Progress($sessions, $maxes, $metric, $addedLoad, false, Lift::TODAY))->medal($session, $session['sets'], Measure::of($metric, $perSide));
}

it('gives none in the first session, whatever was lifted', function () {
    expect(medal([Lift::session(20, [Lift::kg(100.0, 5)])], 20))->toBeNull()
        // a max on file from before is no session either
        ->and(medal([Lift::session(20, [Lift::kg(100.0, 5)])], 20, maxes: [['local_date' => Lift::day(40), 'weight_kg' => 60.0, 'reps' => 1]]))->toBeNull();
});

it('marks the heaviest record of the day, then the one with the most repetitions', function () {
    $sessions = [
        Lift::session(20, Lift::times(3, Lift::kg(100.0, 5))),
        Lift::session(10, [Lift::kg(80.0, 12), Lift::kg(102.5, 3), Lift::kg(105.0, 2), Lift::kg(105.0, 3), Lift::kg(90.0, 5)]),
    ];
    expect(medal($sessions, 10))->toBe(3);
});

it('keeps the mark of a record that was beaten later', function () {
    $sessions = [
        Lift::session(30, Lift::kg(100.0, 5)),
        Lift::session(20, Lift::kg(105.0, 5)),
        Lift::session(10, Lift::kg(110.0, 5)),
    ];
    expect(medal($sessions, 20))->toBe(0)->and(medal($sessions, 10))->toBe(0);
});

it('marks the first of equal sets, and none that only equals an earlier day', function () {
    $sessions = [
        Lift::session(30, Lift::kg(100.0, 5)),
        Lift::session(20, Lift::times(3, Lift::kg(105.0, 5))),
        Lift::session(10, Lift::times(3, Lift::kg(105.0, 5))),
    ];
    expect(medal($sessions, 20))->toBe(0)->and(medal($sessions, 10))->toBeNull();
});

it('marks more repetitions at a weight already lifted, below the heaviest set', function () {
    $sessions = [
        Lift::session(20, [Lift::kg(100.0, 5), Lift::kg(80.0, 8)]),
        Lift::session(10, [Lift::kg(100.0, 5), Lift::kg(80.0, 10)]),
    ];
    expect(medal($sessions, 10))->toBe(1);
});

it('lets a warm-up neither win a medal nor stand in the way of one', function () {
    $sessions = [
        Lift::session(20, [Lift::kg(120.0, 5, kind: 'warmup'), Lift::kg(80.0, 5)]),
        Lift::session(10, [Lift::kg(110.0, 5, kind: 'warmup'), Lift::kg(85.0, 5)]),
        Lift::session(5, [Lift::kg(110.0, 5, kind: 'warmup')]),
    ];
    expect(medal($sessions, 10))->toBe(1)->and(medal($sessions, 5))->toBeNull();
});

it('holds a set against the maxes on file up to that day, and not against later ones', function () {
    $sessions = [Lift::session(30, Lift::kg(100.0, 1)), Lift::session(20, Lift::kg(110.0, 1))];
    $max = fn (int $day) => [['local_date' => Lift::day($day), 'weight_kg' => 120.0, 'reps' => 1]];
    expect(medal($sessions, 20, maxes: $max(25)))->toBeNull()
        ->and(medal($sessions, 20, maxes: $max(10)))->toBe(0)
        // the single of the day itself, logged and put on file: the set was done
        ->and(medal($sessions, 20, maxes: [['local_date' => Lift::day(20), 'weight_kg' => 110.0, 'reps' => 1]]))->toBe(0);
});

it('reads an added-load exercise in both its series, the weighed set first', function () {
    $sessions = [
        Lift::session(30, Lift::reps(10)),
        Lift::session(20, [Lift::reps(12), Lift::kg(5.0, 5)]),
        Lift::session(10, [Lift::reps(12), Lift::kg(5.0, 4)]),
    ];
    // the first weighed one after sets without a weight is a step forward, not a first time
    expect(medal($sessions, 20, addedLoad: true))->toBe(1)->and(medal($sessions, 10, addedLoad: true))->toBeNull();
    $unloaded = [Lift::session(30, Lift::reps(10)), Lift::session(20, [Lift::reps(9), Lift::reps(12)])];
    expect(medal($unloaded, 20, 'reps', addedLoad: true))->toBe(1);
});

it('gives none for the first sets with the body alone after weighed ones of as many repetitions', function () {
    $sets = fn (array ...$days) => array_map(fn (int $i, array $sets) => Lift::session(40 - 10 * $i, $sets), array_keys($days), $days);
    // only the added weight is gone
    expect(medal($sets(Lift::kg(10.0, 8), Lift::reps(5)), 30, 'reps', addedLoad: true))->toBeNull()
        ->and(medal($sets(Lift::kg(10.0, 8), Lift::reps(8)), 30, 'reps', addedLoad: true))->toBeNull()
        // more repetitions than any set before, weighed or not
        ->and(medal($sets(Lift::kg(10.0, 8), [Lift::reps(9), Lift::reps(12)]), 30, 'reps', addedLoad: true))->toBe(1)
        // from the second time on they are held against each other
        ->and(medal($sets(Lift::kg(10.0, 8), Lift::reps(5), Lift::reps(6)), 20, 'reps', addedLoad: true))->toBe(0)
        // a warm-up with the body alone is no such first time
        ->and(medal($sets([Lift::reps(3, kind: 'warmup'), Lift::kg(10.0, 8)], Lift::reps(5)), 30, 'reps', addedLoad: true))->toBeNull()
        // a side at a time is another series, and so is what was done before in it
        ->and(medal($sets([Lift::kg(10.0, 8), Lift::kg(5.0, 4, perSide: true)], Lift::reps(5, perSide: true)), 30, 'reps', perSide: true, addedLoad: true))->toBe(0)
        // the weighed set of the day still has its own
        ->and(medal($sets(Lift::kg(10.0, 8), [Lift::reps(5), Lift::kg(12.5, 5)]), 30, addedLoad: true))->toBe(1)
        // a weighed set on file counts like one done
        ->and(medal($sets(Lift::kg(10.0, 4), Lift::reps(5)), 30, 'reps', addedLoad: true, maxes: [['local_date' => Lift::day(35), 'weight_kg' => 5.0, 'reps' => 6]]))->toBeNull();
});

it('gives none for the first sets of another kind: per side after both together, a weight after none on file', function () {
    $sessions = [
        Lift::session(30, Lift::kg(40.0, 10)),
        Lift::session(20, Lift::kg(20.0, 10, perSide: true)),
        Lift::session(10, Lift::kg(22.5, 10, perSide: true)),
    ];
    expect(medal($sessions, 20, perSide: true))->toBeNull()
        ->and(medal($sessions, 10, perSide: true))->toBe(0)
        ->and(medal([Lift::session(30, Lift::reps(10)), Lift::session(20, Lift::kg(60.0, 5))], 20))->toBeNull();
});

it('finds the longest hold and the farthest carry, a weight on top counting first', function () {
    $holds = [Lift::session(30, Lift::hold(60.0)), Lift::session(20, [Lift::hold(75.0), Lift::hold(40.0, 10.0)]), Lift::session(10, [Lift::hold(70.0), Lift::hold(80.0)])];
    expect(medal($holds, 20, 'time'))->toBe(1)->and(medal($holds, 10, 'time'))->toBe(1);
    $carries = [Lift::session(30, Lift::carry(40.0, 48.0)), Lift::session(20, [Lift::carry(40.0, 48.0), Lift::carry(60.0, 48.0)])];
    expect(medal($carries, 20, 'distance'))->toBe(1);
});

it('orders two sessions of one day by their time', function () {
    $morning = ['time' => '07:00', 'session_id' => 9] + Lift::session(10, Lift::kg(100.0, 5));
    $evening = ['time' => '18:00', 'session_id' => 8] + Lift::session(10, [Lift::kg(100.0, 5), Lift::kg(102.5, 5)]);
    $progress = new Progress([$evening, $morning, Lift::session(20, Lift::kg(90.0, 5))], [], 'weight_reps', false, false, Lift::TODAY);
    $measure = Measure::of('weight_reps');
    expect($progress->medal($morning, $morning['sets'], $measure))->toBe(0)
        ->and($progress->medal($evening, $evening['sets'], $measure))->toBe(1);
});
