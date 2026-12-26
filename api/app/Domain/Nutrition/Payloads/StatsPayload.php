<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\DayLog;
use App\Domain\Nutrition\Goals;
use App\Domain\Nutrition\Support\Totals;
use App\Domain\Training\Analytics\Energy;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Training\Payloads\Filters;
use App\Models\JournalEntry;
use App\Models\Meal;
use App\Models\WellnessCheckin;

/**
 * Statistics -> Nutrition: kcal against the goal per day and per week, what the eating was made of,
 * and the body weight beside it, over the training screens' window presets (`range`, `start`,
 * `end`; default 12 weeks; a window before the first logged meal is clamped to it).
 *
 * Missing is not zero: a day with nothing logged is `logged: false` with null kcal, left out of
 * every mean and drawn as a gap; a day with a meal still waiting is a floor and is left out of the
 * balance (`complete: false`); today is never a whole day (`in_progress`). The balance
 * sums only whole, costed, finished days and names every exclusion. Weight comes
 * from the journal's weigh-ins and the morning check-ins (a weigh-in wins on its day); the rolling
 * mean is over the measured days of the 7 before, null where there are none.
 */
final class StatsPayload
{
    public const DEFAULT_RANGE = '12w';

    public const ROLLING_DAYS = 7;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $f = Filters::read(array_intersect_key($query, array_flip(['range', 'start', 'end'])), $ctx,
            defaultSport: 'all', defaultRange: self::DEFAULT_RANGE);
        $start = $f->start;
        $end = min($f->end, $ctx->today);
        $first = Meal::query()->min('local_date');
        $first = $first === null ? null : substr((string) $first, 0, 10);
        $clamped = false;
        if ($first !== null && $start < $first && $end >= $first) {
            $start = $first;
            $clamped = true;
        }
        $window = ['start' => $start, 'end' => $end, 'days' => Dates::span($start, $end), 'range' => $f->range,
            'unreadable' => $f->unreadable, 'clamped_to_first_meal' => $clamped, 'first_meal' => $first];
        $unavailable = $first === null || $end < $first;

        $dates = $start <= $end ? Dates::range($start, $end) : [];
        $log = DayLog::load($start, $end, light: true);
        $dayRows = [];
        $totals = [];
        $unparsed = [];
        foreach ($dates as $d) {
            $dayRows[$d] = $log->day($d);
            $totals[$d] = $dayRows[$d]['logged'] ? $dayRows[$d]['totals'] : [];
            $unparsed[$d] = $dayRows[$d]['unparsed'];
        }
        $targets = (new Goals($ctx))->targets($dates, $totals, $unparsed);

        $days = [];
        foreach ($dates as $d) {
            $row = $dayRows[$d];
            $t = $targets[$d];
            $kcal = $row['logged'] ? $row['totals']['kcal'] : null;
            $days[] = [
                'date' => $d,
                'logged' => $row['logged'],
                'kcal' => $kcal,
                'floor' => $row['floor'],
                'unparsed' => $row['unparsed'],
                'in_progress' => $d >= $ctx->today,
                'complete' => $row['logged'] && ! $row['floor'] && $kcal !== null && $d < $ctx->today,
                'goal_kcal' => $t['kcal'],
                'goal_low' => self::goalEdge($t, 'low'),
                'goal_high' => self::goalEdge($t, 'high'),
                'goal_source' => $t['source'],
                'protein_g' => $row['logged'] ? $row['totals']['protein_g'] : null,
                'carb_g' => $row['logged'] ? $row['totals']['carb_g'] : null,
                'fat_g' => $row['logged'] ? $row['totals']['fat_g'] : null,
                'ethanol_g' => $row['logged'] ? $row['totals']['ethanol_g'] : null,
                'macro_goals' => ($t['macros']['reason'] ?? null) === null
                    ? array_intersect_key($t['macros'], array_flip(Totals::MACROS)) : null,
            ];
        }

        $weight = self::weight($start, $end);

        return [
            'window' => $window,
            'window_unavailable' => $unavailable,
            'days' => $days,
            'weeks' => self::weeks($ctx, $days, $weight['points']),
            'balance' => self::balance($days, $targets),
            'macro_shares' => self::shares($days),
            'weight' => $weight,
            'caveats' => self::caveats($days, $weight),
        ];
    }

    /** @param array<string, mixed> $t */
    private static function goalEdge(array $t, string $edge): ?int
    {
        if ($t['kcal'] === null || $t['base'][$edge] === null || $t['base']['kcal'] === null) {
            return null;
        }

        return (int) ($t['kcal'] - $t['base']['kcal'] + $t['base'][$edge]);
    }

    /**
     * The window's balance over the days that can be compared (whole, costed, over), with the
     * goal's range summed beside its point and every exclusion counted.
     *
     * @param  list<array<string, mixed>>  $days
     * @param  array<string, array<string, mixed>>  $targets
     * @return array<string, mixed>
     */
    private static function balance(array $days, array $targets): array
    {
        $comparable = array_values(array_filter($days, fn ($d) => $d['complete'] && $d['goal_kcal'] !== null));
        $target = array_sum(array_map(fn ($d) => $d['goal_kcal'], $comparable));
        $intake = array_sum(array_map(fn ($d) => $d['kcal'], $comparable));
        $has = $comparable !== [];
        $low = $has ? array_sum(array_map(fn ($d) => $d['goal_low'] ?? $d['goal_kcal'], $comparable)) : null;
        $high = $has ? array_sum(array_map(fn ($d) => $d['goal_high'] ?? $d['goal_kcal'], $comparable)) : null;
        $sources = array_values(array_unique(array_map(fn ($d) => $d['goal_source'], $comparable)));
        $balance = $has ? Num::round($intake - $target, 1) : null;

        return [
            'days' => count($days),
            'days_logged' => count(array_filter($days, fn ($d) => $d['logged'])),
            'days_not_logged' => count(array_filter($days, fn ($d) => ! $d['logged'])),
            'days_partial' => count(array_filter($days, fn ($d) => $d['logged'] && $d['floor'] && ! $d['in_progress'])),
            'days_in_progress' => count(array_filter($days, fn ($d) => $d['in_progress'])),
            'days_compared' => count($comparable),
            'target_kcal' => $has ? Num::roundInt($target) : null,
            'target_low_kcal' => $low === null ? null : Num::roundInt($low),
            'target_high_kcal' => $high === null ? null : Num::roundInt($high),
            'target_range_source' => $sources === [] ? null : (count($sources) === 1 ? $sources[0] : 'mixed'),
            'intake_kcal' => $has ? Num::round($intake, 1) : null,
            'balance_kcal' => $balance,
            'balance_low_kcal' => $has && $high !== null ? Num::round($intake - $high, 1) : null,
            'balance_high_kcal' => $has && $low !== null ? Num::round($intake - $low, 1) : null,
            'mean_intake_kcal' => $has ? Num::round($intake / count($comparable), 1) : null,
            'mean_target_kcal' => $has ? Num::round($target / count($comparable), 1) : null,
            'mass_equivalent_kg' => $balance === null ? null : Num::round($balance / Energy::KCAL_PER_KG_MASS, 2),
            'kcal_per_kg' => Energy::KCAL_PER_KG_MASS,
        ];
    }

    /**
     * What the window was made of, against what it aimed at, over the compared days (one day
     * without a macro makes that macro unknown): shares of the macros' own Atwater energy.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private static function shares(array $days): array
    {
        $comparable = array_values(array_filter($days, fn ($d) => $d['complete']));
        $sum = function (callable $pick) use ($comparable): array {
            $out = [];
            foreach (Totals::MACROS as $m) {
                $out[$m] = $comparable === [] ? null : Totals::sumOrNull(array_map(fn ($d) => $pick($d), $comparable), $m);
            }

            return $out;
        };
        $intake = $sum(fn ($d) => $d);
        $target = $sum(fn ($d) => $d['macro_goals']);
        $poured = array_sum(array_filter(array_map(fn ($d) => $d['ethanol_g'], $comparable)));
        $intake['ethanol_g'] = $poured > 0 ? Num::round($poured, 1) : null;

        // The same over the compared days that state all three macros (a quick add without its
        // macros leaves its day out here and is counted, instead of making the window unknown).
        $stated = array_values(array_filter($comparable, fn ($d) => $d['protein_g'] !== null && $d['carb_g'] !== null && $d['fat_g'] !== null));
        $statedSum = function (callable $pick) use ($stated): array {
            $out = [];
            foreach (Totals::MACROS as $m) {
                $out[$m] = $stated === [] ? null : Totals::sumOrNull(array_map(fn ($d) => $pick($d), $stated), $m);
            }

            return $out;
        };
        $statedIntake = $statedSum(fn ($d) => $d);
        $statedEthanol = array_sum(array_filter(array_map(fn ($d) => $d['ethanol_g'], $stated)));
        $statedIntake['ethanol_g'] = $statedEthanol > 0 ? Num::round($statedEthanol, 1) : null;
        $statedTarget = $statedSum(fn ($d) => $d['macro_goals']);
        $statedKcal = $stated === [] ? null : array_sum(array_map(fn ($d) => (float) $d['kcal'], $stated));

        return [
            'days' => count($comparable),
            'intake' => $intake + ['percent' => Totals::split($intake)],
            'target' => $target + ['percent' => Totals::split($target)],
            'stated' => [
                'days' => count($stated),
                'days_left_out' => count($comparable) - count($stated),
                'kcal' => $statedKcal === null ? null : Num::round($statedKcal, 1),
                'intake' => $statedIntake + ['percent' => Totals::split($statedIntake)],
                'target' => $statedTarget + ['percent' => Totals::split($statedTarget)],
            ],
            'basis' => 'atwater_macro_energy',
        ];
    }

    /**
     * Weeks of the window (the user's week start): logged days, the mean kcal and goal over the
     * whole costed finished days, and the week's mean weight.
     *
     * @param  list<array<string, mixed>>  $days
     * @param  list<array<string, mixed>>  $weights
     * @return list<array<string, mixed>>
     */
    private static function weeks(Context $ctx, array $days, array $weights): array
    {
        $out = [];
        foreach ($days as $d) {
            $ws = $ctx->weekStartOf($d['date']);
            $out[$ws] ??= ['start' => $ws, 'end' => Dates::shift($ws, 6), 'days' => 0, 'days_logged' => 0, 'days_complete' => 0,
                'kcal' => [], 'goal' => [], 'weights' => [], 'partial' => false];
            $w = &$out[$ws];
            $w['days']++;
            $w['days_logged'] += $d['logged'] ? 1 : 0;
            if ($d['in_progress']) {
                $w['partial'] = true;
            }
            if ($d['complete']) {
                $w['days_complete']++;
                $w['kcal'][] = $d['kcal'];
                if ($d['goal_kcal'] !== null) {
                    $w['goal'][] = $d['goal_kcal'];
                }
            }
            unset($w);
        }
        foreach ($weights as $p) {
            $ws = $ctx->weekStartOf($p['date']);
            if (isset($out[$ws])) {
                $out[$ws]['weights'][] = $p['kg'];
            }
        }

        return array_values(array_map(function (array $w) {
            $mean = fn (array $v) => $v === [] ? null : Num::round(array_sum($v) / count($v), 1);
            $row = [
                'start' => $w['start'], 'end' => $w['end'], 'days' => $w['days'], 'days_logged' => $w['days_logged'],
                'days_complete' => $w['days_complete'], 'partial' => $w['partial'] || $w['days'] < 7,
                'kcal_mean' => $mean($w['kcal']), 'goal_mean' => count($w['goal']) === count($w['kcal']) ? $mean($w['goal']) : null,
                'weight_mean_kg' => $w['weights'] === [] ? null : Num::round(array_sum($w['weights']) / count($w['weights']), 2),
                'weights' => count($w['weights']),
            ];
            $row['balance_mean_kcal'] = $row['kcal_mean'] === null || $row['goal_mean'] === null ? null : Num::round($row['kcal_mean'] - $row['goal_mean'], 1);

            return $row;
        }, $out));
    }

    /**
     * Measured weights in the window (journal weigh-ins win over a check-in's weight on the same
     * day) and the rolling mean over the measured days of the 7 up to each day (null without any:
     * a gap, never an interpolated value).
     *
     * @return array<string, mixed>
     */
    private static function weight(string $start, string $end): array
    {
        $from = Dates::shift($start, -(self::ROLLING_DAYS - 1));
        $points = [];
        foreach (WellnessCheckin::query()->whereBetween('local_date', [$from, $end])->whereNotNull('weight_kg')->get(['local_date', 'weight_kg']) as $c) {
            $points[$c->local_date->format('Y-m-d')] = ['kg' => (float) $c->weight_kg, 'source' => 'checkin'];
        }
        $journal = JournalEntry::query()->where('type', 'weight')->whereBetween('local_date', [$from, $end])->whereNotNull('value')
            ->orderBy('local_date')->orderBy('id')->get(['local_date', 'value']);
        foreach ($journal as $j) {
            $points[$j->local_date->format('Y-m-d')] = ['kg' => (float) $j->value, 'source' => 'journal'];
        }
        ksort($points);

        $rolling = [];
        $inWindow = [];
        foreach (Dates::range($start, $end) as $d) {
            $vals = [];
            for ($i = 0; $i < self::ROLLING_DAYS; $i++) {
                $k = Dates::shift($d, -$i);
                if (isset($points[$k])) {
                    $vals[] = $points[$k]['kg'];
                }
            }
            $rolling[] = ['date' => $d, 'kg' => $vals === [] ? null : Num::round(array_sum($vals) / count($vals), 2), 'n' => count($vals)];
        }
        foreach ($points as $d => $p) {
            if ($d >= $start && $d <= $end) {
                $inWindow[] = ['date' => $d] + $p;
            }
        }
        $firstKg = $inWindow[0]['kg'] ?? null;
        $lastKg = $inWindow === [] ? null : $inWindow[count($inWindow) - 1]['kg'];

        return [
            'points' => $inWindow,
            'rolling' => $rolling,
            'rolling_days' => self::ROLLING_DAYS,
            'n' => count($inWindow),
            'first' => $inWindow[0] ?? null,
            'last' => $inWindow === [] ? null : $inWindow[count($inWindow) - 1],
            'change_kg' => $firstKg === null || count($inWindow) < 2 ? null : Num::round($lastKg - $firstKg, 2),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @param  array<string, mixed>  $weight
     * @return list<string>
     */
    private static function caveats(array $days, array $weight): array
    {
        $out = [];
        if (array_filter($days, fn ($d) => ! $d['logged']) !== []) {
            $out[] = 'unlogged_days_left_out';
        }
        if (array_filter($days, fn ($d) => $d['logged'] && $d['floor'] && ! $d['in_progress']) !== []) {
            $out[] = 'partial_days_left_out';
        }
        if (array_filter($days, fn ($d) => $d['in_progress']) !== []) {
            $out[] = 'today_in_progress';
        }
        if (array_filter($days, fn ($d) => $d['goal_source'] === 'estimate') !== []) {
            $out[] = 'goal_is_estimate';
        }
        if ($weight['n'] < 2) {
            $out[] = 'few_weights';
        }
        $out[] = 'kcal_per_kg_is_a_convention';

        return $out;
    }
}
