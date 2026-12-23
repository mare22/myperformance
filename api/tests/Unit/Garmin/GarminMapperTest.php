<?php

declare(strict_types=1);

use App\Domain\Garmin\GarminMapper;
use App\Domain\Garmin\GarminSports;
use Carbon\CarbonImmutable;

/*
| A Garmin Personal API record ({summary, detail, fetched}) into the activities row, and Garmin's
| activity types in Strava's vocabulary. Synthetic records in the API's shapes
| (the field names of the Personal API's OpenAPI document); no real activity.
*/

/** @return array<string, mixed> a list summary as /activitylist-service/... returns one */
function gmSummary(array $over = []): array
{
    return array_replace([
        'activityId' => 21000000001,
        'activityName' => 'Fruška jutro',
        'description' => null,
        'startTimeLocal' => '2026-12-20 07:30:00',
        'startTimeGMT' => '2026-12-20 06:30:00',
        'activityType' => ['typeId' => 6, 'typeKey' => 'trail_running', 'parentTypeId' => 1],
        'eventType' => ['typeId' => 9, 'typeKey' => 'uncategorized'],
        'distance' => 12345.6,
        'duration' => 5400.5,
        'elapsedDuration' => 5520.2,
        'movingDuration' => 5300.0,
        'elevationGain' => 410.0,
        'elevationLoss' => 405.0,
        'minElevation' => 180.0,
        'maxElevation' => 520.4,
        'averageSpeed' => 2.286,
        'maxSpeed' => 4.1,
        'startLatitude' => 45.15,
        'startLongitude' => 19.82,
        'hasPolyline' => true,
        'calories' => 980.0,
        'averageHR' => 148.0,
        'maxHR' => 176.0,
        'averageRunningCadenceInStepsPerMinute' => 162.0,
        'avgPower' => 260.0,
        'normPower' => 275.0,
        'privacy' => ['typeId' => 2, 'typeKey' => 'private'],
        'manufacturer' => 'GARMIN',
        'manualActivity' => false,
    ], $over);
}

/** @return array<string, mixed> */
function gmRecord(array $summary, ?array $detail = null): array
{
    $record = ['summary' => $summary, 'fetched' => ['summary' => '2026-12-20T08:00:00+00:00']];
    if ($detail !== null) {
        $record['detail'] = $detail;
        $record['fetched']['detail'] = '2026-12-20T08:01:00+00:00';
    }

    return $record;
}

it('maps a listed trail run into the activities row', function () {
    $row = (new GarminMapper)->activity(gmRecord(gmSummary()));

    expect($row)->toMatchArray([
        'garmin_activity_id' => 21000000001,
        'strava_id' => null,
        'source' => 'garmin',
        'name' => 'Fruška jutro',
        'description' => null,
        'sport_type' => 'TrailRun',
        'workout_type' => null,
        'start_local' => '2026-12-20 07:30:00',
        'local_date' => '2026-12-20',
        'timezone' => null, // only the detail says
        'utc_offset_s' => 3600,
        'distance_m' => 12345.6,
        'moving_time_s' => 5300,
        'elapsed_time_s' => 5520,
        'elevation_gain_m' => 410.0,
        'elevation_loss_m' => 405.0,
        'elev_high_m' => 520.4,
        'elev_low_m' => 180.0,
        'avg_speed_mps' => 2.286,
        'max_speed_mps' => 4.1,
        'avg_hr' => 148.0,
        'max_hr' => 176.0,
        'has_heartrate' => true,
        'avg_cadence' => 81.0, // 162 steps a minute, per leg as Strava stores it
        'avg_watts' => 260.0,
        'weighted_avg_watts' => 275.0,
        'device_watts' => true,
        'calories' => 980.0,
        'suffer_score' => null,
        'perceived_exertion' => null,
        'has_gps' => true,
        'trainer' => false,
        'manual' => false,
        'is_private' => true,
        'visibility' => 'private',
        'external_id' => null,
        'summary_polyline' => null,
        'detail_synced_at' => null,
    ])
        ->and($row['start_utc']->toIso8601String())->toBe('2026-12-20T06:30:00+00:00')
        ->and($row['summary_synced_at']->toIso8601String())->toBe('2026-12-20T08:00:00+00:00')
        // the device comes from the FIT file: the key is left out, so the column is left alone
        ->and($row)->not->toHaveKey('device_name');
});

it('takes the detail\'s fuller figures over the list\'s, never a null over a value', function () {
    $detail = [
        'activityId' => 21000000001,
        'timeZoneUnitDTO' => ['unitId' => 124, 'unitKey' => 'Europe/Belgrade', 'timeZone' => 'Europe/Belgrade'],
        'metadataDTO' => ['manualActivity' => false, 'trimmed' => false],
        'summaryDTO' => [
            'startTimeLocal' => '2026-12-20T07:30:00.0', 'startTimeGMT' => '2026-12-20T06:30:00.0',
            'distance' => 12350.0, 'averageRunCadence' => 164.0, 'averageHR' => null,
            'directWorkoutRpe' => 70, 'averagePower' => 262.0, 'normalizedPower' => 277.0,
        ],
    ];
    $row = (new GarminMapper)->activity(gmRecord(gmSummary(), $detail));

    expect($row['timezone'])->toBe('Europe/Belgrade')
        ->and($row['distance_m'])->toBe(12350.0)
        ->and($row['avg_cadence'])->toBe(82.0)
        ->and($row['avg_hr'])->toBe(148.0) // the detail's null does not erase the list's value
        ->and($row['perceived_exertion'])->toBe(7.0)
        ->and($row['avg_watts'])->toBe(262.0)
        ->and($row['weighted_avg_watts'])->toBe(277.0)
        ->and($row['detail_synced_at']->toIso8601String())->toBe('2026-12-20T08:01:00+00:00');
});

it('keeps the activity\'s own wall clock, wherever it happened', function (string $local, string $gmt, string $date, int $offset) {
    $row = (new GarminMapper)->activity(gmRecord(gmSummary(['startTimeLocal' => $local, 'startTimeGMT' => $gmt])));

    expect($row['local_date'])->toBe($date)->and($row['utc_offset_s'])->toBe($offset)
        ->and($row['start_utc']->getTimestamp())->toBe(CarbonImmutable::parse($gmt, 'UTC')->getTimestamp());
})->with([
    'a late evening at home' => ['2026-12-20 23:30:00', '2026-12-20 22:30:00', '2026-12-20', 3600],
    'the next morning in Tokyo' => ['2026-12-21 06:00:00', '2026-12-20 21:00:00', '2026-12-21', 32400],
    'summer time' => ['2026-07-10 06:00:00', '2026-07-10 04:00:00', '2026-07-10', 7200],
]);

it('reads a measured nothing as missing, never as zero', function () {
    $gym = (new GarminMapper)->activity(gmRecord(gmSummary([
        'activityType' => ['typeKey' => 'strength_training'], 'distance' => 0.0, 'averageSpeed' => 0.0, 'maxSpeed' => 0.0,
        'elevationGain' => 0.0, 'elevationLoss' => 0.0, 'minElevation' => 0.0, 'maxElevation' => 0.0,
        'averageRunningCadenceInStepsPerMinute' => null, 'avgPower' => null, 'normPower' => null, 'hasPolyline' => false,
        'startLatitude' => null, 'startLongitude' => null,
    ])));

    expect($gym)->toMatchArray([
        'sport_type' => 'WeightTraining', 'trainer' => true, 'distance_m' => null, 'avg_speed_mps' => null,
        'max_speed_mps' => null, 'elevation_gain_m' => null, 'elevation_loss_m' => null, 'elev_high_m' => null,
        'elev_low_m' => null, 'avg_cadence' => null, 'avg_watts' => null, 'device_watts' => null, 'has_gps' => false,
    ]);

    $treadmill = (new GarminMapper)->activity(gmRecord(gmSummary([
        'activityType' => ['typeKey' => 'treadmill_running'], 'elevationGain' => 0.0, 'hasPolyline' => false,
        'startLatitude' => null, 'startLongitude' => null, 'averageHR' => null, 'maxHR' => null,
    ])));
    expect($treadmill)->toMatchArray([
        'sport_type' => 'Run', 'trainer' => true, 'distance_m' => 12345.6, 'elevation_gain_m' => null,
        'avg_cadence' => 81.0, 'avg_hr' => null, 'has_heartrate' => false, 'has_gps' => false,
    ]);

    // a flat run outdoors with an altitude is a measured flat: 0 m of climb
    $flat = (new GarminMapper)->activity(gmRecord(gmSummary(['activityType' => ['typeKey' => 'running'], 'elevationGain' => 0.0])));
    expect($flat['elevation_gain_m'])->toBe(0.0);
});

it('keeps bike and swim cadence as they are, and none for other sports', function () {
    $mapper = new GarminMapper;
    $ride = $mapper->activity(gmRecord(gmSummary(['activityType' => ['typeKey' => 'road_biking'], 'averageBikingCadenceInRevPerMinute' => 88.0])));
    $swim = $mapper->activity(gmRecord(gmSummary(['activityType' => ['typeKey' => 'lap_swimming'], 'averageSwimCadenceInStrokesPerMinute' => 30.0])));
    $tennis = $mapper->activity(gmRecord(gmSummary(['activityType' => ['typeKey' => 'tennis']])));

    expect($ride['avg_cadence'])->toBe(88.0)->and($ride['sport_type'])->toBe('Ride')
        ->and($swim['avg_cadence'])->toBe(30.0)->and($swim['trainer'])->toBeTrue()
        ->and($tennis['avg_cadence'])->toBeNull()->and($tennis['sport_type'])->toBe('Tennis');
});

it('reads a race, a manual entry and Garmin\'s RPE', function () {
    $mapper = new GarminMapper;
    expect($mapper->activity(gmRecord(gmSummary(['eventType' => ['typeKey' => 'race']])))['workout_type'])->toBe(1)
        ->and($mapper->activity(gmRecord(gmSummary(['manualActivity' => true])))['manual'])->toBeTrue()
        ->and($mapper->activity(gmRecord(gmSummary(['privacy' => ['typeKey' => 'public']]))))->toMatchArray(['is_private' => false, 'visibility' => 'public']);

    foreach ([10 => 1.0, 50 => 5.0, 100 => 10.0, 0 => null, 5 => null, 120 => null] as $raw => $rpe) {
        $row = $mapper->activity(gmRecord(gmSummary(), ['summaryDTO' => ['directWorkoutRpe' => $raw]]));
        expect($row['perceived_exertion'])->toBe($rpe);
    }
});

it('refuses a record without an id or a start time', function (array $over) {
    expect((new GarminMapper)->activity(gmRecord(gmSummary($over))))->toBeNull();
})->with([
    'no id' => [['activityId' => null]],
    'a zero id' => [['activityId' => 0]],
    'no GMT start' => [['startTimeGMT' => null]],
    'no local start' => [['startTimeLocal' => 'yesterday']],
]);

it('puts Garmin\'s activity types in Strava\'s vocabulary', function (?string $key, string $sport, bool $indoors, bool $known) {
    expect(GarminSports::map($key))->toBe(['sport_type' => $sport, 'trainer' => $indoors, 'known' => $known]);
})->with([
    // types the map knows by name
    ['running', 'Run', false, true], ['trail_running', 'TrailRun', false, true], ['treadmill_running', 'Run', true, true],
    ['strength_training', 'WeightTraining', true, true], ['hiking', 'Hike', false, true], ['walking', 'Walk', false, true],
    ['tennis', 'Tennis', false, true], ['road_biking', 'Ride', false, true], ['table_tennis', 'TableTennis', true, true],
    ['resort_skiing_snowboarding_ws', 'AlpineSki', false, true], ['lap_swimming', 'Swim', true, true],
    ['indoor_cardio', 'Workout', true, true], ['kayaking_v2', 'Kayaking', false, true], ['yoga', 'Yoga', true, true],
    ['stand_up_paddleboarding_v2', 'StandUpPaddling', false, true], ['virtual_run', 'VirtualRun', true, true],
    ['Trail_Running', 'TrailRun', false, true],
    // types the map does not know, read by their words
    ['indoor_trail_running_v3', 'TrailRun', true, false], ['night_running', 'Run', false, false],
    ['trail_biking', 'Ride', false, false], ['virtual_cycling_v2', 'Ride', true, false],
    ['open_water_swimming_v9', 'Swim', false, false], ['axe_throwing', 'Workout', false, false],
    [null, 'Workout', false, false], ['', 'Workout', false, false],
]);
