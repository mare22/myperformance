<?php

declare(strict_types=1);

use App\Domain\Garmin\Fit\FitDecoder;
use App\Domain\Garmin\Fit\FitException;
use App\Domain\Garmin\Fit\FitProfile;
use App\Domain\Garmin\Fit\GarminProducts;
use Tests\Support\FitBuilder;

/*
| The FIT decoder against synthetic files only: every byte
| here comes from Tests\Support\FitBuilder or is written by hand below. Field numbers, scales and
| offsets are FitProfile's, checked against the FIT SDK profile 21.223.0.
*/

const FITDEC_T0 = 1797751200; // 2026-12-20T07:20:00Z, a synthetic morning

/** A small synthetic run: the file id, the watch, a timer start, records, a lap, a session, the activity. */
function fitdecRun(FitBuilder $b, int $samples = 3, int $start = FITDEC_T0): FitBuilder
{
    $b->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 4315, 'serial_number' => 123456, 'time_created' => $start])
        ->message('device_info', ['timestamp' => $start, 'device_index' => 0, 'manufacturer' => 1, 'product' => 4315, 'software_version' => 12.34])
        ->message('event', ['timestamp' => $start, 'event' => 0, 'event_type' => 0]);
    for ($i = 0; $i < $samples; $i++) {
        $b->message('record', [
            'timestamp' => $start + $i,
            'position_lat' => FitBuilder::semicircles(46.3625 + $i * 0.0001),
            'position_long' => FitBuilder::semicircles(14.11),
            'enhanced_altitude' => 117.4 + $i,
            'heart_rate' => 120 + $i,
            'cadence' => 85,
            'fractional_cadence' => 0.5,
            'distance' => 2.5 * $i,
            'enhanced_speed' => 2.512,
            'power' => 250,
            'temperature' => -3,
        ]);
    }
    $end = $start + $samples - 1;

    return $b->message('lap', ['timestamp' => $end, 'message_index' => 0, 'start_time' => $start, 'total_elapsed_time' => $samples - 1,
        'total_timer_time' => $samples - 1, 'total_distance' => 2.5 * ($samples - 1), 'avg_heart_rate' => 121, 'avg_cadence' => 85,
        'avg_fractional_cadence' => 0.5, 'enhanced_avg_speed' => 2.5, 'total_ascent' => 3])
        ->message('session', ['timestamp' => $end, 'start_time' => $start, 'sport' => 1, 'sub_sport' => 0,
            'total_elapsed_time' => $samples - 1, 'total_distance' => 2.5 * ($samples - 1), 'avg_heart_rate' => 121])
        ->message('activity', ['timestamp' => $end, 'local_timestamp' => $end + 3600, 'num_sessions' => 1, 'type' => 0]);
}

/** Hand-written records wrapped in a valid header and CRC. */
function fitdecWrap(string $data): string
{
    $header = pack('CCvV', 14, 0x20, 2132, strlen($data)).'.FIT';
    $file = $header.pack('v', FitDecoder::crc($header)).$data;

    return $file.pack('v', FitDecoder::crc($file));
}

it('reads every kind of field the app uses, in real units', function () {
    $fit = FitDecoder::decode(fitdecRun(new FitBuilder)->bytes());

    expect($fit->files)->toBe(1)->and($fit->protocolVersion)->toBe(0x20)->and($fit->profileVersion)->toBe(2132)
        ->and($fit->first('file_id'))->toBe(['type' => 4, 'manufacturer' => 1, 'product' => 4315, 'serial_number' => 123456, 'time_created' => FITDEC_T0])
        ->and($fit->creator())->toBe(['manufacturer' => 1, 'product' => 4315, 'product_name' => null])
        ->and($fit->first('device_info')['software_version'])->toEqualWithDelta(12.34, 1e-9)
        ->and($fit->first('event'))->toBe(['timestamp' => FITDEC_T0, 'event' => 0, 'event_type' => 0]);

    $records = $fit->records();
    expect($records)->toHaveCount(3);
    $r = $records[1];
    expect($r['timestamp'])->toBe(FITDEC_T0 + 1)
        ->and($r['position_lat'])->toBe(FitBuilder::semicircles(46.3626))
        ->and($r['enhanced_altitude'])->toEqualWithDelta(118.4, 1e-9)
        ->and($r['heart_rate'])->toBe(121)
        ->and($r['cadence'])->toBe(85)
        ->and($r['fractional_cadence'])->toBe(0.5)
        ->and($r['distance'])->toEqualWithDelta(2.5, 1e-9)
        ->and($r['enhanced_speed'])->toEqualWithDelta(2.512, 1e-9)
        ->and($r['power'])->toBe(250)
        ->and($r['temperature'])->toBe(-3);

    $lap = $fit->laps()[0];
    expect($lap['start_time'])->toBe(FITDEC_T0)->and($lap['total_timer_time'])->toEqualWithDelta(2.0, 1e-9)
        ->and($lap['total_distance'])->toEqualWithDelta(5.0, 1e-9)->and($lap['enhanced_avg_speed'])->toEqualWithDelta(2.5, 1e-9)
        ->and($lap['total_ascent'])->toBe(3)
        ->and($fit->sessions()[0]['sport'])->toBe(1)
        ->and($fit->utcOffsetSeconds())->toBe(3600);
});

it('reads FIT\'s "no value" as null, never as zero', function () {
    $fit = FitDecoder::decode((new FitBuilder)
        ->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => null, 'serial_number' => null])
        ->message('record', ['timestamp' => FITDEC_T0, 'position_lat' => null, 'position_long' => null, 'heart_rate' => null,
            'cadence' => null, 'distance' => null, 'enhanced_speed' => null, 'power' => null, 'temperature' => null, 'enhanced_altitude' => null])
        ->bytes());

    expect($fit->first('file_id'))->toBe(['type' => 4, 'manufacturer' => 1, 'product' => null, 'serial_number' => null])
        ->and($fit->records()[0])->toBe(['timestamp' => FITDEC_T0, 'position_lat' => null, 'position_long' => null, 'heart_rate' => null,
            'cadence' => null, 'distance' => null, 'enhanced_speed' => null, 'power' => null, 'temperature' => null, 'enhanced_altitude' => null])
        ->and($fit->utcOffsetSeconds())->toBeNull();
});

it('reads a big-endian file exactly like a little-endian one', function () {
    $little = FitDecoder::decode(fitdecRun(new FitBuilder)->bytes());
    $big = FitDecoder::decode(fitdecRun(new FitBuilder(bigEndian: true))->bytes());

    expect($big->messages)->toEqual($little->messages);
});

it('rebuilds compressed timestamps across the 32-second wrap and after a long pause', function () {
    $b = (new FitBuilder)->message('record', ['timestamp' => FITDEC_T0, 'heart_rate' => 100])->compressed();
    $times = [FITDEC_T0];
    for ($i = 1; $i < 70; $i++) {
        $times[] = FITDEC_T0 + $i;
    }
    $times[] = FITDEC_T0 + 69 + 45; // a pause: too long for a compressed header, a full timestamp again
    $times[] = FITDEC_T0 + 69 + 46;
    foreach (array_slice($times, 1) as $t) {
        $b->message('record', ['timestamp' => $t, 'heart_rate' => 100]);
    }
    $bytes = $b->bytes();

    expect(array_column(FitDecoder::decode($bytes)->records(), 'timestamp'))->toBe($times)
        // most records really are compressed: a full record is 1 + 4 + 1 bytes, a compressed one 1 + 1
        ->and(strlen($bytes))->toBeLessThan(14 + 2 + 72 * 6);
});

it('skips developer fields by their size', function () {
    $plain = FitDecoder::decode(fitdecRun(new FitBuilder)->bytes());
    $withDev = FitDecoder::decode(fitdecRun(new FitBuilder(developerField: true))->bytes());

    expect($withDev->messages)->toEqual($plain->messages);
});

it('reads files chained one after another', function () {
    $fit = FitDecoder::decode(fitdecRun(new FitBuilder, 2)->bytes().fitdecRun(new FitBuilder, 3, FITDEC_T0 + 600)->bytes()."\0\0");

    expect($fit->files)->toBe(2)->and($fit->records())->toHaveCount(5)
        ->and($fit->records()[4]['timestamp'])->toBe(FITDEC_T0 + 602);
});

it('skips messages and fields the profile does not read', function () {
    $data = "\x41\x00\x00".pack('v', 999)."\x01"."\x01\x01\x02" // local 1: an unknown message, one uint8
        ."\x01\x07"                                               // its data
        ."\x42\x00\x00".pack('v', 20)."\x03"                      // local 2: a record with an unknown field 200
        ."\xFD\x04\x86"."\xC8\x01\x02"."\x03\x01\x02"
        ."\x02".pack('V', FITDEC_T0 - FitProfile::EPOCH)."\x2A"."\x8C";
    $fit = FitDecoder::decode(fitdecWrap($data));

    expect(array_keys($fit->messages))->toBe(['record'])
        ->and($fit->records()[0])->toBe(['timestamp' => FITDEC_T0, 'heart_rate' => 140]);
});

it('refuses a broken checksum, and reads it anyway when asked not to check', function () {
    $bytes = fitdecRun(new FitBuilder)->bytes(breakCrc: true);
    expect(fn () => FitDecoder::decode($bytes))->toThrow(fn (FitException $e) => expect($e->reason)->toBe('crc'))
        ->and(FitDecoder::decode($bytes, checkCrc: false)->records())->toHaveCount(3);

    $badHeader = fitdecRun(new FitBuilder)->bytes();
    $badHeader[12] = chr(ord($badHeader[12]) ^ 0x5A);
    expect(fn () => FitDecoder::decode($badHeader))->toThrow(FitException::class, 'header');

    expect(FitDecoder::decode(fitdecRun(new FitBuilder(headerSize: 12))->bytes())->records())->toHaveCount(3);
});

it('refuses what is not a whole FIT file', function (string $bytes, string $reason) {
    expect(fn () => FitDecoder::decode($bytes, checkCrc: false))->toThrow(fn (FitException $e) => expect($e->reason)->toBe($reason));
})->with([
    'too short' => ['.FIT', 'invalid'],
    'not FIT' => [str_replace('.FIT', '.TXT', fitdecRun(new FitBuilder)->bytes()), 'invalid'],
    'cut off' => [substr(fitdecRun(new FitBuilder)->bytes(), 0, -10), 'truncated'],
    'data before its definition' => [fitdecWrap("\x05\x01\x02"), 'invalid'],
    'a compressed timestamp first' => [fitdecWrap("\x40\x00\x00".pack('v', 20)."\x01\x03\x01\x02"."\x80\x50"), 'invalid'],
]);

it('names Garmin devices the way Strava does', function (?int $maker, ?int $product, ?string $name, ?string $expected) {
    expect(GarminProducts::displayName($maker, $product, $name))->toBe($expected);
})->with([
    'Forerunner 965' => [1, 4315, null, 'Garmin Forerunner 965'],
    'fenix 7' => [1, 3906, null, 'Garmin fēnix 7'],
    'Edge 1050' => [1, array_search('edge1050', GarminProducts::KEYS, true), null, 'Garmin Edge 1050'],
    'vivoactive 5' => [1, array_search('vivoactive5', GarminProducts::KEYS, true), null, 'Garmin vívoactive 5'],
    'an unknown number' => [1, 65000, null, 'Garmin'],
    'no product' => [1, null, null, 'Garmin'],
    'another maker' => [260, 1, 'Zwift Play', 'Zwift Play'],
    'nothing known' => [null, null, null, null],
]);

it('spells product keys out', function (string $key, string $name) {
    expect(GarminProducts::pretty($key))->toBe($name);
})->with([
    ['fr965', 'Forerunner 965'], ['fr265Large', 'Forerunner 265 Large'], ['fenix7ProSolar', 'fēnix 7 Pro Solar'],
    ['epixGen2Pro47', 'epix Gen 2 Pro 47'], ['venusq2music', 'Venu Sq 2 music'], ['instinct2x', 'Instinct 2x'],
    ['instinct3Solar45mm', 'Instinct 3 Solar 45mm'], ['tacxNeo2Smart', 'Tacx Neo 2 Smart'], ['hrmPro', 'HRM Pro'],
]);
