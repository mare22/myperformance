<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Analytics\Recovery;
use App\Domain\Training\Analytics\Spike;
use App\Domain\Training\Analytics\Sports;
use App\Models\DailyLoad;
use App\Models\Race;
use App\Models\WellnessCheckin;

/**
 * Statistics -> Load:
 * the daily load lanes over a window - daily load, CTL, ATL, TSB, ACWR,
 * ramp, monotony, strain - with every number's evidence tier and the band edges it is placed
 * against, the latest values as positions (never verdicts), how settled the curves are, the
 * morning recovery against its own baseline, the spike rule over the window, the fitness change
 * and the target race.
 *
 * Daily load covers every sport (it is the body's load, not a sport's): no sport filter applies.
 * A day whose sessions include one with no computable load is `partial` (its load is a floor).
 */
final class LoadPayload
{
    public const DEFAULT_RANGE = '180d';

    /**
     * The spike block looks back at most this far, whatever the window: every session is compared
     * with the 30 days before it, so a longer list says nothing new and costs a quadratic scan.
     * `spikes.start` is the day it starts.
     */
    public const SPIKE_MAX_DAYS = 365;

    /** Each lane, its unit and its tier key (Load::METRIC_TIERS). */
    public const LANES = [
        'load' => ['unit' => 'load', 'tier' => 'load'],
        'ctl' => ['unit' => 'load', 'tier' => 'ctl'],
        'atl' => ['unit' => 'load', 'tier' => 'atl'],
        'tsb' => ['unit' => 'load', 'tier' => 'tsb'],
        'acwr' => ['unit' => 'ratio', 'tier' => 'acwr'],
        'ramp_pct' => ['unit' => '%', 'tier' => 'ramp_pct'],
        'monotony' => ['unit' => 'ratio', 'tier' => 'monotony'],
        'strain' => ['unit' => 'load', 'tier' => 'strain'],
    ];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        [$start, $end, $range, $unreadable] = self::window($ctx, $query);

        $daily = DailyLoad::query()->where('local_date', '>=', $start)->where('local_date', '<=', $end)
            ->orderBy('local_date')->get()->map(fn (DailyLoad $d) => [
                'local_date' => $d->local_date->format('Y-m-d'),
                'load' => $d->load,
                'activity_count' => $d->activity_count,
                'unloaded_count' => $d->unloaded_count,
                'partial' => $d->unloaded_count > 0,
                'ctl' => $d->ctl, 'atl' => $d->atl, 'tsb' => $d->tsb, 'acwr' => $d->acwr,
                'ramp_pct' => $d->ramp_pct, 'monotony' => $d->monotony, 'strain' => $d->strain,
            ])->values()->all();
        $latest = $daily === [] ? null : $daily[count($daily) - 1];

        $first = DailyLoad::query()->min('local_date');
        $last = DailyLoad::query()->max('local_date');
        $warmup = null;
        if ($first !== null && $last !== null) {
            $span = Dates::span(substr((string) $first, 0, 10), substr((string) $last, 0, 10));
            $warmup = ['days_of_history' => $span, 'first' => substr((string) $first, 0, 10),
                'ctl_settled' => $span >= Load::CTL_DAYS, 'acwr_settled' => $span >= 50,
                'basis' => 'CTL needs its '.Load::CTL_DAYS.'-day time constant and the 28-day ACWR denominator about 50 days of history before either is worth reading'];
        }
        $windowUnavailable = null;
        if ($daily === []) {
            $windowUnavailable = $first === null ? 'no daily load on file yet: nothing has been derived'
                : ($end < substr((string) $first, 0, 10) ? 'this window predates the first day of load on file' : 'no daily load in this window');
        }

        $tsb = $latest['tsb'] ?? null;

        return [
            'window' => ['start' => $start, 'end' => $end, 'range' => $range, 'unreadable' => $unreadable,
                'days' => Dates::span($start, $end)],
            'freshness' => Freshness::build($ctx),
            'window_unavailable' => $windowUnavailable,
            'lanes' => self::LANES,
            'daily' => $daily,
            'weekly' => self::weekly($ctx, $daily, $start, $end),
            'current' => $latest === null ? null : $latest + [
                'as_of' => $latest['local_date'],
                'acwr_position' => Load::acwrVerdict($latest['acwr']),
                'tsb_position' => Load::tsbPosition($tsb),
                'tsb_band' => Load::tsbBand($tsb),
                'tsb_description' => Load::tsbVerdict($tsb),
                'monotony_description' => Load::monotonyVerdict($latest['monotony']),
            ],
            'warmup' => $warmup,
            ...Load::evidence(),
            'recovery' => self::recovery($ctx),
            'spikes' => self::spikes($ctx, max($start, Dates::shift($ctx->today, -(self::SPIKE_MAX_DAYS - 1)))),
            'fitness' => [
                'ctl' => $latest['ctl'] ?? null,
                'as_of' => $latest['local_date'] ?? null,
                'change_7d' => Load::ctlChange($daily, 7),
                'change_28d' => Load::ctlChange($daily, 28),
                'basis' => 'CTL on the last day minus CTL 7 (and 28) days earlier: points of fitness gained or lost. A description; no band applies.',
            ],
            'race' => self::targetRace($ctx),
        ];
    }

    /**
     * The window from range / start / end (presets as in Filters), default 180 days.
     *
     * @param  array<string, mixed>  $query
     * @return array{0: string, 1: string, 2: string, 3: list<string>}
     */
    public static function window(Context $ctx, array $query): array
    {
        $f = Filters::read(array_intersect_key($query, array_flip(['range', 'start', 'end'])), $ctx,
            defaultSport: 'all', defaultRange: self::DEFAULT_RANGE)->clampToData($ctx);

        return [$f->start, $f->end, $f->range, $f->unreadable];
    }

    /**
     * The window's weeks (the user's week start): summed load, sessions, and whether the week is
     * whole and over.
     *
     * @param  list<array<string, mixed>>  $daily
     * @return list<array<string, mixed>>
     */
    private static function weekly(Context $ctx, array $daily, string $start, string $end): array
    {
        $byWeek = [];
        foreach ($daily as $d) {
            $byWeek[$ctx->weekStartOf($d['local_date'])][] = $d;
        }
        $out = [];
        foreach (Volume::spans($start, $end, 'week', $ctx->weekStart) as [$key, $lo, $hi]) {
            $days = $byWeek[$key] ?? [];
            $out[] = [
                'bucket' => $key, 'start' => $lo, 'end' => $hi,
                'days' => count($days),
                'load' => $days === [] ? null : round(array_sum(array_column($days, 'load')), 1),
                'sessions' => $days === [] ? null : array_sum(array_column($days, 'activity_count')),
                'unloaded' => $days === [] ? null : array_sum(array_column($days, 'unloaded_count')),
                'partial' => $hi >= $ctx->today || $lo < $start || $hi > $end || count($days) < 7,
            ];
        }

        return $out;
    }

    /**
     * Morning recovery (sleep, rMSSD, resting HR) against the user's own 28 days before today;
     * shared with the Today screen (TodayPayload).
     *
     * @return array<string, mixed>
     */
    public static function recovery(Context $ctx): array
    {
        $records = WellnessCheckin::query()
            ->where('local_date', '>=', Dates::shift($ctx->today, -Recovery::LANE_DAYS - Recovery::BASELINE_DAYS))
            ->orderBy('local_date')->get()->map(fn (WellnessCheckin $w) => [
                'date' => $w->local_date->format('Y-m-d'),
                'sleep_secs' => $w->sleep_s,
                'hrv_rmssd' => $w->hrv_rmssd_ms,
                'resting_hr' => $w->resting_hr,
            ])->all();

        return Recovery::recovery($records, $ctx->today);
    }

    /** @return array<string, mixed> */
    public static function spikes(Context $ctx, string $start): array
    {
        $rows = SessionQuery::fetch(SessionQuery::base()
            ->whereIn('activities.sport_type', Sports::FOOT)
            ->where('activities.local_date', '>=', Dates::shift($start, -Spike::LOOKBACK_DAYS))
            ->where('activities.local_date', '<=', $ctx->today)
            ->select(SessionQuery::columns())
            ->orderBy('activities.start_utc'));

        return self::compactSpikes(Spike::sessionSpikes($rows, $start, $ctx->today));
    }

    /** How many sessions without a figure are named one by one (the count is always whole). */
    public const SPIKE_MISSING_LISTED = 40;

    /**
     * Spike::sessionSpikes for the wire: each session's band as its key (the bands themselves,
     * with their hazard ratios, ship once in `bands`), and the missing-figure lists cut to
     * SPIKE_MISSING_LISTED with `missing_more` saying by how much. `flagged` counts the sessions
     * in a band of the studied measure (distance).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function compactSpikes(array $result): array
    {
        $flagged = 0;
        foreach ($result['sessions'] as &$s) {
            foreach (array_keys(Spike::MEASURES) as $m) {
                if (isset($s[$m]) && is_array($s[$m])) {
                    $s[$m]['band'] = $s[$m]['band']['key'] ?? null;
                }
            }
            $flagged += ($s['distance']['band'] ?? null) !== null ? 1 : 0;
        }
        unset($s);
        foreach ($result['coverage'] as &$c) {
            $c['missing_more'] = max(0, count($c['missing_sessions']) - self::SPIKE_MISSING_LISTED);
            $c['missing_sessions'] = array_slice($c['missing_sessions'], 0, self::SPIKE_MISSING_LISTED);
        }
        unset($c);
        $result['flagged'] = $flagged;

        return $result;
    }

    /**
     * The next upcoming A race, else the next race; null without one.
     *
     * @return array<string, mixed>|null
     */
    public static function targetRace(Context $ctx): ?array
    {
        $upcoming = Race::query()->where('local_date', '>=', $ctx->today)
            ->whereNotIn('status', ['cancelled', 'dns'])
            ->orderBy('local_date')->get();
        $target = $upcoming->first(fn (Race $r) => $r->priority?->value === 'A') ?? $upcoming->first();
        if ($target === null) {
            return null;
        }
        $date = $target->local_date->format('Y-m-d');

        return [
            'id' => $target->id, 'name' => $target->name, 'date' => $date, 'priority' => $target->priority?->value,
            'format' => $target->format?->value, 'distance_m' => $target->distance_m,
            'days_until' => Dates::diff($ctx->today, $date),
            'basis' => 'the next upcoming A race, else the next race',
        ];
    }
}
