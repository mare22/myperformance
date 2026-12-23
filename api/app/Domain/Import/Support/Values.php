<?php

declare(strict_types=1);

namespace App\Domain\Import\Support;

use App\Domain\Plans\PlanFile\PlanText;

/**
 * Reading one imported JSON value into one column: the type, the range the database allows, and
 * "missing is not zero" (a value that is absent or out of range is null, never 0). Shared by the
 * exercise catalogue and the training plan importer.
 */
final class Values
{
    /** A finite number inside [lo, hi], else null. Numeric strings count; bools do not. */
    public static function num(mixed $value, ?float $lo = null, ?float $hi = null): ?float
    {
        if (is_bool($value) || $value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $n = (float) $value;
        if (! is_finite($n) || ($lo !== null && $n < $lo) || ($hi !== null && $n > $hi)) {
            return null;
        }

        return $n;
    }

    public static function int(mixed $value, ?int $lo = null, ?int $hi = null): ?int
    {
        $n = self::num($value, $lo === null ? null : (float) $lo, $hi === null ? null : (float) $hi);

        return $n === null ? null : (int) round($n);
    }

    /** A non-blank string, trimmed and cut to $max characters. */
    public static function str(mixed $value, int $max = 255): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    /** A real calendar date YYYY-MM-DD (a longer ISO string is cut to its date). */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $d = substr(trim($value), 0, 10);

        return PlanText::isDate($d) ? $d : null;
    }

    /** "8:05" or "08:05:00" -> "08:05:00" (what Postgres gives back for a time column). */
    public static function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($value), $m)) {
            return null;
        }
        [$h, $i, $s] = [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)];
        if ($h > 23 || $i > 59 || $s > 59) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', $h, $i, $s);
    }

    /**
     * $value when it is one of $allowed, else $default.
     *
     * @param  list<string>  $allowed
     */
    public static function oneOf(mixed $value, array $allowed, ?string $default = null): ?string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * A list of non-blank strings (aliases, labels, context lines), verbatim.
     *
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($v) => is_string($v) ? $v : null, $value),
            fn (?string $v) => $v !== null && trim($v) !== '',
        ));
    }
}
