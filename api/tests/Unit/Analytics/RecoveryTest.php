<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Recovery;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for the recovery baselines: 70 synthetic mornings with gaps per field, a
| duplicate date (the later record wins), records without a date, a sparse set below the
| n >= 7 floor and an empty journal, for several "today"s. Tolerance: see Golden.
*/

it('keeps the reference windows', function () {
    $c = Golden::load('recovery')['constants'];
    expect(Recovery::KEYS)->toBe($c['KEYS'])
        ->and(Recovery::BASELINE_DAYS)->toBe($c['BASELINE_DAYS'])
        ->and(Recovery::LANE_DAYS)->toBe($c['LANE_DAYS'])
        ->and(Recovery::MIN_BASELINE_N)->toBe($c['MIN_BASELINE_N']);
});

it('compares today with the 28 days before it like the reference', function () {
    foreach (Golden::load('recovery')['cases'] as $i => $case) {
        Golden::assertMatches($case['expected'], Recovery::recovery($case['records'], $case['today']),
            "case #{$i} ({$case['today']})");
    }
});
