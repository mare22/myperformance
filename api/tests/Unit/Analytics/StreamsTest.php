<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\ActivityMetrics;
use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Analytics\Streams;
use App\Domain\Training\Analytics\StreamSet;
use App\Domain\Training\Analytics\TrainingProfile;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests: synthetic streams (flat run, hilly trail with clamped grades and pauses,
| intervals with standing recoveries, HR dropouts, treadmill without GPS, gym, a descent with
| derived grade and altitude gaps, and the degenerate cases) with the metrics, zone times and
| load the reference Python implementation gave for them. Tolerance: see Golden.
*/

dataset('stream cases', function () {
    foreach (Golden::load('streams')['cases'] as $case) {
        yield $case['name'] => [$case['name']];
    }
});

function streamCase(string $name): array
{
    foreach (Golden::load('streams')['cases'] as $case) {
        if ($case['name'] === $name) {
            return $case;
        }
    }
    throw new RuntimeException("no case {$name}");
}

function goldenProfile(string $key): TrainingProfile
{
    return Golden::profile(Golden::load('streams')['profiles'][$key]);
}

it('keeps the reference constants', function () {
    $c = Golden::load('streams')['constants'];
    expect(Streams::MAX_SAMPLE_GAP_S)->toBe((float) $c['MAX_SAMPLE_GAP_S'])
        ->and(Streams::ALT_SMOOTH_WINDOW)->toBe($c['ALT_SMOOTH_WINDOW'])
        ->and(Streams::ALT_HYSTERESIS_M)->toBe((float) $c['ALT_HYSTERESIS_M'])
        ->and(Streams::FLAT_COST)->toBe((float) $c['FLAT_COST'])
        ->and(Streams::GRADE_CLAMP)->toBe((float) $c['GRADE_CLAMP'])
        ->and(Streams::DOWNHILL_DAMPING)->toBe((float) $c['DOWNHILL_DAMPING'])
        ->and(Streams::NGP_WINDOW_S)->toBe($c['NGP_WINDOW_S'])
        ->and(Streams::MINETTI)->toBe(array_map('floatval', $c['MINETTI']));
});

it('computes the Minetti grade factor with clamp and downhill damping', function () {
    $g = Golden::load('streams')['grade_factor'];
    Golden::assertMatches($g['factors'], Streams::gradeFactor(Golden::nanList($g['grades'])), 'grade factor', 1e-12, 1e-15);
});

it('smooths altitude like the reference moving average', function () {
    foreach (Golden::load('streams')['smooth'] as $i => $case) {
        $actual = Streams::smooth(Golden::nanList($case['values']), $case['window']);
        Golden::assertMatches($case['expected'], $actual, "smooth #{$i}", 0.0, 0.0);
    }
});

it('matches every reference stream metric', function (string $name) {
    $case = streamCase($name);
    $e = $case['expected'];
    $stream = StreamSet::build($case['raw']);
    expect($stream !== null)->toBe($e['built']);
    if ($stream === null) {
        return;
    }
    $a = goldenProfile('A');
    $b = goldenProfile('B');
    $actual = [
        'built' => true,
        'build' => [
            'n' => $stream->n,
            'dt' => $stream->dt,
            'total_time_s' => Num::npSum($stream->dt),
            'moving_time_s' => $stream->movingTimeS(),
            'has_hr' => $stream->hasHr(),
            'has_velocity' => $stream->hasVelocity(),
            'has_altitude' => $stream->hasAltitude(),
            'velocity_is_null' => $stream->velocity === null,
            'grade_is_null' => $stream->grade === null,
            'moving' => $stream->moving,
        ],
        'gap_speed_is_null' => Streams::gapSpeed($stream) === null,
        'elevation_change' => Streams::elevationChange($stream),
        'vam' => Streams::vam($stream),
        'vam_5pct' => Streams::vam($stream, 5.0),
        'gap_summary' => Streams::gapSummary($stream),
        'normalized_graded_speed' => Streams::normalizedGradedSpeed($stream),
        'hr_zone_time' => Streams::hrZoneTime($stream, $a->hrZones),
        'hr_zone_time_b' => Streams::hrZoneTime($stream, $b->hrZones),
        'pace_zone_time_gap' => Streams::paceZoneTime($stream, $a->paceZones, true),
        'pace_zone_time_raw' => Streams::paceZoneTime($stream, $a->paceZones, false),
        'pace_zone_time_b' => Streams::paceZoneTime($stream, $b->paceZones, false),
        'decoupling' => Streams::decoupling($stream),
        'efficiency_factor' => Streams::efficiencyFactor($stream),
        'hr_reserve_avg' => Streams::hrReserveAvg($stream, 48, 192),
        'hr_reserve_avg_bad' => Streams::hrReserveAvg($stream, 60, 60),
        'trimp_m' => Load::trimp($stream, 48, 192.0, 'M'),
        'trimp_f' => Load::trimp($stream, 48, 192.0, 'female'),
        'trimp_none_sex' => Load::trimp($stream, 45.0, 185.0, null),
        'trimp_x_sex' => Load::trimp($stream, 45.0, 185.0, 'x'),
        'hrtss' => Load::hrtss($stream, 48, 192.0, 172.0),
        'hrtss_low_threshold' => Load::hrtss($stream, 48, 192.0, 40.0),
        'rtss' => Load::rtss($stream, 270.0),
        'rtss_slow_threshold' => Load::rtss($stream, 420.0),
    ];
    if (array_key_exists('velocity', $e['build'])) {
        $actual['build']['velocity'] = $stream->velocity;
        $actual['build']['grade'] = $stream->grade;
    }
    if (array_key_exists('gap_speed', $e)) {
        $actual['gap_speed'] = Streams::gapSpeed($stream);
    }
    Golden::assertMatches($e, $actual, $name);
})->with('stream cases');

it('derives the same metrics row and zone rows as the reference derive', function (string $name) {
    $case = streamCase($name);
    foreach (['A', 'B', 'C'] as $key) {
        $expected = $case['derive'][$key];
        unset($expected['metrics']['activity_id']);
        $actual = ActivityMetrics::derive($case['raw'], $case['sport_type'], $case['distance_m'],
            $case['moving_time_s'], goldenProfile($key));
        Golden::assertMatches($expected, $actual, "{$name} profile {$key}");
    }
})->with('stream cases');

it('promotes the same load flavour as the reference compute', function (string $name) {
    $case = streamCase($name);
    $stream = StreamSet::build($case['raw']);
    foreach ($case['compute'] as $entry) {
        $load = Load::compute($stream, goldenProfile($entry['profile']), $case['sport_type'],
            $case['moving_time_s'], $entry['is_run']);
        $actual = ['hrtss' => $load->hrtss, 'rtss' => $load->rtss, 'trimp' => $load->trimp,
            'intensity_factor' => $load->intensityFactor, 'load' => $load->load, 'load_source' => $load->loadSource];
        Golden::assertMatches($entry['result'], $actual, "{$name} {$entry['profile']} run=".json_encode($entry['is_run']));
    }
})->with('stream cases');

it('treats Strava gaps and missing samples as absent, never as zero', function () {
    $stream = StreamSet::build(['time' => [0, 1, 2, 40, 41], 'heartrate' => [100, null, 120, 130, 140]]);
    expect($stream->dt)->toBe([0.0, 1.0, 1.0, 0.0, 1.0])
        ->and(is_nan($stream->hr[1]))->toBeTrue()
        ->and($stream->moving)->toBe([true, true, true, true, true])
        ->and(Streams::gapSpeed($stream))->toBeNull()
        ->and(Streams::elevationChange($stream))->toBe([null, null]);
});
