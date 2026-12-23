<?php

declare(strict_types=1);

use App\Domain\Garmin\GarminStreams;
use App\Domain\Sources\Data\RawFile;
use App\Domain\Training\Analytics\StreamSet;
use Tests\Support\FitBuilder;

/*
| A Garmin FIT file into the app's stream shape: synthetic files from
| Tests\Support\FitBuilder only.
*/

const GS_T0 = 1797751200; // 2026-12-20T07:20:00Z

/**
 * A synthetic 2.1 km run: 3 m/s every second, climbing 2 %, a 40 s pause after the 300th second
 * (at 900 m, in the first kilometre and the first lap), no heart rate in the 50th sample, two laps
 * (the first kilometre and the rest), an hour east of UTC.
 */
function gsRunFit(): string
{
    $b = (new FitBuilder)
        ->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 4315, 'time_created' => GS_T0])
        ->message('event', ['timestamp' => GS_T0, 'event' => 0, 'event_type' => 0]);
    $t = GS_T0;
    $d = 0.0;
    $lapEnd = null;
    for ($i = 0; $i <= 700; $i++) {
        if ($i > 0) {
            $t += $i === 301 ? 41 : 1;
            $d += 3.0;
        }
        if ($lapEnd === null && $d >= 1000) {
            $lapEnd = $t;
        }
        $b->message('record', [
            'timestamp' => $t,
            'position_lat' => FitBuilder::semicircles(46.3625 + $d / 111_000),
            'position_long' => FitBuilder::semicircles(14.11),
            'distance' => $d,
            'enhanced_speed' => 3.0,
            'enhanced_altitude' => 100.0 + 0.02 * $d,
            'heart_rate' => $i === 50 ? null : 140 + intdiv($i, 100),
            'cadence' => 85,
            'fractional_cadence' => 0.5,
            'power' => 240,
            'temperature' => 5,
        ]);
    }

    return $b->message('lap', ['timestamp' => $lapEnd, 'message_index' => 0, 'start_time' => GS_T0, 'total_elapsed_time' => $lapEnd - GS_T0,
        'total_timer_time' => $lapEnd - GS_T0 - 40, 'total_distance' => 1002.0, 'enhanced_avg_speed' => 3.0, 'avg_heart_rate' => 141,
        'avg_cadence' => 85, 'avg_fractional_cadence' => 0.5, 'avg_power' => 240, 'total_ascent' => 20])
        ->message('lap', ['timestamp' => $t, 'message_index' => 1, 'start_time' => $lapEnd, 'total_elapsed_time' => $t - $lapEnd,
            'total_timer_time' => $t - $lapEnd, 'total_distance' => 1098.0, 'enhanced_avg_speed' => 3.0, 'avg_heart_rate' => 145,
            'avg_cadence' => 85, 'total_ascent' => 22])
        ->message('session', ['timestamp' => $t, 'start_time' => GS_T0, 'sport' => 1, 'total_distance' => 2100.0])
        ->message('activity', ['timestamp' => $t, 'local_timestamp' => $t + 3600, 'num_sessions' => 1, 'type' => 0])
        ->bytes();
}

function gsRun(array $over = []): array
{
    return array_replace(['sport_type' => 'Run', 'distance_m' => 2100.0, 'elevation_gain_m' => 42.0, 'utc_offset_s' => 3600], $over);
}

it('turns a FIT run into the stream channels the app already reads', function () {
    $data = (new GarminStreams)->map(RawFile::fit(gsRunFit()), gsRun());
    $c = $data->channels;

    expect(array_keys($c))->toBe(['time', 'distance', 'velocity_smooth', 'altitude', 'heartrate', 'cadence', 'watts', 'temp', 'latlng', 'grade_smooth'])
        ->and($data->sampleCount())->toBe(701)
        ->and(array_slice($c['time'], 299, 4))->toBe([299, 300, 341, 342]) // the pause is a jump in time
        ->and($c['distance'][1])->toBe(3.0)
        ->and($c['velocity_smooth'][1])->toBe(3.0)
        ->and($c['altitude'][100])->toBe(106.0)
        ->and($c['heartrate'][49])->toBe(140)
        ->and($c['heartrate'][50])->toBeNull() // not measured: null, never 0
        ->and($c['cadence'][1])->toBe(85.5)
        ->and($c['watts'][1])->toBe(240)
        ->and($c['temp'][1])->toBe(5)
        ->and($c['latlng'][0])->toBe([46.3625, 14.11])
        ->and($c['grade_smooth'][350])->toBe(2.0)
        ->and($data->deviceName)->toBe('Garmin Forerunner 965')
        ->and($data->utcOffsetS)->toBe(3600);

    // the derive reads it as it reads Strava's streams
    $set = StreamSet::build($data->payload('2026-12-20T09:00:00+00:00')['streams']);
    expect($set->n)->toBe(701)->and($set->hasHr())->toBeTrue()->and($set->hasAltitude())->toBeTrue()
        ->and($set->movingTimeS())->toBe(699.0); // 700 one-second steps, less the one across the pause
});

it('reads the laps with their first and last sample', function () {
    $laps = (new GarminStreams)->map(RawFile::fit(gsRunFit()), gsRun())->laps;

    expect(array_keys($laps))->toBe([1, 2])
        ->and($laps[1])->toMatchArray([
            'start_local' => '2026-12-20 08:20:00', 'distance_m' => 1002.0, 'elapsed_time_s' => 374, 'moving_time_s' => 334,
            'avg_speed_mps' => 3.0, 'avg_hr' => 141, 'avg_cadence' => 85.5, 'avg_watts' => 240, 'elevation_gain_m' => 20,
            'start_index' => 0, 'end_index' => 334, 'strava_lap_id' => null, 'pace_zone' => null,
        ])
        ->and($laps[2]['start_index'])->toBe(334)
        ->and($laps[2]['end_index'])->toBe(700)
        ->and($laps[2]['moving_time_s'])->toBe(366)
        ->and($laps[2]['avg_cadence'])->toBe(85) // no fractional part on file: the whole number
        ->and($laps[2]['avg_watts'])->toBeNull();
});

it('computes splits on foot and best efforts on runs from the samples', function () {
    $run = (new GarminStreams)->map(RawFile::fit(gsRunFit()), gsRun());

    expect(array_column($run->splits, 'distance_m'))->toBe([1000.0, 1000.0, 100.0])
        ->and(array_column($run->splits, 'elapsed_time_s'))->toBe([373, 333, 33]) // the pause is in the first kilometre
        ->and(array_column($run->splits, 'elevation_difference_m'))->toBe([20.0, 20.0, 2.0]);

    $efforts = array_column($run->bestEfforts, null, 'name');
    expect(array_keys($efforts))->toBe(['400m', '1/2 mile', '1k', '1 mile'])
        ->and($efforts['400m']['elapsed_time_s'])->toBe(133)
        ->and($efforts['400m']['start_local'])->toBe('2026-12-20 08:20:00')
        ->and($efforts['1k']['elapsed_time_s'])->toBe(333);

    $walk = (new GarminStreams)->map(RawFile::fit(gsRunFit()), gsRun(['sport_type' => 'Walk']));
    expect($walk->splits)->toHaveCount(3)->and($walk->bestEfforts)->toBe([]); // efforts are for runs

    $ride = (new GarminStreams)->map(RawFile::fit(gsRunFit()), gsRun(['sport_type' => 'Ride']));
    expect($ride->splits)->toBe([])->and($ride->bestEfforts)->toBe([]);
});

it('keeps a gym session to what was measured', function () {
    $b = (new FitBuilder)->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 3906]);
    for ($i = 0; $i < 120; $i++) {
        $b->message('record', ['timestamp' => GS_T0 + $i, 'heart_rate' => 100 + intdiv($i, 10)]);
    }
    $b->message('lap', ['timestamp' => GS_T0 + 119, 'start_time' => GS_T0, 'total_elapsed_time' => 119, 'total_timer_time' => 119,
        'total_distance' => 0.0, 'total_ascent' => 0, 'avg_heart_rate' => 105]);
    $gym = (new GarminStreams)->map(RawFile::fit($b->bytes()), ['sport_type' => 'WeightTraining', 'distance_m' => null, 'elevation_gain_m' => null]);

    expect(array_keys($gym->channels))->toBe(['time', 'heartrate'])
        ->and($gym->splits)->toBe([])->and($gym->bestEfforts)->toBe([])
        ->and($gym->laps[1]['distance_m'])->toBeNull()      // 0 m on a session without a distance is no measurement
        ->and($gym->laps[1]['elevation_gain_m'])->toBeNull()
        ->and($gym->laps[1]['start_local'])->toBeNull()     // neither the row nor the file says the offset
        ->and($gym->deviceName)->toBe('Garmin fēnix 7');
});

it('makes one sample of records that share a second', function () {
    $fit = (new FitBuilder)
        ->message('record', ['timestamp' => GS_T0, 'heart_rate' => 120])
        ->message('record', ['timestamp' => GS_T0, 'distance' => 0.0, 'heart_rate' => null])
        ->message('record', ['timestamp' => GS_T0 + 1, 'heart_rate' => 121, 'distance' => 3.0])
        ->bytes();
    $c = (new GarminStreams)->map(RawFile::fit($fit), gsRun())->channels;

    expect($c['time'])->toBe([0, 1])->and($c['heartrate'])->toBe([120, 121])->and($c['distance'])->toBe([0.0, 3.0]);
});

it('has no samples for a file without any, and reads only FIT', function () {
    $none = (new GarminStreams)->map(RawFile::none(RawFile::FIT), gsRun());
    expect($none->isEmpty())->toBeTrue()->and($none->payload('x')['empty'])->toBeTrue();

    $noRecords = (new GarminStreams)->map(RawFile::fit((new FitBuilder)->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 4315])->bytes()), gsRun());
    expect($noRecords->isEmpty())->toBeTrue()->and($noRecords->deviceName)->toBe('Garmin Forerunner 965');

    expect(fn () => (new GarminStreams)->map(RawFile::stravaStreams(['time' => [0]]), gsRun()))->toThrow(InvalidArgumentException::class);
});
