<?php

declare(strict_types=1);

namespace App\Domain\Garmin\Fit;

/**
 * The part of Garmin's FIT profile the app reads: the base types and the messages and fields an
 * activity's samples need. Message and field numbers, base types, scales and offsets are the FIT
 * SDK profile's (21.223.0, github.com/garmin/fit-javascript-sdk src/profile.js); a field's real
 * value is raw / scale - offset. Every other message and field in a file is skipped.
 *
 * A field is [name, base type, scale, offset, kind]; kind `time` is a FIT timestamp (seconds since
 * 1989-12-31 UTC, turned into Unix seconds), `local_time` the same count on the local wall clock.
 */
final class FitProfile
{
    /** 1989-12-31T00:00:00Z, the FIT epoch, in Unix seconds. */
    public const EPOCH = 631065600;

    /** Base type number (the low five bits of the base type byte) => [name, size in bytes]. */
    public const BASE = [
        0 => ['enum', 1], 1 => ['sint8', 1], 2 => ['uint8', 1], 3 => ['sint16', 2], 4 => ['uint16', 2],
        5 => ['sint32', 4], 6 => ['uint32', 4], 7 => ['string', 1], 8 => ['float32', 4], 9 => ['float64', 8],
        10 => ['uint8z', 1], 11 => ['uint16z', 2], 12 => ['uint32z', 4], 13 => ['byte', 1], 14 => ['sint64', 8],
        15 => ['uint64', 8], 16 => ['uint64z', 8],
    ];

    /** The base type byte a writer puts in a definition (the endian bit set on multi-byte types). */
    public const BASE_BYTE = [
        'enum' => 0x00, 'sint8' => 0x01, 'uint8' => 0x02, 'sint16' => 0x83, 'uint16' => 0x84, 'sint32' => 0x85,
        'uint32' => 0x86, 'string' => 0x07, 'float32' => 0x88, 'float64' => 0x89, 'uint8z' => 0x0A, 'uint16z' => 0x8B,
        'uint32z' => 0x8C, 'byte' => 0x0D, 'sint64' => 0x8E, 'uint64' => 0x8F, 'uint64z' => 0x90,
    ];

    /** The timestamp every timed message carries (field 253). */
    public const TIMESTAMP = 253;

    private const TS = ['timestamp', 'uint32', 1, 0, 'time'];

    /** @var array<int, array{0: string, 1: array<int, array{0: string, 1: string, 2?: int|float, 3?: int|float, 4?: string}>}> */
    public const MESSAGES = [
        0 => ['file_id', [
            0 => ['type', 'enum'], 1 => ['manufacturer', 'uint16'], 2 => ['product', 'uint16'],
            3 => ['serial_number', 'uint32z'], 4 => ['time_created', 'uint32', 1, 0, 'time'], 8 => ['product_name', 'string'],
        ]],
        18 => ['session', [
            253 => self::TS, 2 => ['start_time', 'uint32', 1, 0, 'time'], 5 => ['sport', 'enum'], 6 => ['sub_sport', 'enum'],
            7 => ['total_elapsed_time', 'uint32', 1000, 0], 8 => ['total_timer_time', 'uint32', 1000, 0],
            9 => ['total_distance', 'uint32', 100, 0], 11 => ['total_calories', 'uint16'], 14 => ['avg_speed', 'uint16', 1000, 0],
            15 => ['max_speed', 'uint16', 1000, 0], 16 => ['avg_heart_rate', 'uint8'], 17 => ['max_heart_rate', 'uint8'],
            18 => ['avg_cadence', 'uint8'], 20 => ['avg_power', 'uint16'], 22 => ['total_ascent', 'uint16'],
            23 => ['total_descent', 'uint16'], 26 => ['num_laps', 'uint16'], 92 => ['avg_fractional_cadence', 'uint8', 128, 0],
            124 => ['enhanced_avg_speed', 'uint32', 1000, 0], 125 => ['enhanced_max_speed', 'uint32', 1000, 0],
        ]],
        19 => ['lap', [
            253 => self::TS, 254 => ['message_index', 'uint16'], 2 => ['start_time', 'uint32', 1, 0, 'time'],
            7 => ['total_elapsed_time', 'uint32', 1000, 0], 8 => ['total_timer_time', 'uint32', 1000, 0],
            9 => ['total_distance', 'uint32', 100, 0], 11 => ['total_calories', 'uint16'], 13 => ['avg_speed', 'uint16', 1000, 0],
            14 => ['max_speed', 'uint16', 1000, 0], 15 => ['avg_heart_rate', 'uint8'], 16 => ['max_heart_rate', 'uint8'],
            17 => ['avg_cadence', 'uint8'], 18 => ['max_cadence', 'uint8'], 19 => ['avg_power', 'uint16'],
            20 => ['max_power', 'uint16'], 21 => ['total_ascent', 'uint16'], 22 => ['total_descent', 'uint16'],
            24 => ['lap_trigger', 'enum'], 25 => ['sport', 'enum'], 80 => ['avg_fractional_cadence', 'uint8', 128, 0],
            110 => ['enhanced_avg_speed', 'uint32', 1000, 0], 111 => ['enhanced_max_speed', 'uint32', 1000, 0],
        ]],
        20 => ['record', [
            253 => self::TS, 0 => ['position_lat', 'sint32'], 1 => ['position_long', 'sint32'],
            2 => ['altitude', 'uint16', 5, 500], 3 => ['heart_rate', 'uint8'], 4 => ['cadence', 'uint8'],
            5 => ['distance', 'uint32', 100, 0], 6 => ['speed', 'uint16', 1000, 0], 7 => ['power', 'uint16'],
            13 => ['temperature', 'sint8'], 53 => ['fractional_cadence', 'uint8', 128, 0],
            73 => ['enhanced_speed', 'uint32', 1000, 0], 78 => ['enhanced_altitude', 'uint32', 5, 500],
        ]],
        21 => ['event', [
            253 => self::TS, 0 => ['event', 'enum'], 1 => ['event_type', 'enum'], 3 => ['data', 'uint32'], 4 => ['event_group', 'uint8'],
        ]],
        23 => ['device_info', [
            253 => self::TS, 0 => ['device_index', 'uint8'], 1 => ['device_type', 'uint8'], 2 => ['manufacturer', 'uint16'],
            3 => ['serial_number', 'uint32z'], 4 => ['product', 'uint16'], 5 => ['software_version', 'uint16', 100, 0],
            27 => ['product_name', 'string'],
        ]],
        34 => ['activity', [
            253 => self::TS, 0 => ['total_timer_time', 'uint32', 1000, 0], 1 => ['num_sessions', 'uint16'],
            2 => ['type', 'enum'], 3 => ['event', 'enum'], 4 => ['event_type', 'enum'],
            5 => ['local_timestamp', 'uint32', 1, 0, 'local_time'],
        ]],
    ];

    /** A device_info `device_index` of 0 is the device that made the file. */
    public const CREATOR = 0;

    /** The global number of a message by name, or null when the profile does not read it. */
    public static function messageNumber(string $name): ?int
    {
        foreach (self::MESSAGES as $num => [$messageName]) {
            if ($messageName === $name) {
                return $num;
            }
        }

        return null;
    }

    /**
     * A field of a message by name: [number, base type, scale, offset, kind].
     *
     * @return array{0: int, 1: string, 2: int|float, 3: int|float, 4: ?string}|null
     */
    public static function field(string $message, string $field): ?array
    {
        $num = self::messageNumber($message);
        if ($num === null) {
            return null;
        }
        foreach (self::MESSAGES[$num][1] as $fieldNum => $spec) {
            if ($spec[0] === $field) {
                return [$fieldNum, $spec[1], $spec[2] ?? 1, $spec[3] ?? 0, $spec[4] ?? null];
            }
        }

        return null;
    }
}
