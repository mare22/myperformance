<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * What an activity row's stored figures mean:
 * Strava writes 0 for "measured nothing" on a treadmill, a
 * manual entry or a court, and those zeros must read as absent, not as flat.
 *
 * Rows are arrays with the activity's columns: sport_type, distance_m, moving_time_s,
 * total_elevation_gain_m, elevation_loss_m (the computed descent), elev_high_m, elev_low_m,
 * trainer, manual.
 */
final class Figures
{
    /**
     * The figures a session may not have by nature, in the order surfaces print them.
     */
    public const ALL = ['distance', 'pace', 'gap', 'elevation', 'decoupling', 'span'];

    /** Figures that are a pace or are computed from one: on foot only, whatever is stored. */
    public const PACE = ['pace', 'gap', 'decoupling'];

    /**
     * The columns each figure covers on a session row (activities + activity_metrics +
     * activity_tracks): the figure not applying blanks all of them. "gap" carries what is built
     * on GAP speed: NGP and the efficiency factor.
     */
    public const COLUMNS = [
        'distance' => ['distance_m'],
        'pace' => ['pace_s_per_km'],
        'gap' => ['gap_avg_speed_mps', 'gap_distance_m', 'gap_s_per_km', 'ngp_speed_mps', 'efficiency_factor'],
        'elevation' => ['total_elevation_gain_m', 'elevation_loss_m', 'vam_m_per_h'],
        'decoupling' => ['decoupling_pct'],
        'span' => ['span_m'],
    ];

    /** The column that says whether a row stored a nominated figure at all. */
    private const STORED = ['distance' => 'distance_m', 'elevation' => 'total_elevation_gain_m', 'span' => 'span_m'];

    /**
     * The figures this row does not have by nature.
     * "Does not apply" is an empty slot on every surface; a figure
     * that could exist and was not recorded is missing, a dash. Three rules:
     * - a pace figure (PACE) off foot, whatever is stored;
     * - a climb off foot with none measured (a pool, a court, a gym), where on foot the same gap
     *   is missing (a treadmill's incline is a climb nobody recorded);
     * - any figure of ALL on a gym sport (Sports::GYM) with nothing stored for it: a HIIT class
     *   that did store kilometres keeps them.
     *
     * @param  array<string, mixed>  $row  sport_type, distance_m, total_elevation_gain_m, span_m,
     *                                     trainer, manual, elev_high_m, elev_low_m
     * @return list<string>
     */
    public static function notApplicable(array $row): array
    {
        $sport = $row['sport_type'] ?? null;
        $foot = Sports::isFoot($sport);
        $gym = in_array($sport, Sports::GYM, true);
        $out = [];
        foreach (self::ALL as $figure) {
            if (in_array($figure, self::PACE, true) && ! $foot) {
                $out[] = $figure;
            } elseif ($figure === 'elevation' && ! $foot && self::climbM($row) === null) {
                $out[] = $figure;
            } elseif ($gym && ! Num::truthy($row[self::STORED[$figure] ?? ''] ?? null)) {
                $out[] = $figure;
            }
        }

        return $out;
    }

    /**
     * A session row as every API resource hands it out:
     * the one moving pace, the GAP pace, the climb a device measured
     * and the descent that goes with it, every column of a figure that does not apply set to
     * null, and `not_applicable` naming those figures, so an empty slot and a missing dash stay
     * two facts. A resource that draws a session goes through here and nowhere else.
     *
     * @param  array<string, mixed>  $row  the activity's columns joined with its metrics and track
     * @return array<string, mixed>
     */
    public static function shape(array $row): array
    {
        $notApplicable = self::notApplicable($row);
        $gap = $row['gap_avg_speed_mps'] ?? null;

        $row['pace_s_per_km'] = self::movingPace($row);
        $row['gap_s_per_km'] = $gap !== null && $gap > 0 ? 1000.0 / (float) $gap : null;
        if (array_key_exists('elevation_loss_m', $row)) {
            $row['elevation_loss_m'] = self::descentM($row); // read before the climb is replaced
        }
        $climb = self::climbM($row);
        $row['total_elevation_gain_m'] = $climb;
        if ($climb === null && array_key_exists('vam_m_per_h', $row)) {
            $row['vam_m_per_h'] = null;
        }
        foreach ($notApplicable as $figure) {
            foreach (self::COLUMNS[$figure] as $column) {
                if (array_key_exists($column, $row)) {
                    $row[$column] = null;
                }
            }
        }
        $row['not_applicable'] = $notApplicable;

        return $row;
    }

    /**
     * Metres of climb as a measurement, else null. Above zero is always a climb; a stored zero
     * is flat only on foot, outdoors, with an altitude to take it from.
     *
     * @param  array<string, mixed>  $row
     */
    public static function climbM(array $row): ?float
    {
        $gain = $row['total_elevation_gain_m'] ?? null;
        if ($gain === null) {
            return null;
        }
        if ($gain > 0) {
            return (float) $gain;
        }
        if (! Sports::isFoot($row['sport_type'] ?? null)) {
            return null;
        }
        if (Num::truthy($row['trainer'] ?? null) || Num::truthy($row['manual'] ?? null)) {
            return null;
        }
        $high = $row['elev_high_m'] ?? null;
        $low = $row['elev_low_m'] ?? null;
        if ($high === null || ($high == 0 && ! Num::truthy($low))) {
            return null;
        }

        return 0.0;
    }

    /**
     * Metres of descent as a measurement, else null: where the altitude gave no climb, what it
     * gives as descent is drift, not a hill.
     *
     * @param  array<string, mixed>  $row
     */
    public static function descentM(array $row): int|float|null
    {
        $loss = $row['elevation_loss_m'] ?? null;

        return $loss === null || self::climbM($row) === null ? null : $loss;
    }

    /**
     * Seconds per kilometre, moving time over distance, on foot only; null without distance.
     *
     * @param  array<string, mixed>  $row
     */
    public static function movingPace(array $row): ?float
    {
        if (! Sports::isFoot($row['sport_type'] ?? null)) {
            return null;
        }
        $distance = (float) ($row['distance_m'] ?? 0);
        $moving = (float) ($row['moving_time_s'] ?? 0);

        return $distance > 0 && $moving > 0 ? $moving / ($distance / 1000) : null;
    }
}
