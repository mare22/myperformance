<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Load;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for the load curves: a synthetic 150-day daily-load series (rest days with no
| key, stored zeros, a fortnight off, a spike, a key outside the window) walked by the reference
| implementation and by the app; Foster's monotony/strain windows; the position sentences at
| every band edge; duration-only load by sport; and the daily_load rebuild from activity rows.
| Tolerance: see Golden.
*/

it('keeps the reference constants, thresholds and evidence tiers', function () {
    $f = Golden::load('load');
    $c = $f['constants'];
    expect(Load::CTL_DAYS)->toBe($c['CTL_DAYS'])
        ->and(Load::ATL_DAYS)->toBe($c['ATL_DAYS'])
        ->and(Load::MONOTONY_DAYS)->toBe($c['MONOTONY_DAYS']);
    Golden::assertMatches($c['TRIMP_K'], Load::TRIMP_K, 'TRIMP k');
    Golden::assertMatches($c['DURATION_ONLY_LOAD_PER_HOUR'], Load::DURATION_ONLY_LOAD_PER_HOUR, 'duration load');
    Golden::assertMatches($f['thresholds'], Load::thresholds(), 'thresholds');
    Golden::assertMatches($f['metric_tiers'], Load::METRIC_TIERS, 'metric tiers');
    expect(Load::evidence())->toBe(['metrics' => Load::METRIC_TIERS, 'thresholds' => Load::thresholds()]);
});

it('builds the same CTL/ATL/TSB/ACWR/ramp/monotony/strain curves', function (string $key) {
    $c = Golden::load('load')[$key];
    Golden::assertMatches($c['expected'], Load::buildCurves($c['daily'], $c['start'], $c['end']), $key);
})->with(['curves', 'curves_short', 'curves_empty']);

it('computes Foster monotony and strain like the reference', function () {
    foreach (Golden::load('load')['monotony_strain'] as $i => $case) {
        Golden::assertMatches($case['expected'], Load::monotonyStrain(array_map('floatval', $case['window'])), "window #{$i}");
    }
});

it('says where a number sits, in the reference words, at every band edge', function () {
    $f = Golden::load('load');
    foreach ($f['acwr_verdict'] as $case) {
        expect(Load::acwrVerdict($case['value'] === null ? null : (float) $case['value']))->toBe($case['expected']);
    }
    foreach ($f['tsb_verdict'] as $case) {
        expect(Load::tsbVerdict($case['value'] === null ? null : (float) $case['value']))->toBe($case['expected']);
    }
    foreach ($f['tsb_band'] as $case) {
        Golden::assertMatches($case['expected'], Load::tsbBand($case['value'] === null ? null : (float) $case['value']), 'tsb band');
    }
    foreach ($f['tsb_position'] as $case) {
        expect(Load::tsbPosition($case['value'] === null ? null : (float) $case['value']))->toBe($case['expected']);
    }
    foreach ($f['monotony_verdict'] as $case) {
        expect(Load::monotonyVerdict($case['value'] === null ? null : (float) $case['value']))->toBe($case['expected']);
    }
});

it('measures the CTL change over a number of days', function () {
    $f = Golden::load('load');
    foreach ($f['ctl_change'] as $case) {
        $rows = $case['rows'] ?? $f['curves']['expected'];
        Golden::assertMatches($case['expected'], Load::ctlChange($rows, $case['days']), "ctl change {$case['days']}");
    }
});

it('falls back to duration-only load by sport', function () {
    foreach (Golden::load('load')['duration_only_load'] as $case) {
        Golden::assertMatches($case['expected'], Load::durationOnlyLoad($case['sport_type'], $case['moving_time_s']),
            "{$case['sport_type']} {$case['moving_time_s']}");
    }
});

it('rebuilds the daily load table from activity rows up to today', function () {
    $r = Golden::load('load')['rebuild'];
    Golden::assertMatches($r['expected'], Load::rebuildCurves($r['rows'], $r['today']), 'rebuild');
    expect(Load::rebuildCurves([], $r['today']))->toBe([]);
});
