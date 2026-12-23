<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Figures;
use App\Domain\Training\Analytics\Spike;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for the Frandsen rule: ~90 synthetic foot and non-foot sessions with Strava's
| zero distance, missing streams, no altitude, manual and treadmill rows, plus crafted ratios
| that land exactly on the band edges (1.1, 1.3, 2.0) and two sessions on one day. Against
| the reference comparison for four windows. Tolerance: see Golden.
*/

it('keeps the study bands and source', function () {
    $c = Golden::load('spike')['constants'];
    expect(Spike::LOOKBACK_DAYS)->toBe($c['LOOKBACK_DAYS'])
        ->and(Spike::SOURCE)->toBe($c['SOURCE']);
    Golden::assertMatches($c['BANDS'], Spike::BANDS, 'bands');
});

it('puts a ratio in the same band as the reference', function () {
    foreach (Golden::load('spike')['band'] as $case) {
        Golden::assertMatches($case['expected'], Spike::band($case['ratio'] === null ? null : (float) $case['ratio']),
            'ratio '.json_encode($case['ratio']));
    }
});

it('reads climb, descent and pace as measurements only where they are', function () {
    foreach (Golden::load('spike')['climb'] as $case) {
        Golden::assertMatches($case['climb_m'], Figures::climbM($case['row']), "climb {$case['row']['id']}");
        Golden::assertMatches($case['descent_m'], Figures::descentM($case['row']), "descent {$case['row']['id']}");
        Golden::assertMatches($case['moving_pace'], Figures::movingPace($case['row']), "pace {$case['row']['id']}");
    }
});

it('compares every session with its own 30-day biggest like the reference', function () {
    $f = Golden::load('spike');
    foreach ($f['cases'] as $case) {
        Golden::assertMatches($case['expected'], Spike::sessionSpikes($f['rows'], $case['start'], $case['end']),
            "{$case['start']}..{$case['end']}");
    }
});
