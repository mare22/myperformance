<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Analytics\Route;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for route shapes and map tracks: synthetic tracks around an arbitrary origin
| (a wobbly 10 km loop, an out-and-back, a 600 m loop run fifteen times, a polyline-only
| route, a short and a stationary track, a straight line) against the reference
| shapes and track rows. Also CPython's hypot and float floor division, which the cell grid and the
| resampling depend on. Tolerance: see Golden; the integer shapes must be identical.
*/

it('keeps the reference constants', function () {
    $c = Golden::load('route')['constants'];
    expect(Route::TRACE_POINTS)->toBe($c['TRACE_POINTS'])
        ->and(Route::EARTH_M)->toBe((float) $c['EARTH_M'])
        ->and(Route::RESAMPLE_M)->toBe((float) $c['RESAMPLE_M'])
        ->and(Route::EPS_MAX_M)->toBe((float) $c['EPS_MAX_M'])
        ->and(Route::STREAM_MIN_PTS)->toBe($c['STREAM_MIN_PTS'])
        ->and(Route::OVERLAP_RATIO)->toBe((float) $c['OVERLAP_RATIO'])
        ->and(Route::MAP_EPS_M)->toBe((float) $c['MAP_EPS_M'])
        ->and(Route::BOX)->toBe($c['BOX']);
});

it('reproduces CPython hypot and floor division bit for bit', function () {
    $f = Golden::load('route');
    foreach ($f['hypot'] as $c) {
        expect(Num::hypot($c['b'][0] - $c['a'][0], $c['b'][1] - $c['a'][1]))->toBe((float) $c['expected']);
    }
    foreach ($f['floordiv12'] as $c) {
        expect(Num::floorDiv((float) $c['x'], 12.0))->toBe((float) $c['expected']);
    }
});

it('decodes polylines like the reference', function () {
    foreach (Golden::load('route')['decode'] as $c) {
        Golden::assertMatches($c['expected'], Route::decodePolyline($c['polyline']), $c['polyline'], 0.0, 0.0);
    }
});

it('projects, resamples and finds the novel stretches like the reference', function () {
    $f = Golden::load('route');
    Golden::assertMatches($f['project']['expected'], Route::project($f['project']['points']), 'project', 1e-12);
    Golden::assertMatches($f['resample']['expected'], Route::resample($f['resample']['points']), 'resample', 0.0, 0.0);
    Golden::assertMatches($f['novel_runs']['expected'], Route::novelRuns($f['novel_runs']['points']), 'novel runs', 0.0, 0.0);
});

it('keeps the same points in Ramer-Douglas-Peucker', function () {
    $s = Golden::load('route')['simplify'];
    foreach ($s['cases'] as $c) {
        expect(Route::simplifyIndices($s['points'], (float) $c['eps']))->toBe($c['kept_idx']);
    }
});

it('draws the same normalised shapes', function () {
    foreach (Golden::load('route')['trace'] as $c) {
        Golden::assertMatches($c['expected'], Route::trace($c['polyline'], $c['budget'], $c['latlng']), $c['name']);
    }
});

it('reduces map tracks to the same points', function () {
    foreach (Golden::load('route')['simplify_latlng'] as $c) {
        Golden::assertMatches($c['expected'], Route::simplifyLatLng($c['points'], $c['budget']), $c['name'], 0.0, 0.0);
    }
});

it('stores the same track rows as the reference derive_tracks', function () {
    foreach (Golden::load('route')['track'] as $c) {
        Golden::assertMatches($c['expected'], Route::track($c['latlng'], $c['polyline']), $c['name']);
    }
});

it('leaves the samples without a GPS fix out of the track', function () {
    $case = collect(Golden::load('route')['track'])->firstWhere('name', 'stream');
    $gaps = [null, null, null];
    $latlng = [...$gaps, ...array_slice($case['latlng'], 0, 40), ...$gaps, ...array_slice($case['latlng'], 40), ...$gaps];

    Golden::assertMatches($case['expected'], Route::track($latlng, null), 'a list');
    Golden::assertMatches($case['expected'], Route::track(['data' => $latlng], null), 'a stream object');
});

it('takes the polyline when the stream has no two GPS fixes', function (array $latlng) {
    $case = collect(Golden::load('route')['track'])->firstWhere('name', 'polyline');

    Golden::assertMatches($case['expected'], Route::track($latlng, $case['polyline']), 'polyline');
    expect(Route::track($latlng, null))->toMatchArray(['track' => null, 'points' => 0, 'source' => null, 'shape' => null]);
})->with([
    'none at all' => [[null, null, null]],
    'a single one' => [[null, [46.3625, 14.11], null]],
]);
