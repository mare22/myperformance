<?php

declare(strict_types=1);

namespace App\Domain\Garmin\Fit;

/**
 * Garmin's FIT binary format into a FitFile. Pure PHP, no
 * dependency; written from the FIT protocol (FIT SDK 21.223.0):
 *
 * - a 12- or 14-byte header (".FIT", the data size, an optional header CRC), the records, then a
 *   two-byte CRC over header and data; files may be chained one after another;
 * - definition messages (either byte order, developer fields counted and skipped) and data
 *   messages, with normal headers and compressed-timestamp headers (the time offset in the header
 *   added to the last full timestamp);
 * - every value of a base type's "invalid" pattern is null - FIT's way of saying "not measured",
 *   which the app never reads as zero; scale and offset from FitProfile; times to Unix seconds.
 *
 * Only the messages and fields in FitProfile are kept. Anything malformed throws FitException.
 */
final class FitDecoder
{
    /** The FIT SDK's CRC-16 table (crc-calculator.js), applied a nibble at a time. */
    private const CRC_TABLE = [
        0x0000, 0xCC01, 0xD801, 0x1400, 0xF001, 0x3C00, 0x2800, 0xE401,
        0xA001, 0x6C00, 0x7800, 0xB401, 0x5000, 0x9C01, 0x8801, 0x4400,
    ];

    public static function decode(string $bytes, bool $checkCrc = true): FitFile
    {
        $length = strlen($bytes);
        if ($length < 14) {
            throw FitException::invalid('too short to be a FIT file');
        }
        $messages = [];
        $files = 0;
        $protocol = null;
        $profile = null;
        $pos = 0;

        while ($pos < $length) {
            if ($files > 0 && trim(substr($bytes, $pos), "\0") === '') {
                break; // padding after the last file
            }
            if ($length - $pos < 12) {
                throw FitException::truncated();
            }
            $headerSize = ord($bytes[$pos]);
            if (($headerSize !== 12 && $headerSize !== 14) || substr($bytes, $pos + 8, 4) !== '.FIT') {
                throw FitException::invalid('not a FIT file header');
            }
            $protocol ??= ord($bytes[$pos + 1]);
            $profile ??= self::u16($bytes, $pos + 2, false);
            $dataSize = self::u32($bytes, $pos + 4, false);
            $start = $pos + $headerSize;
            $end = $start + $dataSize;
            if ($end + 2 > $length) {
                throw FitException::truncated();
            }
            if ($checkCrc) {
                if ($headerSize === 14) {
                    $headerCrc = self::u16($bytes, $pos + 12, false);
                    if ($headerCrc !== 0 && $headerCrc !== self::crc($bytes, $pos, 12)) {
                        throw FitException::crc('header');
                    }
                }
                if (self::u16($bytes, $end, false) !== self::crc($bytes, $pos, $end - $pos)) {
                    throw FitException::crc('file');
                }
            }
            self::readRecords($bytes, $start, $end, $messages);
            $files++;
            $pos = $end + 2;
        }

        return new FitFile($messages, $files, $protocol, $profile);
    }

    /** The FIT CRC-16 of $length bytes from $start (the FIT SDK's algorithm). */
    public static function crc(string $bytes, int $start = 0, ?int $length = null): int
    {
        $end = $length === null ? strlen($bytes) : $start + $length;
        $crc = 0;
        for ($i = $start; $i < $end; $i++) {
            $byte = ord($bytes[$i]);
            $tmp = self::CRC_TABLE[$crc & 0xF];
            $crc = ($crc >> 4) & 0x0FFF;
            $crc = $crc ^ $tmp ^ self::CRC_TABLE[$byte & 0xF];
            $tmp = self::CRC_TABLE[$crc & 0xF];
            $crc = ($crc >> 4) & 0x0FFF;
            $crc = $crc ^ $tmp ^ self::CRC_TABLE[($byte >> 4) & 0xF];
        }

        return $crc;
    }

    /** @param  array<string, list<array<string, mixed>>>  $messages */
    private static function readRecords(string $bytes, int $pos, int $end, array &$messages): void
    {
        /** @var array<int, array{be: bool, fields: list<array{0: int, 1: int, 2: int}>, size: int, message: ?array}> $definitions */
        $definitions = [];
        $lastTime = null; // the last full timestamp, in raw FIT seconds

        while ($pos < $end) {
            $header = ord($bytes[$pos++]);

            if (($header & 0x80) !== 0) {
                // compressed timestamp: local type in bits 5-6, a 5-bit time offset in bits 0-4
                $local = ($header >> 5) & 0x03;
                if ($lastTime === null) {
                    throw FitException::invalid('a compressed timestamp before any full timestamp');
                }
                $lastTime += (($header & 0x1F) - $lastTime) & 0x1F;
                $definition = $definitions[$local] ?? throw FitException::invalid("data for undefined local message {$local}");
                $pos = self::readData($bytes, $pos, $end, $definition, $messages, $lastTime, $lastTime);

                continue;
            }

            $local = $header & 0x0F;
            if (($header & 0x40) !== 0) {
                [$pos, $definitions[$local]] = self::readDefinition($bytes, $pos, $end, ($header & 0x20) !== 0);

                continue;
            }
            $definition = $definitions[$local] ?? throw FitException::invalid("data for undefined local message {$local}");
            $pos = self::readData($bytes, $pos, $end, $definition, $messages, null, $lastTime);
        }
    }

    /**
     * @return array{0: int, 1: array{be: bool, fields: list<array{0: int, 1: int, 2: int}>, size: int, message: ?array}}
     */
    private static function readDefinition(string $bytes, int $pos, int $end, bool $developer): array
    {
        if ($pos + 5 > $end) {
            throw FitException::truncated();
        }
        $bigEndian = ord($bytes[$pos + 1]) === 1;
        $global = self::u16($bytes, $pos + 2, $bigEndian);
        $count = ord($bytes[$pos + 4]);
        $pos += 5;
        if ($pos + 3 * $count > $end) {
            throw FitException::truncated();
        }
        $fields = [];
        $size = 0;
        for ($i = 0; $i < $count; $i++) {
            $fieldSize = ord($bytes[$pos + 1]);
            $fields[] = [ord($bytes[$pos]), $fieldSize, ord($bytes[$pos + 2]) & 0x1F];
            $size += $fieldSize;
            $pos += 3;
        }
        if ($developer) {
            if ($pos + 1 > $end) {
                throw FitException::truncated();
            }
            $devCount = ord($bytes[$pos++]);
            if ($pos + 3 * $devCount > $end) {
                throw FitException::truncated();
            }
            for ($i = 0; $i < $devCount; $i++) {
                $size += ord($bytes[$pos + 1]); // developer fields are skipped by their size
                $pos += 3;
            }
        }

        return [$pos, ['be' => $bigEndian, 'fields' => $fields, 'size' => $size, 'message' => FitProfile::MESSAGES[$global] ?? null]];
    }

    /**
     * One data message: its known fields decoded into $messages; returns the position after it.
     * `$headerTime` is a compressed header's timestamp; `$lastTime` follows every full timestamp.
     *
     * @param  array{be: bool, fields: list<array{0: int, 1: int, 2: int}>, size: int, message: ?array}  $definition
     * @param  array<string, list<array<string, mixed>>>  $messages
     */
    private static function readData(string $bytes, int $pos, int $end, array $definition, array &$messages, ?int $headerTime, ?int &$lastTime): int
    {
        if ($pos + $definition['size'] > $end) {
            throw FitException::truncated();
        }
        $message = $definition['message'];
        $known = $message[1] ?? [];
        $values = [];
        $offset = $pos;
        foreach ($definition['fields'] as [$num, $size, $base]) {
            if ($num === FitProfile::TIMESTAMP || isset($known[$num])) {
                $value = self::value(substr($bytes, $offset, $size), $base, $size, $definition['be']);
                if ($num === FitProfile::TIMESTAMP && is_int($value)) {
                    $lastTime = $value;
                }
                if (isset($known[$num])) {
                    $values[$num] = $value;
                }
            }
            $offset += $size;
        }
        if ($message === null) {
            return $pos + $definition['size'];
        }
        if ($headerTime !== null && ! array_key_exists(FitProfile::TIMESTAMP, $values) && isset($known[FitProfile::TIMESTAMP])) {
            $values[FitProfile::TIMESTAMP] = $headerTime;
        }

        $named = [];
        foreach ($values as $num => $value) {
            $spec = $known[$num];
            $named[$spec[0]] = self::real($value, $spec[2] ?? 1, $spec[3] ?? 0, $spec[4] ?? null);
        }
        $messages[$message[0]][] = $named;

        return $pos + $definition['size'];
    }

    /** A raw value with the profile's scale, offset and time base applied. */
    private static function real(mixed $value, int|float $scale, int|float $offset, ?string $kind): mixed
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            return array_map(fn ($v) => self::real($v, $scale, $offset, $kind), $value);
        }
        if ($kind === 'time' || $kind === 'local_time') {
            return (int) $value + FitProfile::EPOCH;
        }
        if ($scale == 1 && $offset == 0) {
            return $value;
        }

        return $value / $scale - $offset;
    }

    /** A field's bytes as a value, a list of values (an array field), a string, or null when invalid. */
    private static function value(string $raw, int $base, int $size, bool $bigEndian): int|float|string|array|null
    {
        $type = FitProfile::BASE[$base] ?? null;
        if ($type === null || strlen($raw) !== $size) {
            return null;
        }
        [$name, $unit] = $type;
        if ($name === 'string') {
            $text = strstr($raw, "\0", true);
            $text = trim($text === false ? $raw : $text);

            return $text === '' ? null : mb_scrub($text, 'UTF-8');
        }
        if ($name === 'byte') {
            return trim($raw, "\xFF") === '' ? null : $raw;
        }
        if ($size === $unit) {
            return self::scalar($raw, $name, $bigEndian);
        }
        if ($size % $unit !== 0) {
            return null;
        }
        $out = [];
        $any = false;
        for ($i = 0; $i < $size; $i += $unit) {
            $v = self::scalar(substr($raw, $i, $unit), $name, $bigEndian);
            $any = $any || $v !== null;
            $out[] = $v;
        }

        return $any ? $out : null;
    }

    private static function scalar(string $raw, string $type, bool $bigEndian): int|float|null
    {
        if ($raw === self::invalid($type, $bigEndian)) {
            return null;
        }

        return match ($type) {
            'enum', 'uint8', 'uint8z' => ord($raw),
            'sint8' => ($v = ord($raw)) >= 0x80 ? $v - 0x100 : $v,
            'uint16', 'uint16z' => self::u16($raw, 0, $bigEndian),
            'sint16' => ($v = self::u16($raw, 0, $bigEndian)) >= 0x8000 ? $v - 0x10000 : $v,
            'uint32', 'uint32z' => self::u32($raw, 0, $bigEndian),
            'sint32' => ($v = self::u32($raw, 0, $bigEndian)) >= 0x80000000 ? $v - 0x100000000 : $v,
            'float32' => is_finite($f = unpack($bigEndian ? 'G' : 'g', $raw)[1]) ? $f : null,
            'float64' => is_finite($f = unpack($bigEndian ? 'E' : 'e', $raw)[1]) ? $f : null,
            'sint64', 'uint64', 'uint64z' => unpack($bigEndian ? 'J' : 'P', $raw)[1],
            default => null,
        };
    }

    /** The bytes FIT uses for "no value" in a base type. */
    private static function invalid(string $type, bool $bigEndian): string
    {
        return match ($type) {
            'enum', 'uint8' => "\xFF",
            'sint8' => "\x7F",
            'uint8z' => "\x00",
            'uint16' => "\xFF\xFF",
            'sint16' => $bigEndian ? "\x7F\xFF" : "\xFF\x7F",
            'uint16z' => "\x00\x00",
            'uint32', 'float32' => "\xFF\xFF\xFF\xFF",
            'sint32' => $bigEndian ? "\x7F\xFF\xFF\xFF" : "\xFF\xFF\xFF\x7F",
            'uint32z' => "\x00\x00\x00\x00",
            'uint64', 'float64' => str_repeat("\xFF", 8),
            'sint64' => $bigEndian ? "\x7F".str_repeat("\xFF", 7) : str_repeat("\xFF", 7)."\x7F",
            'uint64z' => str_repeat("\x00", 8),
            default => '',
        };
    }

    private static function u16(string $bytes, int $offset, bool $bigEndian): int
    {
        return unpack($bigEndian ? 'n' : 'v', $bytes, $offset)[1];
    }

    private static function u32(string $bytes, int $offset, bool $bigEndian): int
    {
        return unpack($bigEndian ? 'N' : 'V', $bytes, $offset)[1];
    }
}
