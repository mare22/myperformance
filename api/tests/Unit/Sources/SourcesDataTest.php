<?php

declare(strict_types=1);

use App\Domain\Sources\Data\Grant;
use App\Domain\Sources\Data\RawFile;
use App\Domain\Sources\Data\StreamData;
use App\Domain\Sources\SportFamily;
use App\Models\Enums\SourceProvider;

/*
| The provider-neutral building blocks of the activity sources: pure values, no database.
*/

it('keeps a provider\'s answer for the samples apart from having none', function () {
    $streams = RawFile::stravaStreams(['time' => ['data' => [0, 1]]]);
    expect($streams->kind)->toBe(RawFile::STRAVA_STREAMS)->and($streams->empty)->toBeFalse()
        ->and(RawFile::stravaStreams([])->empty)->toBeTrue()
        ->and(RawFile::stravaStreams(null)->payload)->toBeNull();

    $fit = RawFile::fit("\x0e\x10");
    expect($fit->kind)->toBe(RawFile::FIT)->and($fit->payload)->toBe("\x0e\x10")->and($fit->empty)->toBeFalse()
        ->and(RawFile::none(RawFile::FIT)->empty)->toBeTrue();

    expect(fn () => RawFile::fit(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RawFile::none('gpx'))->toThrow(InvalidArgumentException::class);
});

it('writes a stream payload in the shape the Strava inbox writes', function () {
    $data = new StreamData(['time' => [0, 1, 2], 'heartrate' => [120, null, 122]]);
    expect($data->sampleCount())->toBe(3)->and($data->isEmpty())->toBeFalse()
        ->and($data->payload('2026-12-21T08:00:00+00:00'))->toBe([
            'streams' => ['time' => [0, 1, 2], 'heartrate' => [120, null, 122]],
            'fetched' => '2026-12-21T08:00:00+00:00',
            'empty' => false,
        ]);

    $none = (new StreamData([]))->payload('2026-12-21T08:00:00+00:00');
    expect($none['empty'])->toBeTrue()->and(json_encode($none['streams']))->toBe('{}');
});

it('never shows a credential or a token in a dump', function () {
    $grant = new Grant('a1b2-guid', 'secret-key-value', 'jwt-value', scopes: ['read']);
    $dump = print_r($grant, true).var_export($grant->__debugInfo(), true);
    expect($dump)->not->toContain('secret-key-value')->not->toContain('jwt-value')
        ->and($grant->__debugInfo()['externalAccountId'])->toBe('a1b2-guid');
});

it('knows two providers', function () {
    expect(SourceProvider::values())->toBe(['strava', 'garmin']);
});

it('groups sport types into families that can be the same session', function (?string $sport, string $family) {
    expect(SportFamily::of($sport))->toBe($family);
})->with([
    ['Run', SportFamily::FOOT], ['TrailRun', SportFamily::FOOT], ['Walk', SportFamily::FOOT], ['Hike', SportFamily::FOOT],
    ['VirtualRun', SportFamily::FOOT], ['Ride', SportFamily::RIDE], ['GravelRide', SportFamily::RIDE],
    ['VirtualRide', SportFamily::RIDE], ['Swim', SportFamily::SWIM], ['WeightTraining', SportFamily::GYM],
    ['Workout', SportFamily::GYM], ['Yoga', SportFamily::GYM], ['Tennis', SportFamily::OTHER],
    ['AlpineSki', SportFamily::OTHER], [null, SportFamily::OTHER],
]);
