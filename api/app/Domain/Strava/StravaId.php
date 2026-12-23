<?php

namespace App\Domain\Strava;

/**
 * Strava's activity and athlete ids, read exactly.
 *
 * From 1 June 2027 Strava may hand out ids that need all 64 bits, and ships the same value as
 * `id_str` beside `id`. PHP ints and Postgres bigint hold a signed 64-bit id exactly; what does not
 * is a float (json_decode's answer for a number past PHP_INT_MAX) or JavaScript, which rounds
 * integers above 2^53. So the API reads `id_str` first, refuses anything that has already been
 * through a float, and sends an id to the browser only as a string ({@see self::wire()}).
 */
final class StravaId
{
    /** The id of a Strava object (an activity summary or detail, an athlete), or null. */
    public static function of(mixed $object): ?int
    {
        if (! is_array($object)) {
            return null;
        }

        return self::parse($object['id_str'] ?? null) ?? self::parse($object['id'] ?? null);
    }

    /** One value: an int, or a string of digits that fits a signed 64-bit integer. */
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (! is_string($value) || $value === '' || ! ctype_digit($value) || strlen($value) > 19) {
            return null;
        }
        $int = (int) $value;

        // (int) saturates at PHP_INT_MAX instead of failing: a round trip catches it.
        return $int > 0 && (string) $int === ltrim($value, '0') ? $int : null;
    }

    /** How an id leaves the API: a string, because the browser cannot hold it as a number. */
    public static function wire(?int $id): ?string
    {
        return $id === null ? null : (string) $id;
    }
}
