<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Predict;
use App\Models\Activity;
use App\Models\Race;

/**
 * The Records screen: personal bests
 * per standard distance from Strava's best efforts - all time (top three) and over recent form -
 * with each distance's progression (the efforts that set a new best), critical speed, and the
 * races, upcoming with a prediction and past with the result.
 *
 * Best efforts exist only for activities whose detail was fetched, so every block built on them
 * carries `coverage` (Predict::coverage): a prediction from a partial history is never presented
 * as if it came from a complete one. A race whose format has no predictable finish (backyard) or
 * that has no distance keeps the prediction's shape, empty, with `not_predictable_reason`.
 */
final class RecordsPayload
{
    public const DEFAULT_FORM_DAYS = 180;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $unreadable = [];
        $formDays = self::DEFAULT_FORM_DAYS;
        $raw = $query['form_days'] ?? null;
        if ($raw !== null && $raw !== '') {
            if (is_scalar($raw) && preg_match('/^\d{1,4}$/', trim((string) $raw)) && (int) $raw >= 14 && (int) $raw <= 1095) {
                $formDays = (int) $raw;
            } else {
                $unreadable[] = 'form_days';
            }
        }
        $since = Dates::shift($ctx->today, -$formDays);

        $rows = self::effortRows();
        $coverage = self::coverage($ctx);
        $allTime = Predict::personalBests($rows, null, 3);
        $recent = Predict::personalBests($rows, $since, 1);
        $progression = self::progression($rows);

        $names = array_values(array_unique(array_merge(
            array_keys(Predict::EFFORT_DISTANCES),
            array_map(static fn ($r) => (string) $r['name'], $allTime),
        )));
        $counts = [];
        foreach ($rows as $r) {
            $counts[$r['name']] = ($counts[$r['name']] ?? 0) + 1;
        }
        $bests = [];
        foreach ($names as $name) {
            $top = array_values(array_filter($allTime, static fn ($r) => $r['name'] === $name));
            if ($top === [] && ! isset($counts[$name])) {
                continue;
            }
            $recentBest = array_values(array_filter($recent, static fn ($r) => $r['name'] === $name))[0] ?? null;
            $bests[] = [
                'name' => $name,
                'distance_m' => $top[0]['distance_m'] ?? (float) (Predict::EFFORT_DISTANCES[$name] ?? 0),
                'efforts' => $counts[$name] ?? 0,
                'best' => isset($top[0]) ? self::entry($top[0], 1) : null,
                'top' => array_map(static fn ($r, $i) => self::entry($r, $i + 1), $top, array_keys($top)),
                'recent_best' => $recentBest === null ? null : self::entry($recentBest, null),
                'progression' => $progression[$name] ?? [],
            ];
        }
        usort($bests, static fn ($a, $b) => $a['distance_m'] <=> $b['distance_m']);

        $profile = $ctx->profiles()->on($ctx->today);
        $races = Race::query()->orderBy('local_date')->get();
        $upcoming = [];
        $past = [];
        foreach ($races as $race) {
            $entry = self::race($ctx, $race);
            if ($entry['is_past']) {
                $entry['result'] = self::result($race);
                $past[] = $entry;
            } else {
                $entry['prediction'] = Predict::predict(
                    $rows, $ctx->today,
                    ($race->distance_m ?? 0) / 1000.0,
                    (float) ($race->elevation_gain_m ?? 0),
                    null, $profile, $coverage, $formDays,
                    ['id' => $race->id, 'format' => $race->format?->value, 'distance_km' => ($race->distance_m ?? 0) / 1000.0],
                );
                $upcoming[] = $entry;
            }
        }

        return [
            'today' => $ctx->today,
            'form_days' => $formDays,
            'form_since' => $since,
            'unreadable' => $unreadable,
            'coverage' => $coverage,
            'coverage_note' => $coverage['complete'] ? null
                : "{$coverage['pending']} of {$coverage['total_activities']} activities have no detail fetched yet, so their best efforts are missing: bests and predictions may be slower than the truth",
            'bests' => $bests,
            'critical_speed' => Predict::criticalSpeed($recent ?: Predict::personalBests($rows)),
            'critical_speed_basis' => $recent !== [] ? 'recent' : 'all_time',
            'races' => ['upcoming' => $upcoming, 'past' => array_reverse($past)],
            'model_caveat' => Predict::MODEL_CAVEAT,
        ];
    }

    /**
     * Every best effort of a live activity, joined with what Predict reads, in storage order.
     *
     * @return list<array<string, mixed>>
     */
    public static function effortRows(): array
    {
        $out = [];
        foreach (ActivityPayload::liveEfforts()
            ->orderBy('best_efforts.id')
            ->toBase()->get([
                'best_efforts.name', 'best_efforts.distance_m', 'best_efforts.elapsed_time_s', 'best_efforts.activity_id',
                'best_efforts.pr_rank', 'ea.local_date', 'ea.name as activity_name', 'ea.sport_type',
                'ea.elevation_gain_m as total_elevation_gain_m', 'ea.distance_m as activity_distance_m',
                'ea.avg_hr as average_heartrate', 'ea.max_hr as max_heartrate',
            ]) as $e) {
            $out[] = [
                'name' => (string) $e->name,
                'distance_m' => (float) $e->distance_m,
                'elapsed_time_s' => (int) $e->elapsed_time_s,
                'activity_id' => (int) $e->activity_id,
                'pr_rank' => $e->pr_rank,
                'local_date' => substr((string) $e->local_date, 0, 10),
                'activity_name' => $e->activity_name,
                'sport_type' => $e->sport_type,
                'total_elevation_gain_m' => $e->total_elevation_gain_m,
                'activity_distance_m' => $e->activity_distance_m,
                'average_heartrate' => $e->average_heartrate,
                'max_heartrate' => $e->max_heartrate,
            ];
        }

        return array_values(array_filter($out, static fn ($r) => $r['distance_m'] > 0));
    }

    /** @return array<string, mixed> */
    public static function coverage(Context $ctx): array
    {
        $total = Activity::query()->count();
        $enriched = Activity::query()->whereNotNull('detail_synced_at')->count();
        $earliest = Activity::query()->whereNotNull('detail_synced_at')->min('local_date');

        return Predict::coverage($enriched, $total, $earliest === null ? null : substr((string) $earliest, 0, 10), $ctx->today);
    }

    /**
     * Per distance, the efforts that set a new best at their date, oldest first.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    public static function progression(array $rows): array
    {
        usort($rows, static fn ($a, $b) => [$a['local_date'], $a['elapsed_time_s']] <=> [$b['local_date'], $b['elapsed_time_s']]);
        $best = [];
        $out = [];
        foreach ($rows as $r) {
            $name = $r['name'];
            if (! isset($best[$name]) || $r['elapsed_time_s'] < $best[$name]) {
                $best[$name] = $r['elapsed_time_s'];
                $out[$name][] = [
                    'local_date' => $r['local_date'], 'elapsed_time_s' => $r['elapsed_time_s'],
                    'pace_s_per_km' => round($r['elapsed_time_s'] / ($r['distance_m'] / 1000), 1),
                    'activity_id' => $r['activity_id'],
                ];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private static function entry(array $r, ?int $rank): array
    {
        return [
            'rank' => $rank,
            'elapsed_time_s' => (int) $r['elapsed_time_s'],
            'distance_m' => (float) $r['distance_m'],
            'pace_s_per_km' => round((float) $r['pace_s_per_km'], 1),
            'activity_id' => (int) $r['activity_id'],
            'local_date' => $r['local_date'],
            'activity_name' => $r['activity_name'],
            'sport_type' => $r['sport_type'],
            'avg_hr' => $r['average_heartrate'],
            'max_hr' => $r['max_heartrate'],
        ];
    }

    /** @return array<string, mixed> */
    private static function race(Context $ctx, Race $race): array
    {
        $date = $race->local_date->format('Y-m-d');
        $days = Dates::diff($ctx->today, $date);
        $reason = Predict::notPredictableReason(['format' => $race->format?->value, 'distance_km' => ($race->distance_m ?? 0) / 1000.0]);

        return [
            'id' => $race->id,
            'slug' => $race->slug,
            'name' => $race->name,
            'local_date' => $date,
            'start_time' => $race->start_time === null ? null : substr((string) $race->start_time, 0, 5),
            'sport_type' => $race->sport_type,
            'format' => $race->format?->value,
            'distance_m' => $race->distance_m,
            'elevation_gain_m' => $race->elevation_gain_m,
            'lap_distance_m' => $race->lap_distance_m,
            'goal_laps' => $race->goal_laps,
            'goal_time_s' => $race->goal_time_s,
            'goal_note' => $race->goal_note,
            'priority' => $race->priority?->value,
            'status' => $race->status?->value,
            'days_until' => $days,
            'weeks_until' => round($days / 7, 1),
            'is_past' => $date < $ctx->today,
            'predictable' => $reason === null,
            'not_predictable_reason' => $reason,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function result(Race $race): ?array
    {
        if ($race->activity_id === null) {
            return null;
        }
        $row = SessionQuery::fetch(SessionQuery::base()->where('activities.id', $race->activity_id)
            ->select(SessionQuery::columns()))[0] ?? null;
        if ($row === null) {
            return null;
        }
        $session = SessionQuery::shape($row);

        return [
            'activity_id' => $session['id'],
            'local_date' => $session['local_date'],
            'name' => $session['name'],
            'distance_m' => $session['distance_m'],
            'elapsed_time_s' => $session['elapsed_time_s'],
            'moving_time_s' => $session['moving_time_s'],
            'elevation_gain_m' => $session['elevation_gain_m'],
            'goal_delta_s' => $race->goal_time_s !== null && $session['elapsed_time_s'] !== null
                ? $session['elapsed_time_s'] - $race->goal_time_s : null,
            'goal_delta_basis' => 'elapsed time minus the goal time; negative is under the goal',
        ];
    }
}
