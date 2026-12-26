<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Sports;
use App\Models\ActivityZoneTime;
use Illuminate\Database\Query\JoinClause;

/**
 * Statistics -> Zones: time in each zone
 * over a window, in total and per week or month, under the full filter contract (default runs).
 *
 * A bucket is one of three facts, kept apart:
 *   zones          at least one session has zone time; every zone carries a real number, 0 included
 *   no_sessions    nothing matched the filter: no training is no time in any zone (a real 0)
 *   no_zone_data   sessions, none with a stream this model can read: every zone null, a gap
 * `coverage` counts and names the sessions without zone time (no stream, or a stream with no
 * signal for this model), and sessions the model cannot apply to (a gym session has no pace) are
 * left out of every count rather than counted as missing.
 *
 * Zones are versioned: `bounds` is the set in force at the window's end, and `sets_in_window`
 * lists every set that judged part of it (time is always counted under the set valid on each
 * session's own date).
 */
final class ZonesPayload
{
    public const DEFAULT_RANGE = '12w';

    public const AUTO_MONTH_AFTER_DAYS = 92;

    public const MISSING_LISTED = 40;

    public const MODELS = ['hr', 'gap', 'pace'];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $filters = Filters::read($query, $ctx, defaultSport: 'runs', defaultRange: self::DEFAULT_RANGE)->clampToData($ctx);
        $unreadable = [];
        $model = is_string($query['model'] ?? null) ? strtolower(trim($query['model'])) : 'hr';
        if (! in_array($model, self::MODELS, true)) {
            $unreadable[] = 'model';
            $model = 'hr';
        }
        $asked = is_string($query['bucket'] ?? null) ? strtolower(trim($query['bucket'])) : 'auto';
        if (! in_array($asked, ['auto', 'day', 'week', 'month'], true)) {
            $unreadable[] = 'bucket';
            $asked = 'auto';
        }
        if ($asked === 'auto') {
            $bucket = $filters->days() > self::AUTO_MONTH_AFTER_DAYS ? 'month' : 'week';
            $chosen = 'auto';
        } else {
            $bucket = $asked;
            $chosen = 'asked';
        }
        $filters->unreadable = array_merge($filters->unreadable, $unreadable);
        $sets = ZoneSets::load();
        $bounds = $sets->on($model, $filters->end);

        // sessions in the window
        $sessions = SessionQuery::fetch($filters->apply(SessionQuery::base())
            ->select(SessionQuery::columns())
            ->orderByDesc('activities.local_date')->orderByDesc('activities.id'));

        // zone seconds per session for this model, through the scoped zone-time model
        $zoneRows = ActivityZoneTime::query()->join('activities', function (JoinClause $j): void {
            $j->on('activities.id', '=', 'activity_zone_times.activity_id')
                ->on('activities.user_id', '=', 'activity_zone_times.user_id');
        })->where('activity_zone_times.model', $model)
            ->whereIn('activity_zone_times.activity_id', array_map(static fn ($r) => (int) $r['id'], $sessions) ?: [0])
            ->toBase()->get(['activity_zone_times.activity_id', 'activity_zone_times.zone_index', 'activity_zone_times.zone_name',
                'activity_zone_times.seconds', 'activities.local_date']);
        $hasZones = [];
        foreach ($zoneRows as $z) {
            $hasZones[(int) $z->activity_id] = true;
        }

        $keyOf = static fn (string $day) => match ($bucket) {
            'day' => $day,
            'week' => $ctx->weekStartOf($day),
            'month' => Dates::monthKey($day),
        };

        $names = [];
        foreach ($bounds['zones'] as $z) {
            $names[$z['zone_index']] = $z['name'];
        }
        $sums = [];
        $totals = [];
        $activitiesIn = [];
        foreach ($zoneRows as $z) {
            $day = substr((string) $z->local_date, 0, 10);
            $i = (int) $z->zone_index;
            $names[$i] ??= (string) $z->zone_name;
            $sums[$keyOf($day)][$i] = ($sums[$keyOf($day)][$i] ?? 0.0) + (float) $z->seconds;
            $totals[$i] = ($totals[$i] ?? 0.0) + (float) $z->seconds;
            if ((float) $z->seconds > 0) {
                $activitiesIn[$i][(int) $z->activity_id] = true;
            }
        }
        ksort($names);
        $zones = [];
        foreach ($names as $i => $name) {
            $zones[] = ['zone_index' => $i, 'zone_name' => $name];
        }

        $counts = [];
        $missing = [];
        $notApplicable = 0;
        foreach ($sessions as $r) {
            if (! self::applies($model, $r)) {
                $notApplicable++;

                continue;
            }
            $k = $keyOf($r['local_date']);
            $counts[$k] ??= [0, 0];
            $counts[$k][0]++;
            if (isset($hasZones[(int) $r['id']])) {
                $counts[$k][1]++;
            } else {
                $missing[] = ['id' => (int) $r['id'], 'local_date' => $r['local_date'], 'name' => $r['name'],
                    'sport_type' => $r['sport_type'],
                    'reason' => ($r['moving_sample_s'] ?? null) !== null ? 'no_signal'
                        : (($r['metric_id'] ?? null) === null ? 'not_derived' : 'no_stream')];
            }
        }

        $grand = array_sum($totals);
        $totalsOut = [];
        foreach ($zones as $z) {
            $s = $totals[$z['zone_index']] ?? 0.0;
            $totalsOut[] = $z + [
                'seconds' => round($s, 1),
                'share_pct' => $grand > 0 ? round($s / $grand * 100, 1) : null,
                'activities' => count($activitiesIn[$z['zone_index']] ?? []),
            ];
        }

        $buckets = [];
        $scaleMax = null;
        foreach (Volume::spans($filters->start, $filters->end, $bucket, $ctx->weekStart) as [$key, $lo, $hi]) {
            [$n, $with] = $counts[$key] ?? [0, 0];
            if ($with > 0) {
                $state = 'zones';
                $values = array_map(static fn ($z) => round($sums[$key][$z['zone_index']] ?? 0.0, 1), $zones);
            } elseif ($n > 0) {
                $state = 'no_zone_data';
                $values = array_fill(0, count($zones), null);
            } else {
                $state = 'no_sessions';
                $values = array_fill(0, count($zones), 0.0);
            }
            $known = array_values(array_filter($values, static fn ($v) => $v !== null));
            if ($known !== []) {
                $scaleMax = max($scaleMax ?? 0.0, ...$known);
            }
            $partial = $lo <= $ctx->today && $ctx->today <= $hi ? 'running'
                : ($lo < $filters->start || $hi > $filters->end ? 'clipped' : null);
            $buckets[] = [
                'bucket' => $key,
                'start' => max($lo, $filters->start),
                'end' => min($hi, $filters->end),
                'partial' => $partial !== null,
                'partial_reason' => $partial,
                'state' => $state,
                'sessions' => $n,
                'with_zones' => $with,
                'total_s' => $known === [] ? null : round(array_sum($known), 1),
                'zones' => array_map(static fn ($z, $v) => ['zone_index' => $z['zone_index'], 'seconds' => $v], $zones, $values),
            ];
        }

        $applicable = array_sum(array_map(static fn ($c) => $c[0], $counts));
        $filtersBlock = $filters->block($ctx);

        return [
            'model' => $model,
            'available_models' => self::availableModels(),
            'model_basis' => $sets->basis($model, $filters->end),
            'filters' => $filtersBlock,
            'bounds' => $bounds['zones'],
            'bounds_valid_from' => $bounds['valid_from'],
            'sets_in_window' => $sets->setsIn($model, $filters->start, $filters->end),
            'totals' => $totalsOut,
            'total_s' => round($grand, 1),
            'totals_unavailable' => $grand > 0 ? null : self::unavailable($filtersBlock, $model, $bounds['zones'], $applicable),
            'by_bucket' => [
                'bucketing' => $bucket,
                'chosen' => $chosen,
                'auto_rule' => 'month when the window is longer than '.self::AUTO_MONTH_AFTER_DAYS.' days, otherwise week',
                'zones' => $zones,
                'buckets' => $buckets,
                'scale_max_s' => $scaleMax,
            ],
            'coverage' => [
                'sessions' => $applicable,
                'with_zones' => $applicable - count($missing),
                'without_zones' => count($missing),
                'not_applicable' => $notApplicable,
                'missing' => array_slice($missing, 0, self::MISSING_LISTED),
                'missing_more' => max(0, count($missing) - self::MISSING_LISTED),
            ],
            'freshness' => Freshness::build($ctx),
        ];
    }

    /** Whether a model can have zone time for this session at all (the derive's rule). */
    public static function applies(string $model, array $row): bool
    {
        if ($model === 'hr') {
            return true;
        }

        return Sports::isRun($row['sport_type'] ?? null) && (float) ($row['distance_m'] ?? 0) >= 500;
    }

    /** @return list<string> the models that hold any zone time */
    public static function availableModels(): array
    {
        return ActivityZoneTime::query()->where('seconds', '>', 0)->distinct()->orderBy('model')
            ->pluck('model')->map(fn ($m) => $m instanceof \BackedEnum ? (string) $m->value : (string) $m)->values()->all();
    }

    /**
     * Why there is no time in zone, as a code and a sentence.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<array<string, mixed>>  $bounds
     * @return array{code: string, text: string}
     */
    private static function unavailable(array $filters, string $model, array $bounds, int $applicable): array
    {
        $unknown = $filters['unknown_sports'];
        if ($unknown !== [] && count($unknown) === count($filters['sports'])) {
            return ['code' => 'unknown_sport', 'text' => 'no activity on file has this sport_type: the empty table is the filter, not a window without training'];
        }
        if ($bounds === []) {
            return ['code' => 'no_zones_configured', 'text' => "no {$model} zones are set up"];
        }
        if (! in_array($model, self::availableModels(), true)) {
            return ['code' => 'model_has_no_data', 'text' => "{$model} zones are set up but no activity has {$model} zone time yet"];
        }
        if ($applicable === 0) {
            return ['code' => 'no_sessions', 'text' => 'no session in this window matches the filter'];
        }

        return ['code' => 'no_zone_time', 'text' => "no session in this window has {$model} zone time"];
    }
}
