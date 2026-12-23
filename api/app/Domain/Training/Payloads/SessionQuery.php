<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Figures;
use App\Models\Activity;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Activity rows joined with their metrics (and, on request, their track and session RPE), read
 * through the Activity model: the user scope and the soft-delete scope always apply. Joined
 * children are matched on (activity_id, user_id), the same pair their foreign keys enforce.
 *
 * rows() returns plain arrays in the column names Analytics\Figures reads; shape() turns one into
 * the session row every training payload hands out: one pace, the
 * measured climb and descent, every figure that does not apply blanked and named in
 * `not_applicable`, and `derived` saying whether the computed figures exist yet.
 */
final class SessionQuery
{
    /** The columns every session row carries (the activity's, renamed where Figures expects it). */
    private const ACTIVITY_COLUMNS = [
        'id', 'name', 'local_date', 'start_local', 'sport_type', 'workout_type',
        'distance_m', 'moving_time_s', 'elapsed_time_s',
        'elev_high_m', 'elev_low_m', 'avg_speed_mps', 'avg_hr', 'max_hr', 'has_heartrate',
        'commute', 'trainer', 'manual', 'calories', 'perceived_exertion',
        'detail_synced_at', 'streams_synced_at', 'derived_at',
    ];

    private const METRIC_COLUMNS = [
        'elevation_loss_m', 'gap_avg_speed_mps', 'gap_distance_m', 'ngp_speed_mps', 'decoupling_pct',
        'efficiency_factor', 'load', 'load_source', 'intensity_factor', 'vam_m_per_h', 'moving_sample_s',
    ];

    /**
     * Live activities of the signed-in user with the metrics join `m` (and `t`, `r` on request).
     *
     * @return Builder<Activity>
     */
    public static function base(bool $track = false, bool $rpe = false): Builder
    {
        $a = Sql::A;
        $query = Activity::query()->leftJoin('activity_metrics as m', function (JoinClause $j) use ($a): void {
            $j->on('m.activity_id', '=', "{$a}.id")->on('m.user_id', '=', "{$a}.user_id");
        });
        if ($track) {
            $query->leftJoin('activity_tracks as t', function (JoinClause $j) use ($a): void {
                $j->on('t.activity_id', '=', "{$a}.id")->on('t.user_id', '=', "{$a}.user_id");
            });
        }
        if ($rpe) {
            $query->leftJoin('session_rpes as r', function (JoinClause $j) use ($a): void {
                $j->on('r.activity_id', '=', "{$a}.id")->on('r.user_id', '=', "{$a}.user_id");
            });
        }

        return $query;
    }

    /**
     * The select list for session rows.
     *
     * @return list<Expression|string>
     */
    public static function columns(bool $track = false, bool $shapes = false, bool $rpe = false): array
    {
        $a = Sql::A;
        $cols = array_map(static fn (string $c) => "{$a}.{$c}", self::ACTIVITY_COLUMNS);
        $cols[] = "{$a}.elevation_gain_m as total_elevation_gain_m";
        $cols[] = DB::raw(Sql::hasGps().' as has_gps');
        $cols[] = 'm.id as metric_id';
        foreach (self::METRIC_COLUMNS as $c) {
            $cols[] = "m.{$c}";
        }
        if ($track) {
            $cols[] = 't.id as track_id';
            $cols[] = 't.span_m';
            $cols[] = DB::raw('(t.shape is not null) as has_shape');
            if ($shapes) {
                foreach (['shape', 'shape_breaks', 'shape_aspect', 'shape_points'] as $c) {
                    $cols[] = "t.{$c}";
                }
            }
        }
        if ($rpe) {
            $cols[] = 'r.rpe as session_rpe';
        }

        return $cols;
    }

    /**
     * Session rows for a filter, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(Filters $filters, bool $rpe = false): array
    {
        $query = $filters->apply(self::base(rpe: $rpe));

        return self::fetch($query->select(self::columns(rpe: $rpe))
            ->orderBy(Sql::A.'.local_date')->orderBy(Sql::A.'.start_utc')->orderBy(Sql::A.'.id'));
    }

    /**
     * @param  Builder<Activity>  $query
     * @return list<array<string, mixed>>
     */
    public static function fetch(Builder $query): array
    {
        $out = [];
        foreach ($query->toBase()->get() as $row) {
            $out[] = self::normalize((array) $row);
        }

        return $out;
    }

    /**
     * Database values into PHP ones: dates as 'Y-m-d', the wall clock as ISO, json decoded.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function normalize(array $row): array
    {
        if (isset($row['local_date'])) {
            $row['local_date'] = substr((string) $row['local_date'], 0, 10);
        }
        if (isset($row['start_local'])) {
            $row['start_local'] = str_replace(' ', 'T', substr((string) $row['start_local'], 0, 19));
        }
        foreach (['shape', 'shape_breaks'] as $json) {
            if (isset($row[$json]) && is_string($row[$json])) {
                $row[$json] = json_decode($row[$json], true);
            }
        }

        return $row;
    }

    /**
     * One session row as every training payload hands it out.
     *
     * @param  array<string, mixed>  $row  from rows()/fetch()
     * @return array<string, mixed>
     */
    public static function shape(array $row, bool $withShape = false): array
    {
        $s = Figures::shape($row + ['span_m' => null, 'vam_m_per_h' => null, 'elevation_loss_m' => null]);
        $rpe = $row['session_rpe'] ?? null;
        $strava = $row['perceived_exertion'] ?? null;

        $out = [
            'id' => (int) $s['id'],
            'name' => $s['name'],
            'local_date' => $s['local_date'],
            'start_local' => $s['start_local'] ?? null,
            'sport_type' => $s['sport_type'],
            'workout_type' => $s['workout_type'],
            'distance_m' => $s['distance_m'],
            'moving_time_s' => $s['moving_time_s'],
            'elapsed_time_s' => $s['elapsed_time_s'],
            'elevation_gain_m' => $s['total_elevation_gain_m'],
            'elevation_loss_m' => $s['elevation_loss_m'],
            'pace_s_per_km' => $s['pace_s_per_km'],
            'gap_s_per_km' => $s['gap_s_per_km'],
            'avg_hr' => $s['avg_hr'],
            'max_hr' => $s['max_hr'],
            'load' => $s['load'],
            'load_source' => $s['load_source'] ?? null,
            'intensity_factor' => $s['intensity_factor'],
            'decoupling_pct' => $s['decoupling_pct'],
            'efficiency_factor' => $s['efficiency_factor'],
            'vam_m_per_h' => $s['vam_m_per_h'],
            'calories' => $s['calories'],
            'commute' => $s['commute'],
            'trainer' => $s['trainer'],
            'manual' => $s['manual'],
            'has_gps' => (bool) $s['has_gps'],
            'rpe' => $rpe !== null
                ? ['value' => (int) $rpe, 'source' => 'session']
                : ($strava !== null ? ['value' => (float) $strava, 'source' => 'device'] : null),
            'not_applicable' => $s['not_applicable'],
            'derived' => self::derived($row),
        ];
        if (array_key_exists('track_id', $row)) {
            $out['span_m'] = $s['span_m'];
            $out['has_shape'] = (bool) ($row['has_shape'] ?? false);
            if ($withShape) {
                $out['shape'] = $row['shape'] ?? null;
                $out['shape_breaks'] = $row['shape_breaks'] ?? null;
                $out['shape_aspect'] = $row['shape_aspect'] ?? null;
            }
        }

        return $out;
    }

    /**
     * Whether the computed figures exist yet: `metrics` false means the derive has not seen this
     * activity (its load, GAP and drift are unknown, not absent); `pending` means the activity
     * changed after the last derive (or was never derived) and the next one will recompute it.
     *
     * @param  array<string, mixed>  $row
     * @return array{metrics: bool, pending: bool}
     */
    public static function derived(array $row): array
    {
        return [
            'metrics' => ($row['metric_id'] ?? null) !== null,
            'pending' => ($row['derived_at'] ?? null) === null,
        ];
    }
}
