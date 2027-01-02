<?php

declare(strict_types=1);

use App\Domain\Strength\Measure;
use App\Domain\Strength\Records;
use Tests\Unit\Strength\Lift;

/*
| Records: only what was really done, a cell per repetition count nothing else beats.
*/

/**
 * @param  list<array{0: int, 1: array<string, mixed>}>  $sets  [day, set]
 * @return list<array{set: array<string, mixed>, local_date: string}>
 */
function done(array $sets): array
{
    return array_map(fn (array $s) => ['set' => $s[1], 'local_date' => Lift::day($s[0])], $sets);
}

/** @return list<string> "reps x kg" of each record, or "s @ kg", "m @ kg" */
function cells(array $records): array
{
    return array_map(function (array $r): string {
        $set = $r['set'];
        $what = $set['seconds'] ?? $set['distance_m'] ?? $set['reps'];

        return $what.' x '.($set['weight_kg'] ?? 0);
    }, $records);
}

it('gives a cell to the five and the twelve of 5 x 100, 3 x 95 and 12 x 80', function () {
    $records = Records::of(Measure::of('weight_reps', estimated: true),
        done([[30, Lift::kg(100.0, 5)], [20, Lift::kg(95.0, 3)], [10, Lift::kg(80.0, 12)]]), false);

    expect(cells($records))->toBe(['5 x 100', '12 x 80'])
        ->and(array_column($records, 'reps'))->toBe([5, 12])
        ->and(array_column($records, 'local_date'))->toBe([Lift::day(30), Lift::day(10)]);
});

it('keeps the earliest date of equal sets', function () {
    $records = Records::of(Measure::of('weight_reps'),
        done([[10, Lift::kg(100.0, 5)], [40, Lift::kg(100.0, 5)], [25, Lift::kg(100.0, 5)], [5, Lift::kg(100.0, 4)]]), false);

    expect($records)->toHaveCount(1)
        ->and($records[0]['local_date'])->toBe(Lift::day(40));
});

it('keeps the activity of the set that holds the record, and none where the set has none', function () {
    $done = [
        ['set' => Lift::kg(100.0, 5), 'local_date' => Lift::day(40), 'activity_id' => 7],
        ['set' => Lift::kg(100.0, 5), 'local_date' => Lift::day(10), 'activity_id' => 9],
        ['set' => Lift::kg(80.0, 12), 'local_date' => Lift::day(10), 'activity_id' => null],
        ['set' => Lift::kg(60.0, 20), 'local_date' => Lift::day(5)],
    ];

    expect(array_column(Records::of(Measure::of('weight_reps'), $done, false), 'activity_id'))->toBe([7, null, null])
        ->and(array_column(Records::of(Measure::of('reps'), [['set' => Lift::reps(15), 'local_date' => Lift::day(10), 'activity_id' => 9]], false), 'activity_id'))->toBe([9]);
});

it('lets a warm-up and another series set no record', function () {
    $records = Records::of(Measure::of('weight_reps'), done([
        [30, Lift::kg(60.0, 5)],
        [20, Lift::kg(120.0, 1, kind: 'warmup')],
        [20, Lift::kg(40.0, 8, perSide: true)],
        [10, Lift::reps(30)],
    ]), false);

    expect(cells($records))->toBe(['5 x 60']);
});

it('takes the most repetitions of an unweighed exercise', function () {
    $records = Records::of(Measure::of('reps'), done([[30, Lift::reps(12)], [20, Lift::reps(15)], [10, Lift::reps(15)], [5, Lift::reps(9)]]), false);

    expect($records)->toHaveCount(1)
        ->and($records[0]['reps'])->toBeNull()
        ->and($records[0]['set']['reps'])->toBe(15)
        ->and($records[0]['local_date'])->toBe(Lift::day(20));
});

it('keeps the unbeaten pairs of a hold and of a carry, heaviest first', function () {
    $holds = Records::of(Measure::of('time'), done([
        [40, Lift::hold(60.0)], [30, Lift::hold(45.0, 10.0)], [20, Lift::hold(30.0, 5.0)], [10, Lift::hold(75.0)], [5, Lift::hold(20.0, 15.0)],
    ]), false);
    // 30 s with 5 kg is beaten by 45 s with 10 kg, 60 s by 75 s
    expect(cells($holds))->toBe(['20 x 15', '45 x 10', '75 x 0'])
        ->and(array_column($holds, 'reps'))->toBe([null, null, null]);

    $carries = Records::of(Measure::of('distance', loaded: true), done([
        [30, Lift::carry(40.0, 48.0)], [20, Lift::carry(60.0, 40.0)], [10, Lift::carry(30.0, 40.0)], [5, Lift::carry(100.0)],
    ]), false);
    expect(cells($carries))->toBe(['40 x 48', '60 x 40', '100 x 0']);
});

it('lists an added-load exercise as its most unloaded repetitions, then its loaded sets', function () {
    $done = done([[40, Lift::reps(12)], [30, Lift::reps(10)], [20, Lift::kg(10.0, 8)], [10, Lift::kg(20.0, 5)], [5, Lift::kg(10.0, 6)]]);

    $records = Records::of(Measure::of('reps'), $done, true);
    expect(cells($records))->toBe(['12 x 0', '5 x 20', '8 x 10'])
        ->and(array_column($records, 'reps'))->toBe([null, 5, 8])
        // the same whichever of its two series the exercise is measured in
        ->and(Records::of(Measure::of('weight_reps'), $done, true))->toBe($records)
        // an exercise that is not added-load keeps to its own series
        ->and(cells(Records::of(Measure::of('reps'), $done, false)))->toBe(['12 x 0']);
});

it('announces the heaviest record of the last 42 days', function () {
    $records = Records::of(Measure::of('weight_reps'),
        done([[42, Lift::kg(100.0, 5)], [30, Lift::kg(90.0, 8)], [43, Lift::kg(80.0, 12)]]), false);

    expect(cells($records))->toBe(['5 x 100', '8 x 90', '12 x 80'])
        ->and(Records::newest($records, Lift::TODAY)['set']['weight_kg'])->toBe(100.0)
        // day 43 is the window before
        ->and(Records::newest([$records[2]], Lift::TODAY))->toBeNull()
        ->and(Records::newest([], Lift::TODAY))->toBeNull();
});
