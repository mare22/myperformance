<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Num;

/**
 * Statistics -> Efficiency: month by
 * month over ordinary runs - Strava's default workout type (no race, long run or workout tag; null
 * included), 30 minutes or more, commutes out - the median efficiency factor with its quartiles,
 * the median decoupling, and the same runs held to a fixed heart-rate band: how fast (GAP pace)
 * and how efficiently the user ran at the same average heart rate.
 *
 * The band comes from the user's own zones (zone `band_zone`, default the second, 0-based 1, of
 * the set in force today) or from `band_lo`/`band_hi` in bpm; it is shipped with where it came
 * from. A month with fewer than MIN_RUNS runs is flagged `few`; a month before the first activity
 * is unavailable, never zero. Medians leave out runs without the figure and say how many.
 */
final class EfficiencyPayload
{
    public const DEFAULT_MONTHS = 12;

    public const MIN_RUNS = 4;

    public const FILTER = ['sport' => 'runs', 'workout_type' => '0', 'min_min' => '30'];

    public const DEFAULT_BAND_ZONE = 1;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $unreadable = [];
        $months = self::int($query['months'] ?? null, self::DEFAULT_MONTHS, 3, 60, 'months', $unreadable);
        $start = Dates::shiftMonths(Dates::firstOfMonth($ctx->today), -($months - 1));
        $filters = Filters::read(self::FILTER + ['start' => $start, 'end' => $ctx->today], $ctx);
        $band = self::band($ctx, $query, $unreadable);

        $byMonth = [];
        foreach (SessionQuery::rows($filters) as $r) {
            $byMonth[Dates::monthKey($r['local_date'])][] = $r;
        }
        $first = $ctx->firstActivityDate();

        $out = [];
        for ($i = 0, $day = $start; $i < $months; $i++, $day = Dates::shift(Dates::lastOfMonth($day), 1)) {
            $key = Dates::monthKey($day);
            $last = Dates::lastOfMonth($day);
            $rows = $byMonth[$key] ?? [];
            $before = $first === null || $last < $first;
            $efs = self::present($rows, 'efficiency_factor');
            $dcpl = self::present($rows, 'decoupling_pct');
            $inBand = $band === null ? [] : array_values(array_filter($rows, static fn ($r) => ($r['avg_hr'] ?? null) !== null
                && $r['avg_hr'] >= $band['lo'] && ($band['hi'] === null || $r['avg_hr'] < $band['hi'])));
            $gapPaces = [];
            foreach ($inBand as $r) {
                $g = (float) ($r['gap_avg_speed_mps'] ?? 0);
                if ($g > 0) {
                    $gapPaces[] = 1000 / $g;
                }
            }
            $out[] = [
                'month' => $key,
                'start' => $day,
                'end' => $last,
                'runs' => $before ? null : count($rows),
                'efficiency_factor' => [
                    'median' => self::median($efs, 4),
                    'p25' => count($efs) >= 2 ? round(self::quantile($efs, 0.25), 4) : null,
                    'p75' => count($efs) >= 2 ? round(self::quantile($efs, 0.75), 4) : null,
                    'n' => count($efs),
                    'without' => count($rows) - count($efs),
                ],
                'decoupling_pct' => ['median' => self::median($dcpl, 1), 'n' => count($dcpl), 'without' => count($rows) - count($dcpl)],
                'band' => $band === null ? null : [
                    'runs' => $before ? null : count($inBand),
                    'gap_s_per_km' => ['median' => self::median($gapPaces, 1), 'n' => count($gapPaces)],
                    'efficiency_factor' => ['median' => self::median(self::present($inBand, 'efficiency_factor'), 4),
                        'n' => count(self::present($inBand, 'efficiency_factor'))],
                    'avg_hr' => ['median' => self::median(self::present($inBand, 'avg_hr'), 1)],
                    'few' => count($inBand) > 0 && count($inBand) < self::MIN_RUNS,
                ],
                'few' => count($efs) > 0 && count($efs) < self::MIN_RUNS,
                'partial' => $last >= $ctx->today,
                'unavailable' => $before ? 'before_first_activity' : null,
            ];
        }

        return [
            'metric' => 'efficiency_factor',
            'unit' => 'm_per_min_per_beat',
            'aggregate' => 'median',
            'filter' => self::FILTER + ['label' => 'ordinary runs (default workout type), 30 min or more, commutes excluded'],
            'start' => $start,
            'end' => $ctx->today,
            'months_asked' => $months,
            'min_runs' => self::MIN_RUNS,
            'band' => $band,
            'band_options' => self::bandOptions($ctx),
            'unreadable' => $unreadable,
            'months' => $out,
            'basis' => 'efficiency factor = grade-adjusted speed (metres per minute) divided by average heart rate, per run, '
                .'from its stream; the monthly median over ordinary runs. Higher means faster for the same heart rate. '
                .'Decoupling: the second half against the first, GAP speed per heartbeat; lower is steadier. '
                .'The band rows hold average heart rate fixed, so their GAP pace is pace at the same effort.',
            'caveats' => [
                ['code' => 'heat', 'text' => 'heat lowers it: a hot month reads lower without any change in fitness'],
                ['code' => 'terrain', 'text' => 'grade adjustment corrects slope, not surface: technical trail, mud or snow read lower'],
                ['code' => 'sensor', 'text' => 'the heart-rate sensor moves it: a wrist reading and a chest strap differ'],
                ['code' => 'few', 'min_runs' => self::MIN_RUNS, 'text' => 'a month with fewer than '.self::MIN_RUNS.' runs is flagged few: its median is a handful of runs'],
            ],
        ];
    }

    /**
     * The fixed heart-rate band: from the query (band_lo, band_hi in bpm) or a zone of the set in
     * force today (band_zone, 0-based).
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $unreadable
     * @return array<string, mixed>|null
     */
    private static function band(Context $ctx, array $query, array &$unreadable): ?array
    {
        $lo = self::float($query['band_lo'] ?? null, 'band_lo', $unreadable);
        $hi = self::float($query['band_hi'] ?? null, 'band_hi', $unreadable);
        if ($lo !== null) {
            if ($hi !== null && $hi <= $lo) {
                $unreadable[] = 'band_hi';
                $hi = null;
            }

            return ['lo' => $lo, 'hi' => $hi, 'source' => 'query', 'zone_index' => null, 'zone_name' => null, 'valid_from' => null];
        }
        $zoneIndex = self::int($query['band_zone'] ?? null, self::DEFAULT_BAND_ZONE, 0, 20, 'band_zone', $unreadable);
        $set = ZoneSets::load()->on('hr', $ctx->today);
        foreach ($set['zones'] as $z) {
            if ($z['zone_index'] === $zoneIndex) {
                return ['lo' => (float) $z['lo'], 'hi' => $z['hi'] === null ? null : (float) $z['hi'], 'source' => 'zone',
                    'zone_index' => $zoneIndex, 'zone_name' => $z['name'], 'valid_from' => $set['valid_from']];
            }
        }

        return null;
    }

    /**
     * The zones `band_zone` can name: the heart-rate set in force today, slowest first, with their
     * bounds in bpm (`hi` null = the open top zone). Empty without heart-rate zones.
     *
     * @return list<array{zone_index: int, name: string, label: ?string, lo: int, hi: ?int}>
     */
    private static function bandOptions(Context $ctx): array
    {
        $out = [];
        foreach (ZoneSets::load()->on('hr', $ctx->today)['zones'] as $z) {
            $out[] = ['zone_index' => $z['zone_index'], 'name' => $z['name'], 'label' => $z['label'], 'lo' => $z['lo'], 'hi' => $z['hi']];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<float>
     */
    private static function present(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (($r[$key] ?? null) !== null) {
                $out[] = (float) $r[$key];
            }
        }

        return $out;
    }

    /** @param list<float> $values */
    public static function median(array $values, int $digits): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        $m = $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;

        return round($m, $digits);
    }

    /** @param list<float> $values */
    private static function quantile(array $values, float $q): float
    {
        sort($values);
        $pos = (count($values) - 1) * $q;
        $lo = (int) floor($pos);
        $hi = min($lo + 1, count($values) - 1);

        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
    }

    /** @param list<string> $unreadable */
    private static function int(mixed $raw, int $default, int $min, int $max, string $key, array &$unreadable): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (! is_scalar($raw) || ! preg_match('/^\d{1,4}$/', trim((string) $raw))) {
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
    private static function float(mixed $raw, string $key, array &$unreadable): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $v = Num::toFloat(is_scalar($raw) ? (string) $raw : null);
        if ($v === null || $v <= 0) {
            $unreadable[] = $key;

            return null;
        }

        return $v;
    }
}
