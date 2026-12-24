<?php

declare(strict_types=1);

use App\Domain\Strength\Muscles;
use App\Domain\Strength\Rules;
use Tests\Unit\Strength\Lift;

/*
| The seventeen muscles of the Strength page: last trained, state, and which are pinned.
*/

/** @return array<string, array<string, mixed>> the board's rows by muscle */
function board(array $hard, ?array $pins = null): array
{
    return array_column(Muscles::board($hard, $pins, Lift::TODAY)['muscles'], null, 'muscle');
}

it('always lists the seventeen muscles in the page\'s order and groups', function () {
    $rows = Muscles::board([], null, Lift::TODAY)['muscles'];

    expect(array_column($rows, 'muscle'))->toBe([
        'quadriceps', 'hamstrings', 'glutes', 'calves', 'adductors', 'abductors',
        'abdominals', 'lower back',
        'lats', 'middle back', 'traps', 'neck',
        'chest', 'shoulders',
        'biceps', 'triceps', 'forearms',
    ])
        ->and(array_values(array_unique(array_column($rows, 'group'))))->toBe(['legs', 'core', 'back', 'chest_shoulders', 'arms'])
        ->and(array_column($rows, 'muscle'))->toEqualCanonicalizing(Rules::MUSCLES);
});

it('says nothing, not zero, about a muscle never trained', function () {
    $row = board(['chest' => [Lift::day(3) => 4]])['neck'];

    expect($row['last_date'])->toBeNull()
        ->and($row['days'])->toBeNull()
        ->and($row['hard_sets'])->toBeNull()
        ->and($row['state'])->toBeNull();
});

it('reads the last day with a hard set and how many it held', function () {
    $rows = board(['chest' => [Lift::day(20) => 9, Lift::day(4) => 5, Lift::day(-2) => 7], 'lats' => [Lift::day(1) => 6, Lift::day(2) => 0]]);

    // a day after today is not read
    expect($rows['chest'])->toMatchArray(['last_date' => Lift::day(4), 'days' => 3, 'hard_sets' => 5, 'state' => 'fresh'])
        ->and($rows['lats'])->toMatchArray(['last_date' => Lift::day(1), 'days' => 0, 'hard_sets' => 6, 'state' => 'fresh']);
});

it('is fresh for a week, fading for another and stale after', function () {
    expect(Muscles::state(0))->toBe('fresh')
        ->and(Muscles::state(7))->toBe('fresh')
        ->and(Muscles::state(8))->toBe('fading')
        ->and(Muscles::state(14))->toBe('fading')
        ->and(Muscles::state(15))->toBe('stale')
        ->and(Muscles::state(400))->toBe('stale')
        ->and(Muscles::state(null))->toBeNull()
        ->and(board(['calves' => [Lift::day(16) => 3]])['calves'])->toMatchArray(['days' => 15, 'state' => 'stale']);
});

it('pins the five most trained muscles of the last 182 days until the user chooses', function () {
    $hard = [
        'chest' => [Lift::day(10) => 6, Lift::day(40) => 6],       // 12
        'triceps' => [Lift::day(10) => 3],                         // 3
        'lats' => [Lift::day(5) => 8],                             // 8
        'glutes' => [Lift::day(5) => 3],                           // 3, before triceps in the page's order
        'biceps' => [Lift::day(183) => 50, Lift::day(182) => 1],   // only the one inside the 182 days
        'calves' => [Lift::day(1) => 2],                           // 2
        'forearms' => [Lift::day(1) => 1],                         // 1, after biceps in the page's order
    ];

    expect(Muscles::defaultPins($hard, Lift::TODAY))->toBe(['chest', 'lats', 'glutes', 'triceps', 'calves']);

    $board = Muscles::board($hard, null, Lift::TODAY);
    expect($board['pins_chosen'])->toBeFalse()
        ->and(array_keys(array_filter(array_column($board['muscles'], 'pinned', 'muscle'))))->toBe(['glutes', 'calves', 'lats', 'chest', 'triceps']);
});

it('fills the default pins in the page\'s order', function () {
    expect(Muscles::defaultPins([], Lift::TODAY))->toBe(['quadriceps', 'hamstrings', 'glutes', 'calves', 'adductors'])
        ->and(Muscles::defaultPins(['chest' => [Lift::day(2) => 4], 'biceps' => [Lift::day(2) => 4]], Lift::TODAY))
        ->toBe(['chest', 'biceps', 'quadriceps', 'hamstrings', 'glutes']);
});

it('pins what the user chose, an empty choice included', function () {
    $hard = ['chest' => [Lift::day(10) => 6]];
    $pinned = fn (?array $pins) => array_keys(array_filter(array_column(Muscles::board($hard, $pins, Lift::TODAY)['muscles'], 'pinned', 'muscle')));

    expect($pinned(['neck', 'calves']))->toBe(['calves', 'neck'])
        ->and($pinned([]))->toBe([])
        ->and(Muscles::board($hard, [], Lift::TODAY)['pins_chosen'])->toBeTrue()
        ->and(Muscles::ordered(['triceps', 'neck', 'quadriceps', 'no such muscle']))->toBe(['quadriceps', 'neck', 'triceps']);
});
