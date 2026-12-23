<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Calendar arithmetic on local dates ('Y-m-d' strings, the user's own calendar). Pure: no clock,
 * no time zone - "today" is handed in by the Context, already in the user's zone.
 */
final class Dates
{
    private const WEEKDAYS = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
        'friday' => 5, 'saturday' => 6, 'sunday' => 7];

    public static function valid(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }

    public static function shift(string $day, int $days): string
    {
        return self::date($day)->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /** Whole days from $from to $to ($to - $from). */
    public static function diff(string $from, string $to): int
    {
        return (int) self::date($from)->diff(self::date($to))->format('%r%a');
    }

    /** Inclusive day count, floored at zero (a window may end before it starts). */
    public static function span(string $start, string $end): int
    {
        return max(0, self::diff($start, $end) + 1);
    }

    /** The first day of the week containing $day, honouring the user's week start. */
    public static function weekStart(string $day, string $weekStart): string
    {
        $target = self::WEEKDAYS[strtolower($weekStart)] ?? 1;
        $weekday = (int) self::date($day)->format('N');
        $back = (($weekday - $target) % 7 + 7) % 7;

        return self::shift($day, -$back);
    }

    public static function monthKey(string $day): string
    {
        return substr($day, 0, 7);
    }

    public static function firstOfMonth(string $day): string
    {
        return substr($day, 0, 7).'-01';
    }

    public static function lastOfMonth(string $day): string
    {
        $y = (int) substr($day, 0, 4);
        $m = (int) substr($day, 5, 2);

        return sprintf('%04d-%02d-%02d', $y, $m, self::monthLength($y, $m));
    }

    public static function monthLength(int $year, int $month): int
    {
        return (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new DateTimeZone('UTC')))->format('t');
    }

    /**
     * The same day number $months later (negative: earlier), clipped to that month's length:
     * the 31st of March a month back is the 28th or 29th of February.
     */
    public static function shiftMonths(string $day, int $months): string
    {
        $y = (int) substr($day, 0, 4);
        $m = (int) substr($day, 5, 2);
        $d = (int) substr($day, 8, 2);
        $index = $y * 12 + ($m - 1) + $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;

        return sprintf('%04d-%02d-%02d', $year, $month, min($d, self::monthLength($year, $month)));
    }

    /** The same date a year (or $years) earlier; 29 February becomes the 28th. */
    public static function shiftYears(string $day, int $years): string
    {
        return self::shiftMonths($day, 12 * $years);
    }

    /**
     * Every day from $start to $end inclusive.
     *
     * @return list<string>
     */
    public static function range(string $start, string $end): array
    {
        $out = [];
        for ($day = $start; $day <= $end; $day = self::shift($day, 1)) {
            $out[] = $day;
        }

        return $out;
    }

    private static function date(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($day, 0, 10), new DateTimeZone('UTC'));
    }
}
