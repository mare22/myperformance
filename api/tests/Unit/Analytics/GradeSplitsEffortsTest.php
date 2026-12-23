<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\BestEfforts;
use App\Domain\Training\Analytics\Grade;
use App\Domain\Training\Analytics\Splits;
use App\Domain\Training\Analytics\StreamSet;

/*
| Grade, Splits and BestEfforts: what Strava sends and a Garmin FIT file does not, computed from
| the samples. Synthetic streams whose answers can be worked out by hand.
*/

/**
 * A run sampled every second: $segments is a list of [seconds, m/s]; altitude rises $slope metres
 * per metre; a pause after $pauseAt seconds adds $pauseS seconds without a sample.
 *
 * @param  list<array{0: int, 1: float}>  $segments
 * @return array<string, list<mixed>>
 */
function gseRun(array $segments, float $slope = 0.0, ?float $hr = 150.0, ?int $pauseAt = null, int $pauseS = 0, bool $withAltitude = true): array
{
    $time = [0];
    $distance = [0.0];
    $t = 0;
    $d = 0.0;
    $speed = [$segments[0][1]];
    foreach ($segments as [$seconds, $v]) {
        for ($k = 0; $k < $seconds; $k++) {
            $t += ($pauseAt !== null && $t === $pauseAt) ? 1 + $pauseS : 1;
            $d += $v;
            $time[] = $t;
            $distance[] = $d;
            $speed[] = $v;
        }
    }
    $raw = ['time' => $time, 'distance' => $distance, 'velocity_smooth' => $speed,
        'heartrate' => array_fill(0, count($time), $hr)];
    if ($withAltitude) {
        $raw['altitude'] = array_map(fn ($x) => 100.0 + $slope * $x, $distance);
    }

    return $raw;
}

function gseSet(array $raw): StreamSet
{
    $raw['grade_smooth'] ??= isset($raw['altitude']) ? Grade::smooth($raw['distance'], $raw['altitude']) : null;

    return StreamSet::build(array_filter($raw, fn ($v) => $v !== null));
}

it('takes a smoothed grade across about fifty metres', function () {
    $run = gseRun([[600, 4.0]], slope: 0.05);
    $grade = Grade::smooth($run['distance'], $run['altitude']);

    expect($grade)->toHaveCount(601)
        ->and(array_unique(array_slice($grade, 20, 560)))->toBe([0 => 5.0]) // the edges lean in: the smoothing pads them
        ->and($grade[0])->toBeGreaterThan(4.0)->toBeLessThan(5.0);

    $flat = gseRun([[100, 4.0]]);
    expect(array_unique(Grade::smooth($flat['distance'], $flat['altitude'])))->toBe([0 => 0.0]);
});

it('has no grade where it is not known, rather than a flat zero', function () {
    // standing still: no distance covered across the window
    expect(array_unique(Grade::smooth(array_fill(0, 30, 500.0), array_fill(0, 30, 120.0))))->toBe([0 => null]);
    // no altitude at all, no distance at all, nothing to compare
    expect(Grade::smooth([0.0, 4.0, 8.0], [null, null, null]))->toBeNull()
        ->and(Grade::smooth([null, null], [100.0, 101.0]))->toBeNull()
        ->and(Grade::smooth([0.0], [100.0]))->toBeNull()
        ->and(Grade::smooth([0.0, 1.0], [100.0]))->toBeNull();
    // the distance arrives late: the samples before it have no grade
    $g = Grade::smooth([null, null, 0.0, 20.0, 40.0, 60.0], [100.0, 100.0, 100.0, 101.0, 102.0, 103.0]);
    expect(array_slice($g, 0, 2))->toBe([null, null])->and($g[4])->toBeFloat();
});

it('splits a run per kilometre, the rest as a shorter last split', function () {
    $splits = Splits::metric(gseSet(gseRun([[625, 4.0]], slope: 0.01)));

    expect(array_keys($splits))->toBe([1, 2, 3])
        ->and(array_column($splits, 'distance_m'))->toBe([1000.0, 1000.0, 500.0])
        ->and(array_column($splits, 'elapsed_time_s'))->toBe([250, 250, 125])
        ->and(array_column($splits, 'moving_time_s'))->toBe([250, 250, 125])
        ->and(array_column($splits, 'elevation_difference_m'))->toBe([10.0, 10.0, 5.0])
        ->and(array_column($splits, 'avg_speed_mps'))->toBe([4.0, 4.0, 4.0])
        ->and(array_column($splits, 'avg_hr'))->toBe([150.0, 150.0, 150.0])
        ->and(array_unique(array_column($splits, 'pace_zone')))->toBe([null]);
    // uphill, the grade-adjusted speed is faster than the real one
    foreach ($splits as $split) {
        expect($split['avg_gap_speed_mps'])->toBeGreaterThan(4.0);
    }
});

it('counts a pause in the elapsed time of its split but not in the moving time', function () {
    $splits = Splits::metric(gseSet(gseRun([[500, 4.0]], pauseAt: 400, pauseS: 60)));

    expect(array_column($splits, 'elapsed_time_s'))->toBe([250, 310])
        ->and(array_column($splits, 'moving_time_s'))->toBe([250, 249])
        ->and($splits[2]['avg_speed_mps'])->toBe(round(1000 / 249, 3));
});

it('shares a sample that crosses a kilometre between both splits', function () {
    // 3 m/s: the 1000 m mark falls a third of the way into the 334th sample
    $splits = Splits::metric(gseSet(gseRun([[400, 3.0]])));

    expect($splits[1]['distance_m'])->toBe(1000.0)
        ->and($splits[1]['elapsed_time_s'])->toBe(333)
        ->and($splits[2]['distance_m'])->toBe(200.0)
        ->and($splits[2]['elapsed_time_s'])->toBe(67);
});

it('leaves a split figure empty when the stream cannot support it', function () {
    $raw = gseRun([[500, 4.0]], hr: null, withAltitude: false);
    $splits = Splits::metric(gseSet($raw));

    expect($splits[1]['avg_hr'])->toBeNull()
        ->and($splits[1]['elevation_difference_m'])->toBeNull()
        ->and($splits[1]['avg_gap_speed_mps'])->toBe($splits[1]['avg_speed_mps']); // no grade: flat

    expect(Splits::metric(StreamSet::build(['time' => [0, 1, 2], 'heartrate' => [100, 101, 102]])))->toBeNull()
        ->and(array_keys(Splits::metric(gseSet(gseRun([[500, 4.0]])))))->toBe([1, 2]); // exactly 2 km: no empty third
});

it('finds the fastest stretch over each standard distance', function () {
    // 1 km at 4 m/s, 1 km at 5 m/s, 500 m at 4 m/s
    $efforts = BestEfforts::fromStreams(gseSet(gseRun([[250, 4.0], [200, 5.0], [125, 4.0]])));
    $by = array_column($efforts, null, 'name');

    expect(array_keys($efforts))->toBe([1, 2, 3, 4]) // 2.5 km: no two miles
        ->and(array_column($efforts, 'name'))->toBe(['400m', '1/2 mile', '1k', '1 mile'])
        ->and($by['400m']['elapsed_time_s'])->toBe(80)
        ->and($by['1k']['elapsed_time_s'])->toBe(200)
        ->and($by['1k']['distance_m'])->toBe(1000.0)
        ->and($by['1k']['moving_time_s'])->toBe(200)
        // a mile: the fast kilometre and 609 m at 4 m/s
        ->and($by['1 mile']['elapsed_time_s'])->toBe((int) round(200 + 609 / 4))
        ->and($by['1k']['start_index'])->toBe(250)
        ->and($by['400m']['start_index'])->toBe(250) // equally fast stretches: the earliest
        ->and($by['1k']['end_index'])->toBe(450)
        ->and($by['400m']['pr_rank'])->toBeNull()
        ->and($by['400m']['start_local'])->toBeNull();
});

it('counts a pause inside an effort, as Strava does, and skips distances longer than the run', function () {
    $efforts = BestEfforts::fromStreams(gseSet(gseRun([[300, 4.0]], pauseAt: 100, pauseS: 30)));
    $by = array_column($efforts, null, 'name');

    expect(array_keys($by))->toBe(['400m', '1/2 mile', '1k'])
        ->and($by['400m']['elapsed_time_s'])->toBe(100) // a stretch without the pause
        ->and($by['1k']['elapsed_time_s'])->toBe(280)   // 250 s running and the 30 s pause
        ->and(BestEfforts::fromStreams(StreamSet::build(['time' => [0, 1], 'heartrate' => [1, 2]])))->toBe([]);
});
