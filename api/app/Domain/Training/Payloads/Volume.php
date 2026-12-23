<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Figures;
use App\Domain\Training\Analytics\Sports;

/**
 * Volume arithmetic over session rows:
 * this week's cards, buckets with their comparison, the cumulative curve,
 * and window totals.
 *
 * Every figure is summed per session here rather than in SQL, because climb and descent have a
 * rule per session (Figures::climbM / descentM): a treadmill's drift is no descent, and a session
 * whose stream never arrived is a *missing* descent, counted in `missing`, never a zero.
 *
 * Missing is not zero: a bucket with sessions none of which measured a figure is null; a bucket
 * with no sessions is a real 0; a bucket (or a comparison day) before the first activity on file
 * is null and says so.
 */
final class Volume
{
    /** The summable figures, SI units, in the payload's keys. */
    public const METRICS = ['distance_m', 'moving_time_s', 'elevation_gain_m', 'elevation_loss_m', 'load'];

    public const BUCKETS = ['day', 'week', 'month'];

    public const COMPARES = ['none', 'prior', 'last_year', 'two_years'];

    /** Figures a delta compares; pace is better lower, average HR has no honest direction. */
    public const COMPARE_METRICS = ['activities', 'active_days', 'distance_m', 'moving_time_s', 'elevation_gain_m',
        'elevation_loss_m', 'load', 'longest_m', 'pace_s_per_km', 'gap_s_per_km', 'avg_hr'];

    /** The only figures whose delta carries a direction: a faster pace or GAP is lower. */
    public const LOWER_IS_BETTER = ['pace_s_per_km', 'gap_s_per_km'];

    /** Asked for and not in the data: said, not hidden. */
    public const UNAVAILABLE_METRICS = ['steps' => "Strava's activity data carries no step count"];

    /** One session's figure, or null where it was not measured. */
    public static function value(array $row, string $key): ?float
    {
        $v = match ($key) {
            'elevation_gain_m' => Figures::climbM($row),
            'elevation_loss_m' => Figures::descentM($row),
            default => $row[$key] ?? null,
        };

        return $v === null ? null : (float) $v;
    }

    /**
     * The sum of one figure over sessions, with how many could not be counted.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{value: ?float, n: int, missing: int}
     */
    public static function sum(array $rows, string $key): array
    {
        $known = [];
        foreach ($rows as $r) {
            $v = self::value($r, $key);
            if ($v !== null) {
                $known[] = $v;
            }
        }
        $n = count($rows);

        return [
            'value' => $known !== [] || $n === 0 ? round(array_sum($known), 1) : null,
            'n' => $n,
            'missing' => $n - count($known),
        ];
    }

    public static function coverageText(string $key, int $missing, int $n): ?string
    {
        if ($missing === 0) {
            return null;
        }
        $what = ['elevation_gain_m' => 'climb', 'elevation_loss_m' => 'descent', 'load' => 'load',
            'distance_m' => 'distance', 'moving_time_s' => 'moving time'][$key] ?? $key;
        $why = [
            'elevation_loss_m' => 'no altitude stream, or a treadmill or manual entry',
            'elevation_gain_m' => 'a treadmill or manual entry, or no altitude recorded',
            'load' => 'no heart rate or pace to compute it from, or not derived yet',
            'distance_m' => 'none recorded (a gym session, or a treadmill without a footpod)',
        ][$key] ?? 'not recorded';

        return "{$missing} of {$n} sessions have no {$what} ({$why}), so the sum leaves them out";
    }

    /**
     * Rows grouped by local date.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    public static function byDay(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['local_date']][] = $r;
        }

        return $out;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $byDay
     * @return list<array<string, mixed>>
     */
    public static function between(array $byDay, string $start, string $end): array
    {
        $out = [];
        foreach ($byDay as $day => $rows) {
            if ($day >= $start && $day <= $end) {
                array_push($out, ...$rows);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ this week

    /**
     * This week so far against last week over the same number of days (so a Tuesday never reads
     * as a drop), the whole of last week alongside, and the sessions by sport. The filter's own
     * window is ignored; every other narrowing (the sport first) holds.
     *
     * @return array<string, mixed>
     */
    public static function weekCards(Context $ctx, Filters $filters): array
    {
        $today = $ctx->today;
        $start = $ctx->weekStartOf($today);
        $elapsed = Dates::diff($start, $today) + 1;
        $lastStart = Dates::shift($start, -7);
        $sameEnd = Dates::shift($lastStart, $elapsed - 1);
        $lastEnd = Dates::shift($start, -1);

        $rows = SessionQuery::rows($filters->between($lastStart, $today));
        $current = array_values(array_filter($rows, static fn ($r) => $r['local_date'] >= $start));
        $last = array_values(array_filter($rows, static fn ($r) => $r['local_date'] <= $lastEnd));
        $same = array_values(array_filter($last, static fn ($r) => $r['local_date'] <= $sameEnd));
        $first = $ctx->firstActivityDate();
        $lastKnown = $first !== null && $lastEnd >= $first;
        $unknown = ['value' => null, 'n' => 0, 'missing' => 0];

        $cards = [];
        foreach (['distance_m', 'moving_time_s', 'elevation_gain_m', 'elevation_loss_m', 'load'] as $key) {
            $now = self::sum($current, $key);
            $before = $lastKnown ? self::sum($same, $key) : $unknown;
            $whole = $lastKnown ? self::sum($last, $key) : $unknown;
            $cards[] = [
                'key' => $key,
                'value' => $now['value'],
                'previous' => $before['value'],
                'delta' => $now['value'] !== null && $before['value'] !== null ? round($now['value'] - $before['value'], 1) : null,
                'last_week_total' => $whole['value'],
                'coverage' => ['n' => $now['n'], 'missing' => $now['missing'],
                    'previous_n' => $before['n'], 'previous_missing' => $before['missing']],
                'caveat' => self::coverageText($key, $now['missing'], $now['n']),
            ];
        }
        $longest = static function (array $rows): ?array {
            $best = null;
            foreach ($rows as $r) {
                if (($r['distance_m'] ?? 0) > 0 && ($best === null || $r['distance_m'] > $best['distance_m'])) {
                    $best = $r;
                }
            }

            return $best === null ? null : ['id' => (int) $best['id'], 'local_date' => $best['local_date'],
                'sport_type' => $best['sport_type'], 'distance_m' => $best['distance_m'], 'moving_time_s' => $best['moving_time_s']];
        };
        $nowLong = $longest($current);
        $beforeLong = $lastKnown ? $longest($same) : null;
        $cards[] = [
            'key' => 'longest_m',
            'value' => $nowLong['distance_m'] ?? null,
            'previous' => $beforeLong['distance_m'] ?? null,
            'delta' => $nowLong !== null && $beforeLong !== null ? round($nowLong['distance_m'] - $beforeLong['distance_m'], 1) : null,
            'last_week_total' => $lastKnown ? ($longest($last)['distance_m'] ?? null) : null,
            'session' => $nowLong,
            'previous_session' => $beforeLong,
            'coverage' => ['n' => count($current), 'missing' => 0, 'previous_n' => count($same), 'previous_missing' => 0],
            'caveat' => null,
        ];

        $bySport = [];
        foreach ([['current', $current], ['previous', $same], ['last_week', $last]] as [$slot, $set]) {
            foreach ($set as $r) {
                $s = $r['sport_type'];
                $bySport[$s] ??= ['sport_type' => $s, 'sessions' => 0, 'previous' => $lastKnown ? 0 : null,
                    'last_week' => $lastKnown ? 0 : null, 'moving_time_s' => 0, 'distance_m' => null];
                if ($slot === 'current') {
                    $bySport[$s]['sessions']++;
                    $bySport[$s]['moving_time_s'] += (int) ($r['moving_time_s'] ?? 0);
                    if (($r['distance_m'] ?? null) !== null) {
                        $bySport[$s]['distance_m'] = ($bySport[$s]['distance_m'] ?? 0) + (float) $r['distance_m'];
                    }
                } elseif ($lastKnown) {
                    $bySport[$s][$slot]++;
                }
            }
        }
        $bySport = array_values($bySport);
        usort($bySport, static fn ($a, $b) => [$b['sessions'], $b['moving_time_s']] <=> [$a['sessions'], $a['moving_time_s']]);

        return [
            'start' => $start,
            'today' => $today,
            'end' => Dates::shift($start, 6),
            'days_elapsed' => $elapsed,
            'week_start' => $ctx->weekStart,
            'sports' => $filters->sports === [] ? ['*'] : $filters->sports,
            'sessions' => count($current),
            'compare' => [
                'start' => $lastStart,
                'end' => $sameEnd,
                'whole_end' => $lastEnd,
                'sessions' => $lastKnown ? count($same) : null,
                'basis' => "last week's first {$elapsed} day(s), the same days as this week so far; "
                    .'last_week_total is the whole of last week',
                'unavailable' => $lastKnown ? null : 'last week predates the first activity on file',
            ],
            'cards' => $cards,
            'by_sport' => $bySport,
            'partial' => true,
            'note' => 'today is still being lived: a session not yet synced is not in these sums',
        ];
    }

    // ------------------------------------------------------------------ window totals

    /**
     * Totals over a window.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function totals(array $rows, Filters $filters, Context $ctx): array
    {
        $days = $filters->days();
        $unavailable = self::windowUnavailable($filters, $ctx);
        $n = count($rows);
        $out = ['start' => $filters->start, 'end' => $filters->end, 'days' => $days, 'activities' => $n];
        $missing = [];
        foreach (self::METRICS as $key) {
            $s = self::sum($rows, $key);
            $out[$key] = $unavailable !== null && $n === 0 ? null : $s['value'];
            $missing[$key] = $s['missing'];
        }
        $out['elapsed_time_s'] = $unavailable !== null && $n === 0 ? null : (float) array_sum(array_map(static fn ($r) => (int) ($r['elapsed_time_s'] ?? 0), $rows));
        $activeDays = count(array_unique(array_column($rows, 'local_date')));
        $out['active_days'] = $unavailable !== null && $n === 0 ? null : $activeDays;
        $out['rest_days'] = $unavailable !== null && $n === 0 ? null : max(0, $days - $activeDays);

        $longest = null;
        $biggest = null;
        $hrNum = 0.0;
        $hrDen = 0.0;
        $withHr = 0;
        foreach ($rows as $r) {
            if (($r['distance_m'] ?? null) !== null && ($longest === null || $r['distance_m'] > $longest)) {
                $longest = (float) $r['distance_m'];
            }
            $climb = Figures::climbM($r);
            if ($climb !== null && ($biggest === null || $climb > $biggest)) {
                $biggest = $climb;
            }
            if (($r['avg_hr'] ?? null) !== null && ($r['moving_time_s'] ?? 0) > 0) {
                $hrNum += $r['avg_hr'] * $r['moving_time_s'];
                $hrDen += $r['moving_time_s'];
                $withHr++;
            }
        }
        $out['longest_m'] = $longest;
        $out['biggest_climb_m'] = $biggest;
        $out['avg_hr'] = $hrDen > 0 ? round($hrNum / $hrDen, 1) : null;
        $out['activities_with_hr'] = $withHr;
        $out += self::averages($rows);
        $out['distance_per_week_m'] = $out['distance_m'] !== null && $days > 0 ? round($out['distance_m'] / $days * 7, 1) : null;
        $out['missing'] = $missing;
        $out['caveats'] = array_values(array_filter(array_map(
            static fn (string $k) => self::coverageText($k, $missing[$k], $n), self::METRICS)));
        $out['window_unavailable'] = $n === 0 ? $unavailable : null;

        return $out;
    }

    /**
     * Pace over foot sessions (moving time over distance, both measured), GAP pace over the
     * sessions that have a GAP distance, climb per km over sessions with both.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{pace_s_per_km: ?float, gap_s_per_km: ?float, elevation_per_km: ?float}
     */
    public static function averages(array $rows): array
    {
        $moving = 0.0;
        $distance = 0.0;
        $gapMoving = 0.0;
        $gapDistance = 0.0;
        $climb = 0.0;
        $climbKm = 0.0;
        foreach ($rows as $r) {
            $d = (float) ($r['distance_m'] ?? 0);
            $t = (float) ($r['moving_time_s'] ?? 0);
            if (Sports::isFoot($r['sport_type'] ?? null) && $d > 0 && $t > 0) {
                $moving += $t;
                $distance += $d;
                $g = (float) ($r['gap_distance_m'] ?? 0);
                if ($g > 0) {
                    $gapMoving += $t;
                    $gapDistance += $g;
                }
            }
            $c = Figures::climbM($r);
            if ($c !== null && $d > 0) {
                $climb += $c;
                $climbKm += $d / 1000;
            }
        }

        return [
            'pace_s_per_km' => $distance > 0 ? round($moving / ($distance / 1000), 1) : null,
            'gap_s_per_km' => $gapDistance > 0 ? round($gapMoving / ($gapDistance / 1000), 1) : null,
            'elevation_per_km' => $climbKm > 0 ? round($climb / $climbKm, 1) : null,
        ];
    }

    /** Why an empty window is empty when the answer is "there is no data there". */
    public static function windowUnavailable(Filters $filters, Context $ctx): ?string
    {
        $first = $ctx->firstActivityDate();
        if ($first === null) {
            return 'there are no activities on file, so every window is empty';
        }
        if ($filters->end < $first) {
            return "no data before {$first}: this window predates the first activity, its zeros are absence, not rest";
        }

        return null;
    }

    /**
     * The delta of every compared figure, with its direction.
     *
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>|null  $before
     * @return array<string, array{abs: ?float, pct: ?float, better: ?bool}>
     */
    public static function delta(array $now, ?array $before): array
    {
        $out = [];
        foreach (self::COMPARE_METRICS as $key) {
            $a = $now[$key] ?? null;
            $b = $before[$key] ?? null;
            if ($a === null || $b === null || $b == 0) {
                $out[$key] = ['abs' => null, 'pct' => null, 'better' => null];

                continue;
            }
            $change = $a - $b;
            $better = in_array($key, self::LOWER_IS_BETTER, true) && $change != 0 ? $change < 0 : null;
            $out[$key] = ['abs' => round($change, 2), 'pct' => round($change / $b * 100.0, 1), 'better' => $better];
        }

        return $out;
    }

    // ------------------------------------------------------------------ buckets

    /**
     * (key, first day, last day) of every bucket touching the window, unclipped.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function spans(string $start, string $end, string $bucket, string $weekStart): array
    {
        $out = [];
        if ($bucket === 'day') {
            foreach (Dates::range($start, $end) as $d) {
                $out[] = [$d, $d, $d];
            }
        } elseif ($bucket === 'week') {
            for ($d = Dates::weekStart($start, $weekStart); $d <= $end; $d = Dates::shift($d, 7)) {
                $out[] = [$d, $d, Dates::shift($d, 6)];
            }
        } else {
            for ($d = Dates::firstOfMonth($start); $d <= $end; $d = Dates::shift(Dates::lastOfMonth($d), 1)) {
                $out[] = [Dates::monthKey($d), $d, Dates::lastOfMonth($d)];
            }
        }

        return $out;
    }

    /**
     * Where a day of this window sits in the comparison window. `prior` moves every day back by
     * the window's own length in days, the shift Filters::shifted('prior') gives the window as a
     * whole, so the buckets' comparison windows tile exactly the days compare.previous sums (a
     * clipped first bucket does not push them a bucket further back).
     */
    private static function back(string $day, string $bucket, string $mode, int $windowDays): string
    {
        if ($mode === 'prior') {
            return Dates::shift($day, -$windowDays);
        }
        $years = $mode === 'two_years' ? 2 : 1;
        if ($bucket === 'month') {
            return Dates::shiftMonths($day, -12 * $years);
        }

        return Dates::shift($day, -364 * $years); // weekdays line up
    }

    /**
     * Every figure per bucket and the same days of the comparison window.
     *
     * @param  list<array<string, mixed>>  $rows  the window's rows (SessionQuery::rows)
     * @return array<string, mixed>
     */
    public static function buckets(Context $ctx, Filters $filters, array $rows, string $bucket, string $compare): array
    {
        $today = $ctx->today;
        $first = $ctx->firstActivityDate();
        $spans = self::spans($filters->start, $filters->end, $bucket, $ctx->weekStart);
        $windowDays = $filters->days();
        $through = min($filters->end, $today);
        $byDay = self::byDay($rows);

        $windows = [];
        foreach ($spans as [, $lo, $hi]) {
            $s = max($lo, $filters->start);
            $e = min($hi, $through);
            $windows[] = $s <= $e ? [$s, $e] : null;
        }
        $prevByDay = [];
        $cuts = array_values(array_filter($windows));
        if ($compare !== 'none' && $cuts !== []) {
            $pStart = self::back($cuts[0][0], $bucket, $compare, $windowDays);
            $pEnd = self::back($cuts[count($cuts) - 1][1], $bucket, $compare, $windowDays);
            $prevByDay = self::byDay(SessionQuery::rows($filters->between($pStart, $pEnd)));
        }

        $coverage = array_fill_keys(self::METRICS, ['n' => 0, 'missing' => 0]);
        $out = [];
        foreach ($spans as $i => [$key, $lo, $hi]) {
            $win = $windows[$i];
            $item = [
                'bucket' => $key, 'start' => $lo, 'end' => $hi,
                'partial' => $hi >= $today,
                'clipped' => $lo < $filters->start || $hi > $filters->end,
            ];
            if ($win === null || $first === null || $win[1] < $first) {
                $item += ['days' => null, 'sessions' => null, 'active_days' => null,
                    'values' => array_fill_keys(self::METRICS, null), 'missing' => array_fill_keys(self::METRICS, 0),
                    'averages' => ['pace_s_per_km' => null, 'gap_s_per_km' => null, 'elevation_per_km' => null],
                    'longest_m' => null,
                    'unavailable' => $win === null ? 'future' : 'before_first_activity'];
            } else {
                $got = self::between($byDay, $win[0], $win[1]);
                $values = [];
                $missing = [];
                foreach (self::METRICS as $k) {
                    $s = self::sum($got, $k);
                    $values[$k] = $s['value'];
                    $missing[$k] = $s['missing'];
                    $coverage[$k]['n'] += $s['n'];
                    $coverage[$k]['missing'] += $s['missing'];
                }
                $distances = array_filter(array_column($got, 'distance_m'), static fn ($d) => $d !== null);
                $item += [
                    'days' => [$win[0], $win[1]],
                    'sessions' => count($got),
                    'active_days' => count(array_unique(array_column($got, 'local_date'))),
                    'values' => $values,
                    'missing' => $missing,
                    'averages' => self::averages($got),
                    'longest_m' => $distances === [] ? null : (float) max($distances),
                    'unavailable' => $win[0] < $first ? 'starts_before_first_activity' : null,
                ];
            }
            if ($compare !== 'none') {
                if ($win === null) {
                    $item['previous'] = null;
                } else {
                    $pLo = self::back($win[0], $bucket, $compare, $windowDays);
                    $pHi = self::back($win[1], $bucket, $compare, $windowDays);
                    if ($first === null || $pHi < $first) {
                        $item['previous'] = ['start' => $pLo, 'end' => $pHi, 'sessions' => null,
                            'values' => array_fill_keys(self::METRICS, null), 'unavailable' => 'before_first_activity'];
                    } else {
                        $got = self::between($prevByDay, $pLo, $pHi);
                        $values = [];
                        foreach (self::METRICS as $k) {
                            $values[$k] = self::sum($got, $k)['value'];
                        }
                        $item['previous'] = ['start' => $pLo, 'end' => $pHi, 'sessions' => count($got), 'values' => $values,
                            'unavailable' => $pLo < $first ? 'starts_before_first_activity' : null];
                    }
                }
            }
            $out[] = $item;
        }

        $total = static function (callable $get) use ($out): array {
            $t = [];
            foreach (self::METRICS as $k) {
                $known = [];
                foreach ($out as $b) {
                    $v = ($get($b) ?? [])[$k] ?? null;
                    if ($v !== null) {
                        $known[] = $v;
                    }
                }
                $t[$k] = $known === [] ? null : round(array_sum($known), 1);
            }

            return $t;
        };
        $caveats = [];
        foreach ($coverage as $k => $c) {
            if ($c['missing'] > 0) {
                $caveats[] = ['metric' => $k, 'text' => self::coverageText($k, $c['missing'], $c['n'])] + $c;
            }
        }

        return [
            'bucket' => $bucket,
            'compare' => $compare,
            'metrics' => self::METRICS,
            'total' => $total(static fn ($b) => $b['values']),
            'previous_total' => $compare === 'none' ? null : $total(static fn ($b) => $b['previous']['values'] ?? null),
            'buckets' => $out,
            'coverage' => $coverage,
            'caveats' => $caveats,
            'basis' => match ($compare) {
                'none' => null,
                'prior' => "each {$bucket} against the same days {$windowDays} day(s) earlier, the window's own length, "
                    .'so the buckets\' comparisons add up to compare.previous: a bucket still running or cut by the window '
                    .'is compared with the same days of its counterpart',
                'last_year' => "each {$bucket} against the same days a year earlier "
                    .($bucket === 'month' ? '(the same dates)' : '(364 days back, so weekdays line up)'),
                'two_years' => "each {$bucket} against the same days two years earlier "
                    .($bucket === 'month' ? '(the same dates)' : '(728 days back, so weekdays line up)'),
            },
        ];
    }

    // ------------------------------------------------------------------ cumulative

    /**
     * The running sum of every figure from 1 January (or the 1st of this month) to today, against
     * the same dates of the period before. This period stops at
     * today (the future is not zero); a comparison day before the first activity is null.
     *
     * @return array<string, mixed>
     */
    public static function cumulative(Context $ctx, Filters $filters, string $since, string $compare): array
    {
        $since = in_array($since, ['year', 'month'], true) ? $since : 'year';
        $compare = in_array($compare, ['prior', 'last_year', 'none'], true) ? $compare : 'prior';
        $today = $ctx->today;
        $first = $ctx->firstActivityDate();
        if ($since === 'year') {
            $pStart = substr($today, 0, 4).'-01-01';
            $pEnd = substr($today, 0, 4).'-12-31';
        } else {
            $pStart = Dates::firstOfMonth($today);
            $pEnd = Dates::lastOfMonth($today);
        }
        $yearly = $since === 'year' || $compare === 'last_year';
        $back = static fn (string $d) => $yearly ? Dates::shiftYears($d, -1) : Dates::shiftMonths($d, -1);
        if ($compare === 'none') {
            $cStart = $cEnd = null;
        } elseif ($yearly) {
            $cStart = $back($pStart);
            $cEnd = $back($pEnd);
        } else {
            $cStart = Dates::shiftMonths($pStart, -1);
            $cEnd = Dates::lastOfMonth($cStart);
        }

        $cur = self::byDay(SessionQuery::rows($filters->between($pStart, $today)));
        $prev = $cStart !== null ? self::byDay(SessionQuery::rows($filters->between($cStart, $cEnd))) : [];

        $dates = [];
        $values = array_fill_keys(self::METRICS, []);
        $previous = array_fill_keys(self::METRICS, []);
        $prevDates = [];
        $running = array_fill_keys(self::METRICS, 0.0);
        $prevRunning = array_fill_keys(self::METRICS, 0.0);
        $missing = array_fill_keys(self::METRICS, 0);
        $n = 0;
        $seen = [];
        foreach (Dates::range($pStart, $pEnd) as $day) {
            $dates[] = $day;
            $known = $first !== null && $day >= $first;
            foreach (self::METRICS as $k) {
                if ($day > $today || ! $known) {
                    $values[$k][] = null;

                    continue;
                }
                $s = self::sum($cur[$day] ?? [], $k);
                $running[$k] += $s['value'] ?? 0.0;
                $missing[$k] += $s['missing'];
                $values[$k][] = round($running[$k], 1);
            }
            if ($day <= $today && $known) {
                $n += count($cur[$day] ?? []);
            }
            if ($cStart !== null) {
                $pd = $back($day);
                $prevDates[] = $pd;
                $fresh = ! isset($seen[$pd]); // a clipped day maps twice
                $seen[$pd] = true;
                foreach (self::METRICS as $k) {
                    if ($first === null || $pd < $first) {
                        $previous[$k][] = null;

                        continue;
                    }
                    if ($fresh) {
                        $prevRunning[$k] += self::sum($prev[$pd] ?? [], $k)['value'] ?? 0.0;
                    }
                    $previous[$k][] = round($prevRunning[$k], 1);
                }
            }
        }
        $iToday = Dates::diff($pStart, $today);
        $atToday = [];
        $prevAtToday = [];
        foreach (self::METRICS as $k) {
            $atToday[$k] = $values[$k][$iToday] ?? null;
            $prevAtToday[$k] = $cStart !== null ? ($previous[$k][$iToday] ?? null) : null;
        }
        $prevTotal = null;
        if ($cStart !== null) {
            $all = self::between($prev, $cStart, $cEnd);
            $prevTotal = [];
            foreach (self::METRICS as $k) {
                $prevTotal[$k] = $first === null || $cEnd < $first ? null : self::sum($all, $k)['value'];
            }
        }
        $caveats = [];
        foreach (self::METRICS as $k) {
            if ($missing[$k] > 0) {
                $caveats[] = ['metric' => $k, 'text' => self::coverageText($k, $missing[$k], $n), 'n' => $n, 'missing' => $missing[$k]];
            }
        }
        if ($cStart !== null && $first !== null && $cStart < $first) {
            $caveats[] = ['metric' => null, 'text' => "the comparison starts before the first activity on file ({$first}): its days before that are blank"];
        }

        return [
            'since' => $since,
            'compare' => $compare,
            'start' => $pStart,
            'end' => $pEnd,
            'today' => $today,
            'dates' => $dates,
            'values' => $values,
            'previous_start' => $cStart,
            'previous_end' => $cEnd,
            'previous_dates' => $cStart !== null ? $prevDates : null,
            'previous' => $cStart !== null ? $previous : null,
            'at_today' => $atToday,
            'previous_at_today' => $cStart !== null ? $prevAtToday : null,
            'previous_total' => $prevTotal,
            'caveats' => $caveats,
            'basis' => $cStart === null ? null : ($yearly
                ? 'each day against the same date a year earlier (29 February against the 28th)'
                : 'each day against the same day number of last month (a day last month did not have repeats its last day)'),
            'partial' => true,
        ];
    }
}
