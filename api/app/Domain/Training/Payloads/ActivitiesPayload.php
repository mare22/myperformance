<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Models\ActivityZoneTime;
use App\Models\BestEffort;

/**
 * The activity feed: one page of
 * session rows under the full filter contract, sorted and paged on the server.
 *
 * - Sorting: SORTS is the only list of keys; a figure that is missing or does not apply sorts
 *   last in both directions (absent is not small), then newest first.
 * - Paging: offset/limit with `total` and `has_more` from the server.
 * - The card's route picture (`shape`, normalised 0..1000, never coordinates) rides along for a
 *   page of at most MAX_SHAPE_PAGE rows; a bigger page says how many were left out and why.
 * - `filters.extents`: how far each range dimension reaches in this user's data over the window
 *   and sport (with the min/max narrowings cleared, so a hint never collapses to what was typed).
 * - The card's extras, for the page's rows only (two queries, never per row): `hr_zones` (each
 *   heart-rate zone's share of the zone time, null without any) and `medals` (the best efforts
 *   Strava ranked 1-3 at the time, null without any).
 */
final class ActivitiesPayload
{
    public const DEFAULT_LIMIT = 30;

    public const MAX_LIMIT = 200;

    public const MAX_SHAPE_PAGE = 60;

    /** Sort key => SQL. */
    public const SORTS = [
        'date' => 'activities.start_utc',
        'distance' => 'distance',
        'time' => 'activities.moving_time_s',
        'pace' => 'pace',
        'climb' => 'climb',
        'hr' => 'activities.avg_hr',
        'load' => 'm.load',
        'if' => 'm.intensity_factor',
        'decoupling' => 'decoupling',
        'span' => 't.span_m',
    ];

    /** Range dimension => the expression its extent reads (the same the filter reads). */
    public const EXTENTS = ['km', 'up', 'min', 'hr', 'load', 'if', 'dcpl'];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $filters = Filters::read($query, $ctx, defaultSport: 'all', defaultRange: 'all')->clampToData($ctx);

        $unreadable = [];
        $sort = is_string($query['sort'] ?? null) ? strtolower(trim($query['sort'])) : 'date';
        if (! array_key_exists($sort, self::SORTS)) {
            $unreadable[] = 'sort';
            $sort = 'date';
        }
        $dirRaw = is_string($query['dir'] ?? null) ? strtolower(trim($query['dir'])) : 'desc';
        if (! in_array($dirRaw, ['asc', 'desc'], true)) {
            $unreadable[] = 'dir';
            $dirRaw = 'desc';
        }
        $limit = self::int($query['limit'] ?? null, self::DEFAULT_LIMIT, 1, self::MAX_LIMIT, 'limit', $unreadable);
        $offset = self::int($query['offset'] ?? null, 0, 0, PHP_INT_MAX, 'offset', $unreadable);
        $shapesAsked = self::flag($query['shapes'] ?? null, true, 'shapes', $unreadable);
        $shapes = $shapesAsked && $limit <= self::MAX_SHAPE_PAGE;

        $base = $filters->apply(SessionQuery::base(track: true, rpe: true));
        $total = (clone $base)->count();

        $expr = self::sortExpression($sort);
        $rows = SessionQuery::fetch($base
            ->select(SessionQuery::columns(track: true, shapes: $shapes, rpe: true))
            ->orderByRaw("{$expr} {$dirRaw} nulls last")
            ->orderBy('activities.start_utc', 'desc')->orderBy('activities.id', 'desc')
            ->offset($offset)->limit($limit));

        $out = self::withCardExtras(array_map(static fn (array $r) => SessionQuery::shape($r, $shapes), $rows));
        $withShape = count(array_filter($out, static fn ($r) => $r['has_shape'] ?? false));

        $filters->unreadable = array_merge($filters->unreadable, $unreadable);

        return [
            'filters' => $filters->block($ctx, ['extents' => self::extents($filters)]),
            'count' => count($out),
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $offset + count($out) < $total,
            'sort' => $sort,
            'dir' => $dirRaw,
            'sorts' => array_keys(self::SORTS),
            'shapes_omitted' => $shapes || $withShape === 0 ? null : [
                'count' => $withShape,
                'reason' => $shapesAsked ? 'page_too_large' : 'not_requested',
                'max_page' => self::MAX_SHAPE_PAGE,
                'text' => $shapesAsked
                    ? "{$withShape} route shapes left out: a page of {$limit} is larger than ".self::MAX_SHAPE_PAGE.' rows'
                    : "{$withShape} route shapes left out: shapes were not requested",
            ],
            'activities' => $out,
        ];
    }

    /**
     * Each row's heart-rate zone shares and best-effort medals (the feed card's zone bar and medal
     * disc). Both read through the user scope, for the ids on this page only.
     *
     * - `hr_zones`: `[{zone_index, seconds, share_pct}]` slowest zone first, over the zone time the
     *   derive wrote (`0` = time on file, none in that zone); null when the activity has no heart-rate
     *   zone time (no HR, no stream, not derived): missing, never a bar of zeros.
     * - `medals`: how many best efforts Strava ranked 1 (gold), 2 (silver), 3 (bronze) when they were
     *   run, and the `top` one (best rank, then the longest distance); null when none was ranked.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function withCardExtras(array $rows): array
    {
        $ids = array_map(static fn (array $r) => (int) $r['id'], $rows);
        if ($ids === []) {
            return $rows;
        }
        $zones = [];
        foreach (ActivityZoneTime::query()->whereIn('activity_id', $ids)->where('model', 'hr')
            ->orderBy('activity_id')->orderBy('zone_index')
            ->toBase()->get(['activity_id', 'zone_index', 'seconds']) as $z) {
            $zones[(int) $z->activity_id][] = ['zone_index' => (int) $z->zone_index, 'seconds' => (float) $z->seconds];
        }
        $medals = [];
        foreach (BestEffort::query()->whereIn('activity_id', $ids)->whereIn('pr_rank', [1, 2, 3])
            ->orderBy('activity_id')->orderBy('pr_rank')->orderByDesc('distance_m')
            ->toBase()->get(['activity_id', 'name', 'distance_m', 'elapsed_time_s', 'pr_rank']) as $e) {
            $id = (int) $e->activity_id;
            $medals[$id] ??= ['gold' => 0, 'silver' => 0, 'bronze' => 0, 'top' => [
                'name' => $e->name, 'distance_m' => $e->distance_m === null ? null : (float) $e->distance_m,
                'elapsed_time_s' => $e->elapsed_time_s === null ? null : (int) $e->elapsed_time_s, 'pr_rank' => (int) $e->pr_rank,
            ]];
            $medals[$id][[1 => 'gold', 2 => 'silver', 3 => 'bronze'][(int) $e->pr_rank]]++;
        }

        return array_map(static function (array $r) use ($zones, $medals): array {
            $have = $zones[$r['id']] ?? [];
            $total = array_sum(array_column($have, 'seconds'));
            $r['hr_zones'] = $have === [] || $total <= 0 ? null : array_map(static fn (array $z) => $z + [
                'share_pct' => round($z['seconds'] / $total * 100, 1),
            ], $have);
            $r['medals'] = $medals[$r['id']] ?? null;

            return $r;
        }, $rows);
    }

    public static function sortExpression(string $sort): string
    {
        return match (self::SORTS[$sort]) {
            'distance' => Sql::distance(),
            'pace' => Sql::pace(),
            'climb' => Sql::climb(),
            'decoupling' => Sql::decoupling(),
            default => self::SORTS[$sort],
        };
    }

    /**
     * How far each range dimension reaches over the window and sport, how many sessions have
     * none, and the counts beside the boolean filters.
     *
     * @return array<string, mixed>
     */
    public static function extents(Filters $filters): array
    {
        $wide = $filters->wide();
        $picks = [];
        foreach (self::EXTENTS as $key) {
            $expr = match ($key) {
                'km' => Sql::distance().' / 1000.0',
                'min' => 'activities.moving_time_s / 60.0',
                default => Filters::expression($key),
            };
            $picks[] = "min({$expr}) as lo_{$key}, max({$expr}) as hi_{$key}, "
                ."sum(case when {$expr} is null then 1 else 0 end) as none_{$key}";
        }
        $row = (array) $wide->apply(SessionQuery::base())
            ->selectRaw('count(*) as n, '.implode(', ', $picks)
                .', sum(case when '.Sql::hasGps().' then 1 else 0 end) as with_gps'
                .', sum(case when activities.workout_type in (1, 2, 3) then 1 else 0 end) as tagged')
            ->toBase()->first();
        $ratedFilter = clone $wide;
        $ratedFilter->hasRpe = true;
        $withRpe = $ratedFilter->apply(SessionQuery::base())->count();

        $ranges = [];
        foreach (self::EXTENTS as $key) {
            $ranges[$key] = [
                'min' => self::num($row["lo_{$key}"] ?? null),
                'max' => self::num($row["hi_{$key}"] ?? null),
                'missing' => (int) ($row["none_{$key}"] ?? 0),
            ];
        }

        return [
            'of' => (int) ($row['n'] ?? 0),
            'ranges' => $ranges,
            'with_gps' => (int) ($row['with_gps'] ?? 0),
            'with_rpe' => $withRpe,
            'tagged' => (int) ($row['tagged'] ?? 0),
            'units' => ['km' => 'km', 'up' => 'm', 'min' => 'min', 'hr' => 'bpm', 'load' => 'load', 'if' => 'ratio', 'dcpl' => '%'],
        ];
    }

    private static function num(mixed $v): ?float
    {
        return $v === null ? null : round((float) $v, 2);
    }

    /** @param list<string> $unreadable */
    private static function int(mixed $raw, int $default, int $min, int $max, string $key, array &$unreadable): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (! is_scalar($raw) || ! preg_match('/^\d{1,9}$/', trim((string) $raw))) {
            $unreadable[] = $key;

            return $default;
        }
        $v = (int) $raw;
        if ($v < $min || $v > $max) {
            $unreadable[] = $key;

            return max($min, min($max, $v));
        }

        return $v;
    }

    /** @param list<string> $unreadable */
    private static function flag(mixed $raw, bool $default, string $key, array &$unreadable): bool
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        $text = is_scalar($raw) ? strtolower(trim((string) $raw)) : '';
        if (in_array($text, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($text, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
        $unreadable[] = $key;

        return $default;
    }
}
