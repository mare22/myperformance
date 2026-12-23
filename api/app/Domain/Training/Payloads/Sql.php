<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Sports;

/**
 * The per-session figure rules of Analytics\Figures as SQL expressions,
 * so a sort, a range
 * filter and a filter extent read a figure exactly as the row prints it: a gym session's missing
 * distance and a treadmill's missing climb are absent (sorted last, outside every range, out of
 * every extent), never small.
 *
 * Expressions name the `activities` table and the metrics join `m` (SessionQuery joins it).
 * Sport names come from Analytics\Sports, never from a request, so they are inlined.
 */
final class Sql
{
    public const A = 'activities';

    /** True for a sport on foot (Sports::FOOT). */
    public static function foot(): string
    {
        return self::A.'.sport_type in ('.self::list(Sports::FOOT).')';
    }

    /** Metres of distance where there are any, else null. */
    public static function distance(): string
    {
        return 'nullif('.self::A.'.distance_m, 0)';
    }

    /** Figures::climbM in SQL: a climb above zero, or a measured flat on foot outdoors; else null. */
    public static function climb(): string
    {
        $a = self::A;
        $measured = '('.self::foot()." and coalesce({$a}.trainer, false) = false and coalesce({$a}.manual, false) = false"
            ." and {$a}.elev_high_m is not null and not ({$a}.elev_high_m = 0 and coalesce({$a}.elev_low_m, 0) = 0))";

        return "(case when {$a}.elevation_gain_m > 0 or {$measured} then {$a}.elevation_gain_m end)";
    }

    /** Figures::movingPace in SQL: moving seconds per km, on foot only. */
    public static function pace(): string
    {
        $a = self::A;

        return '(case when '.self::foot()." and {$a}.distance_m > 0 and {$a}.moving_time_s > 0"
            ." then {$a}.moving_time_s * 1000.0 / {$a}.distance_m end)";
    }

    /** The stored drift on foot, null elsewhere. */
    public static function decoupling(): string
    {
        return '(case when '.self::foot().' then m.decoupling_pct end)';
    }

    /** Strava's summary polyline is there exactly when the activity had a GPS track. */
    public static function hasGps(): string
    {
        $a = self::A;

        return "({$a}.summary_polyline is not null and {$a}.summary_polyline <> '')";
    }

    /** @param list<string> $names */
    public static function list(array $names): string
    {
        foreach ($names as $n) {
            if (! preg_match('/^[A-Za-z]+$/', $n)) {
                throw new \InvalidArgumentException("not a bare sport_type: {$n}");
            }
        }

        return implode(', ', array_map(static fn (string $n) => "'{$n}'", $names));
    }
}
