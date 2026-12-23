<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

/**
 * Statistika -> Trčanje / volume:
 * window totals under the full filter contract
 * (default runs over 12 weeks), the same filter over a comparison window (prior, last_year,
 * two_years, none) with every delta naming its baseline, the window bucketed by day, week or
 * month with each bucket against the same days of its counterpart, the split by sport, this
 * week's cards, and on request the cumulative curve from 1 January or the 1st of the month.
 */
final class VolumePayload
{
    public const DEFAULT_RANGE = '12w';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $filters = Filters::read($query, $ctx, defaultSport: 'runs', defaultRange: self::DEFAULT_RANGE)->clampToData($ctx);
        $unreadable = [];
        $bucket = self::pick($query, 'bucket', Volume::BUCKETS, 'week', $unreadable);
        $compare = self::pick($query, 'compare', Volume::COMPARES, 'prior', $unreadable);
        $align = self::pick($query, 'align', ['weekday', 'date'], 'weekday', $unreadable);
        $cumulative = self::pick($query, 'cumulative', ['none', 'year', 'month'], 'none', $unreadable);
        $filters->unreadable = array_merge($filters->unreadable, $unreadable);

        $rows = SessionQuery::rows($filters);
        $totals = Volume::totals($rows, $filters, $ctx);

        $previous = null;
        $previousUnavailable = null;
        $baseline = null;
        $other = $filters->shifted($compare, $align);
        if ($other !== null) {
            $first = $ctx->firstActivityDate();
            $baseline = ['mode' => $compare, 'align' => $align, 'start' => $other->start, 'end' => $other->end,
                'days' => $other->days(), 'label' => self::label($compare, $align)];
            if ($first === null || $other->end < $first) {
                $previousUnavailable = $first === null ? 'there are no activities on file'
                    : "no data before {$first}, so there is nothing to compare this window against";
            } else {
                $previous = Volume::totals(SessionQuery::rows($other), $other, $ctx);
                if ($other->start < $first) {
                    $baseline['partial'] = "the comparison window starts before the first activity on file ({$first}): its sums are a floor";
                }
            }
        }

        return [
            'filters' => $filters->block($ctx),
            'bucket' => $bucket,
            'totals' => $totals,
            'compare' => [
                'mode' => $compare,
                'align' => $align,
                'baseline' => $baseline,
                'previous' => $previous,
                'delta' => $previous === null ? null : Volume::delta($totals, $previous),
                'previous_unavailable' => $previousUnavailable,
            ],
            'volume' => Volume::buckets($ctx, $filters, $rows, $bucket, $compare),
            'by_sport' => self::bySport($rows),
            'week' => Volume::weekCards($ctx, $filters),
            // the cumulative curve compares with the period before (prior), a year back, or nothing
            'cumulative' => $cumulative === 'none' ? null
                : Volume::cumulative($ctx, $filters, $cumulative, match ($compare) {
                    'last_year', 'two_years' => 'last_year', 'none' => 'none', default => 'prior',
                }),
            'unavailable_metrics' => Volume::UNAVAILABLE_METRICS,
            'freshness' => Freshness::build($ctx),
        ];
    }

    /**
     * The window split by sport, most time first.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function bySport(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['sport_type']][] = $r;
        }
        $time = array_sum(array_map(static fn ($r) => (int) ($r['moving_time_s'] ?? 0), $rows));
        $out = [];
        foreach ($groups as $sport => $set) {
            $entry = ['sport_type' => $sport, 'sessions' => count($set)];
            foreach (Volume::METRICS as $k) {
                $entry[$k] = Volume::sum($set, $k)['value'];
            }
            $entry += Volume::averages($set);
            $entry['share_of_time_pct'] = $time > 0 ? round(($entry['moving_time_s'] ?? 0) / $time * 100, 1) : null;
            $out[] = $entry;
        }
        usort($out, static fn ($a, $b) => ($b['moving_time_s'] ?? 0) <=> ($a['moving_time_s'] ?? 0));

        return $out;
    }

    private static function label(string $mode, string $align): string
    {
        return match ($mode) {
            'prior' => 'the same number of days just before',
            'last_year' => $align === 'date' ? 'the same dates a year earlier' : 'the same days a year earlier (364 days back, weekdays aligned)',
            'two_years' => $align === 'date' ? 'the same dates two years earlier' : 'the same days two years earlier (728 days back, weekdays aligned)',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<string>  $allowed
     * @param  list<string>  $unreadable
     */
    private static function pick(array $query, string $key, array $allowed, string $default, array &$unreadable): string
    {
        $raw = $query[$key] ?? null;
        if ($raw === null || $raw === '') {
            return $default;
        }
        $v = is_scalar($raw) ? strtolower(trim((string) $raw)) : '';
        if (! in_array($v, $allowed, true)) {
            $unreadable[] = $key;

            return $default;
        }

        return $v;
    }
}
