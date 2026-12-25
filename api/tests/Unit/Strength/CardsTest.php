<?php

declare(strict_types=1);

use App\Domain\Strength\Cards;
use Tests\Unit\Strength\Lift;

/*
| The exercises card's rules without a database: which sets make one card, what they are counted
| in, the body part a per-side set is named by, what was moved, the totals and the headline.
*/

/** @param  array<string, mixed>|list<array<string, mixed>>  $sets */
function line(int $id, ?string $ref, string $metric, array $sets): array
{
    return ['id' => $id, 'ref' => $ref, 'metric' => $metric, 'sets' => array_is_list($sets) ? $sets : [$sets]];
}

/** @return list<array<string, mixed>> each card as [key, lines, number of sets] */
function stacked(array $lines): array
{
    return array_map(fn (array $card) => [$card['key'], $card['line_ids'], count($card['sets'])], Cards::group($lines));
}

it('makes one card of a movement written on several lines, in the order of its first set', function () {
    $cards = Cards::group([
        line(1, 'ue:7', 'weight_reps', Lift::times(5, Lift::kg(50.0, 5))),
        line(2, 'ue:9', 'reps', Lift::reps(8)),
        line(3, 'ue:7', 'weight_reps', [Lift::kg(60.0, 3), Lift::kg(65.0, 1)]),
    ]);

    expect(array_column($cards, 'key'))->toBe(['ue:7:reps', 'ue:9:reps'])
        ->and($cards[0]['line_ids'])->toBe([1, 3])
        ->and(array_column($cards[0]['sets'], 'weight_kg'))->toBe([50.0, 50.0, 50.0, 50.0, 50.0, 60.0, 65.0])
        ->and($cards[1]['line_ids'])->toBe([2]);
});

it('keeps apart what is counted differently, what is done per side, and lines nobody resolved', function () {
    expect(stacked([
        line(1, 'ue:7', 'weight_reps', [Lift::kg(16.0, 10), Lift::kg(16.0, 10, perSide: true)]),
        line(2, 'ue:7', 'time', Lift::hold(30.0)),
        line(3, null, 'reps', Lift::reps(12)),
        line(4, null, 'reps', Lift::reps(12)),
        line(5, 'ue:8', 'reps', []),
    ]))->toBe([
        ['ue:7:reps', [1], 1],
        ['ue:7:reps:side', [1], 1],
        ['ue:7:time', [2], 1],
        ['line:3:reps', [3], 1],
        ['line:4:reps', [4], 1],
    ]);
});

it('counts a set in its line\'s metric, and in what it has when it lacks that', function (?string $metric, array $set, string $count) {
    expect(Cards::countOf($metric, $set))->toBe($count);
})->with([
    ['weight_reps', fn () => Lift::kg(80.0, 5), 'reps'],
    ['time', fn () => Lift::hold(60.0), 'time'],
    ['distance', fn () => Lift::carry(40.0, 48.0), 'distance'],
    ['time', fn () => Lift::reps(12), 'reps'],
    ['reps', fn () => Lift::hold(60.0), 'time'],
    ['weight_reps', fn () => Lift::set(['distance_m' => 40.0, 'seconds' => 30.0]), 'distance'],
    // both values on file: the line says which one it is
    ['reps', fn () => Lift::set(['reps' => 10, 'seconds' => 30.0]), 'reps'],
    ['time', fn () => Lift::set(['reps' => 10, 'seconds' => 30.0]), 'time'],
    // only a weight on file: the count is a gap, not another kind of card
    ['time', fn () => Lift::set(['weight_kg' => 20.0]), 'time'],
    [null, fn () => Lift::set(['weight_kg' => 20.0]), 'reps'],
]);

it('names the side by the exercise\'s muscle, and offers none for one bar in both hands', function () {
    expect(Cards::limb('quadriceps', 'dumbbell', false))->toBe('leg')
        ->and(Cards::limb('glutes', 'barbell', false))->toBe('leg')
        ->and(Cards::limb('lats', 'cable', false))->toBe('arm')
        ->and(Cards::limb('chest', 'dumbbell', false))->toBe('arm')
        ->and(Cards::limb('abdominals', 'body only', false))->toBe('side')
        ->and(Cards::limb('neck', null, false))->toBe('side')
        ->and(Cards::limb(null, null, false))->toBe('side')
        ->and(Cards::limb('chest', 'barbell', false))->toBeNull()
        ->and(Cards::limb('biceps', 'e-z curl bar', false))->toBeNull()
        ->and(Cards::limb('lower back', 'barbell', false))->toBeNull()
        ->and(Cards::limb(null, 'barbell', false))->toBeNull()
        // done per side here: it is offered, whatever the bar
        ->and(Cards::limb('shoulders', 'barbell', true))->toBe('arm');
});

it('tells a weight from the body\'s own, a band and a gap', function () {
    expect(Cards::load([Lift::kg(80.0, 5)], 'barbell', false))->toBe('weight')
        ->and(Cards::load([Lift::reps(8), Lift::kg(10.0, 5)], 'body only', true))->toBe('weight')
        ->and(Cards::load([Lift::reps(8)], 'body only', true))->toBe('bodyweight')
        // dips: an added-load exercise the catalogue files under other equipment
        ->and(Cards::load([Lift::reps(8)], 'other', true))->toBe('bodyweight')
        ->and(Cards::load([Lift::reps(8)], 'other', false))->toBeNull()
        ->and(Cards::load([Lift::reps(15)], 'bands', false))->toBe('band')
        ->and(Cards::load([Lift::reps(8)], 'barbell', false))->toBeNull()
        ->and(Cards::load([Lift::reps(8)], null, false))->toBeNull();
});

it('adds up every set, a per-side one as written, and leaves out what no set has', function () {
    expect(Cards::totals([Lift::kg(40.0, 5, kind: 'warmup'), Lift::kg(80.0, 5), Lift::kg(80.0, 4)]))
        ->toBe(['sets' => 3, 'reps' => 14, 'seconds' => null, 'distance_m' => null])
        ->and(Cards::totals(Lift::times(2, Lift::kg(16.0, 10, perSide: true)))['reps'])->toBe(20)
        ->and(Cards::totals([Lift::hold(60.0), Lift::hold(42.5)]))->toBe(['sets' => 2, 'reps' => null, 'seconds' => 102.5, 'distance_m' => null]);
});

it('heads a card with its heaviest working set, or without a weight with its total', function () {
    expect(Cards::headline('reps', [Lift::kg(100.0, 1, kind: 'warmup'), Lift::kg(80.0, 5), Lift::kg(85.0, 3)], null))
        ->toBe(['unit' => 'kg', 'value' => 85.0, 'record' => false])
        ->and(Cards::headline('reps', [Lift::kg(40.0, 5, kind: 'warmup'), Lift::kg(50.0, 5, kind: 'warmup')], null)['value'])->toBe(50.0)
        ->and(Cards::headline('reps', [Lift::reps(8), Lift::reps(7)], null))->toBe(['unit' => 'reps', 'value' => 15, 'record' => false])
        ->and(Cards::headline('time', [Lift::hold(60.0), Lift::hold(45.0)], null))->toBe(['unit' => 's', 'value' => 105.0, 'record' => false])
        ->and(Cards::headline('distance', [Lift::carry(40.0)], null))->toBe(['unit' => 'm', 'value' => 40.0, 'record' => false])
        ->and(Cards::headline('distance', [Lift::carry(40.0, 48.0)], null))->toBe(['unit' => 'kg', 'value' => 48.0, 'record' => false])
        // nothing of what is counted on file: a dash, not a zero
        ->and(Cards::headline('time', [Lift::set([])], null)['value'])->toBeNull();
});

it('calls the headline a record only when it is the record set\'s weight', function () {
    $sets = [Lift::kg(100.0, 5), Lift::kg(95.0, 8), Lift::kg(100.0, 6)];
    expect(Cards::headline('reps', $sets, 2)['record'])->toBeTrue()
        ->and(Cards::headline('reps', $sets, 1)['record'])->toBeFalse()
        ->and(Cards::headline('reps', [Lift::reps(12), Lift::reps(8)], 0)['record'])->toBeFalse();
});
