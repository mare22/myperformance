<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Predict;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for the prediction models: the Riegel steps, the threshold-speed curve, critical
| speed edge cases, flat-equivalent distance, pacing plans, personal bests (against
| the reference query) and full predictions from two synthetic effort
| sets - one raced, one easy - against four profiles, six targets and three race entries.
| Tolerance: see Golden.
*/

it('keeps the reference model constants', function () {
    $c = Golden::load('predict')['constants'];
    Golden::assertMatches($c['EFFORT_DISTANCES'], Predict::EFFORT_DISTANCES, 'effort distances');
    Golden::assertMatches($c['RIEGEL_BREAKPOINTS'], Predict::RIEGEL_BREAKPOINTS, 'riegel');
    Golden::assertMatches($c['THRESHOLD_SPEED_CURVE'], Predict::THRESHOLD_SPEED_CURVE, 'threshold curve');
    expect(Predict::FLAT_KM_PER_1000M_GAIN)->toBe((float) $c['FLAT_KM_PER_1000M_GAIN'])
        ->and(Predict::FLAT_KM_PER_1000M_LOSS)->toBe((float) $c['FLAT_KM_PER_1000M_LOSS'])
        ->and(Predict::PREPARATION_SPREAD)->toBe((float) $c['PREPARATION_SPREAD'])
        ->and(Predict::MAXIMAL_PEAK_HR_RATIO)->toBe((float) $c['MAXIMAL_PEAK_HR_RATIO'])
        ->and(Predict::EFFORT_IS_THE_ACTIVITY_SHARE)->toBe((float) $c['EFFORT_IS_THE_ACTIVITY_SHARE'])
        ->and(Predict::MAXIMAL_AVG_HR_TOLERANCE)->toBe((float) $c['MAXIMAL_AVG_HR_TOLERANCE'])
        ->and(Predict::MODEL_CAVEAT)->toBe($c['MODEL_CAVEAT']);
});

it('matches the single-model functions', function () {
    $f = Golden::load('predict');
    foreach ($f['riegel_exponent'] as $c) {
        Golden::assertMatches($c['expected'], Predict::riegelExponent((float) $c['m']), "exponent {$c['m']}");
    }
    foreach ($f['riegel'] as $c) {
        Golden::assertMatches($c['expected'], Predict::riegel(...array_map('floatval', $c['args'])), 'riegel', 1e-12);
    }
    foreach ($f['threshold_speed_fraction'] as $c) {
        Golden::assertMatches($c['expected'], Predict::thresholdSpeedFraction((float) $c['m']), "fraction {$c['m']}", 1e-12);
    }
    foreach ($f['threshold_estimate'] as $c) {
        Golden::assertMatches($c['expected'], Predict::thresholdEstimate((float) $c['args'][0], (float) $c['args'][1]),
            'threshold '.json_encode($c['args']));
    }
    foreach ($f['critical_speed'] as $i => $c) {
        Golden::assertMatches($c['expected'], Predict::criticalSpeed($c['bests']), "critical speed #{$i}");
    }
    foreach ($f['flat_equivalent_m'] as $c) {
        $a = $c['args'];
        $actual = Predict::flatEquivalentM((float) $a[0], (float) ($a[1] ?? 0.0), isset($a[2]) ? (float) $a[2] : null);
        Golden::assertMatches($c['expected'], $actual, 'flat equivalent '.json_encode($a), 1e-12);
    }
    foreach ($f['pacing_plan'] as $c) {
        Golden::assertMatches($c['expected'], Predict::pacingPlan(...array_map('floatval', $c['args'])),
            'pacing '.json_encode($c['args']));
    }
});

it('picks the same personal bests as the reference query', function (string $set) {
    $f = Golden::load('predict');
    $s = $f['effort_sets'][$set];
    $since = (new DateTimeImmutable($f['today']))->modify('-180 days')->format('Y-m-d');
    Golden::assertMatches($s['personal_bests']['all'], Predict::personalBests($s['rows']), 'all time');
    Golden::assertMatches($s['personal_bests']['recent'], Predict::personalBests($s['rows'], $since), 'recent');
    Golden::assertMatches($s['personal_bests']['two'], Predict::personalBests($s['rows'], null, 2), 'two per effort');
})->with(['maximal', 'submaximal', 'none']);

it('predicts races like the reference predict', function (string $set) {
    $f = Golden::load('predict');
    $s = $f['effort_sets'][$set];
    foreach ($s['predictions'] as $p) {
        $t = $p['target'];
        $actual = Predict::predict(
            $s['rows'],
            $f['today'],
            (float) $t['distance_km'],
            (float) ($t['gain_m'] ?? 0.0),
            array_key_exists('loss_m', $t) ? (float) $t['loss_m'] : null,
            Golden::profile($s['profiles'][$p['profile']]),
            $f['coverage'],
            $t['form_days'] ?? 180,
            $p['race'] ?? null,
        );
        Golden::assertMatches($p['expected'], $actual, "{$set} {$p['profile']} ".json_encode($t));
    }
})->with(['maximal', 'submaximal', 'none']);

it('reports effort coverage from counts', function () {
    expect(Predict::coverage(8, 9, '2025-11-27', '2026-11-12'))->toBe([
        'enriched_activities' => 8, 'total_activities' => 9, 'pending' => 1,
        'earliest_effort_date' => '2025-11-27', 'covered_days' => 351, 'complete' => false,
    ])->and(Predict::coverage(0, 0, null, '2026-11-12')['covered_days'])->toBeNull()
        ->and(Predict::coverage(3, 3, '2026-11-12', '2026-11-12')['covered_days'])->toBe(1)
        ->and(Predict::coverage(3, 3, '2026-11-12', '2026-11-12')['complete'])->toBeTrue();
});

it('refuses a race with no predictable finish', function () {
    expect(Predict::notPredictableReason(['format' => 'Backyard', 'distance_km' => 100]))->toBe(Predict::BACKYARD_NOT_PREDICTABLE)
        ->and(Predict::notPredictableReason(['distance_km' => 0]))->toBe(Predict::NO_DISTANCE_NOT_PREDICTABLE)
        ->and(Predict::isPredictable(['distance_km' => 21.1]))->toBeTrue();
});
