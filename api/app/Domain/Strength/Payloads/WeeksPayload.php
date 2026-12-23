<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Rules;
use App\Domain\Strength\SetMath;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Activity;
use App\Models\StrengthSession;

/**
 * The gym week by week as the coach reads it (StrengthTool, view weeks; `weeks` and `end` =
 * YYYY-MM-DD in the query): sessions per week, sets, reps and tonnage (with tonnage_partial,
 * never a headline), and working sets per muscle per week, fractional (primary 1.0, secondary
 * 0.5, warm-ups never), over 1-104 weeks (default 52) that honour the user's week start.
 *
 * Missing is not zero: a week with no gym record is `no_record` with null figures; a week whose
 * sessions nobody has written the sets for reports its sessions and null sets; a muscle cell is a
 * real 0 in a week with costed sessions and null in a week without. A week cut by the window or
 * not over yet is `partial`. The window is clamped to the first gym activity or session. A manual
 * session left without a set did not happen and counts nowhere (StrengthSession::recorded).
 */
final class WeeksPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $unreadable = [];
        $weeks = 52;
        if (isset($query['weeks']) && $query['weeks'] !== '') {
            $n = filter_var($query['weeks'], FILTER_VALIDATE_INT);
            if ($n === false || $n < 1 || $n > 104) {
                $unreadable[] = 'weeks';
            } else {
                $weeks = $n;
            }
        }
        $end = $ctx->today;
        if (isset($query['end']) && $query['end'] !== '') {
            if (Dates::valid($query['end'])) {
                $end = min((string) $query['end'], $ctx->today);
            } else {
                $unreadable[] = 'end';
            }
        }
        $lastWeek = $ctx->weekStartOf($end);
        $firstWeek = Dates::shift($lastWeek, -7 * ($weeks - 1));
        $requestedStart = $firstWeek;

        $firstActivity = Activity::query()->whereIn('sport_type', Activity::GYM)->min('local_date');
        $firstSession = StrengthSession::query()->recorded()->min('local_date');
        $first = array_filter([$firstActivity ? substr((string) $firstActivity, 0, 10) : null, $firstSession ? substr((string) $firstSession, 0, 10) : null]);
        $firstData = $first === [] ? null : min($first);
        $unavailable = $firstData === null || $firstData > $end;
        $start = $firstWeek;
        if (! $unavailable && $firstData > $firstWeek) {
            $start = $firstData;
            $firstWeek = $ctx->weekStartOf($firstData);
        }
        $keys = [];
        for ($k = $firstWeek; $k <= $lastWeek; $k = Dates::shift($k, 7)) {
            $keys[] = $k;
        }
        $completeThrough = min($end, $ctx->yesterday());
        $slot = fn () => ['sessions' => 0, 'activities' => 0, 'logged' => 0, 'costed' => 0, 'sets' => 0, 'reps' => 0,
            'tonnage' => 0.0, 'weighable' => false, 'tonnage_partial' => false, 'minutes' => 0.0, 'has_minutes' => false];
        $per = array_fill_keys($keys, null);
        foreach ($keys as $k) {
            $per[$k] = $slot();
        }
        $coverage = [];
        $patterns = [];

        if (! $unavailable) {
            $activities = Activity::query()->whereIn('sport_type', Activity::GYM)
                ->whereBetween('local_date', [$firstWeek, $end])->get(['id', 'local_date', 'moving_time_s']);
            foreach ($activities as $a) {
                $k = $ctx->weekStartOf($a->local_date->format('Y-m-d'));
                if (! isset($per[$k])) {
                    continue;
                }
                $per[$k]['activities']++;
                $per[$k]['sessions']++;
                if ($a->moving_time_s) {
                    $per[$k]['minutes'] += $a->moving_time_s / 60;
                    $per[$k]['has_minutes'] = true;
                }
            }
            $index = ExerciseIndex::load($ctx->today);
            $sessions = StrengthSession::query()->recorded()->whereBetween('local_date', [$firstWeek, $end])->get();
            $lines = SessionPayload::lines($sessions->modelKeys(), $index);
            foreach ($sessions as $s) {
                $k = $ctx->weekStartOf($s->local_date->format('Y-m-d'));
                if (! isset($per[$k])) {
                    continue;
                }
                $per[$k]['logged']++;
                if ($s->activity_id === null) {
                    $per[$k]['sessions']++;
                }
                $mine = array_values(array_filter($lines[$s->getKey()] ?? [], fn ($l) => $l['sets'] !== []));
                if ($mine === []) {
                    continue;
                }
                $per[$k]['costed']++;
                $t = SetMath::totals(array_map(fn ($l) => ['metric' => $l['metric'], 'sets' => $l['sets']], $mine));
                $per[$k]['sets'] += $t['sets'];
                $per[$k]['reps'] += (int) $t['reps'];
                $per[$k]['tonnage'] += (float) ($t['tonnage_kg'] ?? 0);
                $per[$k]['weighable'] = $per[$k]['weighable'] || $t['tonnage_kg'] !== null;
                $per[$k]['tonnage_partial'] = $per[$k]['tonnage_partial'] || $t['tonnage_partial'];
                foreach ($mine as $l) {
                    $working = count(array_filter($l['sets'], [SetMath::class, 'isWorking']));
                    if ($working === 0) {
                        continue;
                    }
                    $pattern = $l['pattern'] ?? 'ostalo';
                    $patterns[$pattern] = ($patterns[$pattern] ?? 0) + $working;
                    foreach ($l['primary_muscles'] as $m) {
                        $coverage[$m][$k] = ($coverage[$m][$k] ?? 0) + $working * Rules::PRIMARY_SETS;
                    }
                    foreach ($l['secondary_muscles'] as $m) {
                        $coverage[$m][$k] = ($coverage[$m][$k] ?? 0) + $working * Rules::SECONDARY_SETS;
                    }
                }
            }
        }

        $series = [];
        foreach ($keys as $k) {
            $w = $per[$k];
            $none = $w['sessions'] === 0;
            $costed = $w['costed'] > 0;
            $series[] = [
                'week' => $k,
                'sessions' => $none ? null : $w['sessions'],
                'sessions_with_sets' => $none ? null : $w['costed'],
                'watch_only' => $none ? null : max(0, $w['sessions'] - $w['costed']),
                'sets' => $costed ? $w['sets'] : null,
                'reps' => $costed ? $w['reps'] : null,
                'tonnage_kg' => $costed && $w['weighable'] ? round($w['tonnage'], 1) : null,
                'tonnage_partial' => $costed ? $w['tonnage_partial'] : null,
                'minutes' => $w['has_minutes'] ? (int) round($w['minutes']) : null,
                'partial' => $k < $start || Dates::shift($k, 6) > $completeThrough,
                'no_record' => $none,
            ];
        }
        $costedWeeks = array_values(array_filter($keys, fn ($k) => $per[$k]['costed'] > 0));
        $costedSet = array_flip($costedWeeks);
        $rows = [];
        foreach (Rules::MUSCLES as $m) {
            $cells = [];
            $states = [];
            foreach ($keys as $k) {
                $known = isset($costedSet[$k]);
                $value = $known ? round((float) ($coverage[$m][$k] ?? 0.0), 1) : null;
                $cells[] = $value;
                $states[] = Rules::coverageState($value);
            }
            $rows[] = ['muscle' => $m, 'sets' => $cells, 'states' => $states, 'total' => round(array_sum($coverage[$m] ?? []), 1)];
        }
        $order = array_flip(Rules::MUSCLES);
        usort($rows, fn ($a, $b) => [-$a['total'], $order[$a['muscle']]] <=> [-$b['total'], $order[$b['muscle']]]);
        $patternRows = [];
        foreach (Rules::LEDGER_PATTERNS as $p) {
            $patternRows[] = ['pattern' => $p, 'sets' => isset($patterns[$p]) ? round($patterns[$p], 1) : null, 'no_record' => ! isset($patterns[$p])];
        }
        arsort($patterns);
        foreach ($patterns as $p => $n) {
            if (! in_array($p, Rules::LEDGER_PATTERNS, true)) {
                $patternRows[] = ['pattern' => $p, 'sets' => round($n, 1), 'no_record' => false];
            }
        }
        $untouched = $costedWeeks === [] ? [] : array_values(array_map(fn ($r) => $r['muscle'], array_filter($rows, fn ($r) => $r['total'] == 0)));

        $totalSessions = array_sum(array_map(fn ($k) => $per[$k]['sessions'], $keys));
        $totalCosted = array_sum(array_map(fn ($k) => $per[$k]['costed'], $keys));
        $caveats = [];
        if ($unavailable) {
            $caveats[] = ['code' => 'window_unavailable', 'text' => 'the window is before the first gym record: its weeks are a gap, not rest'];
        } elseif ($firstWeek > $requestedStart) {
            $caveats[] = ['code' => 'clamped', 'weeks' => count($keys), 'from' => $firstWeek, 'text' => 'fewer weeks than asked: there is no gym record before the first one shown'];
        }
        if (! $unavailable && $totalSessions === 0) {
            $caveats[] = ['code' => 'no_sessions', 'text' => 'no gym session in the window: the grid is empty for want of records, not of sets'];
        } elseif ($totalSessions > 0 && $totalCosted === 0) {
            $caveats[] = ['code' => 'no_sets', 'n' => $totalSessions, 'text' => 'no session in the window has its sets written, so the grid cannot say what was not covered'];
        } elseif ($totalCosted < $totalSessions) {
            $caveats[] = ['code' => 'watch_only', 'n' => $totalSessions - $totalCosted, 'text' => 'sessions without written sets: their weeks show a dash, not a zero'];
        }
        if (array_filter($series, fn ($s) => $s['tonnage_partial'] === true) !== []) {
            $caveats[] = ['code' => 'tonnage_floor', 'text' => 'in some weeks a set has no weight, so the tonnage of those weeks is a floor'];
        }
        if ($untouched !== []) {
            $caveats[] = ['code' => 'untouched', 'muscles' => $untouched, 'text' => 'no working set in the whole window'];
        }

        return [
            'end' => $end,
            'weeks' => $weeks,
            'week_start' => $ctx->weekStart,
            'unreadable' => $unreadable,
            'window_unavailable' => $unavailable,
            'week_keys' => $keys,
            'series' => $series,
            'coverage' => $rows,
            'patterns' => $patternRows,
            'untouched' => $untouched,
            'first_logged_week' => $costedWeeks[0] ?? null,
            'bands' => [
                ['key' => 'none', 'lo' => null, 'hi' => 0],
                ['key' => 'under', 'lo' => 0, 'hi' => Rules::COVERAGE_UNDER],
                ['key' => 'held', 'lo' => Rules::COVERAGE_UNDER, 'hi' => Rules::COVERAGE_OVER],
                ['key' => 'over', 'lo' => Rules::COVERAGE_OVER, 'hi' => null],
            ],
            'counting' => ['primary' => Rules::PRIMARY_SETS, 'secondary' => Rules::SECONDARY_SETS, 'warmups' => false],
            'totals' => ['sessions' => $totalSessions, 'sessions_with_sets' => $totalCosted, 'watch_only' => $totalSessions - $totalCosted],
            'caveats' => $caveats,
            'basis' => [
                'sessions' => 'gym activities from the watch plus sessions logged without one; a linked session is its activity, counted once',
                'sets_per_muscle' => 'working sets, a primary muscle 1, a secondary 0.5 (Pelland et al. 2026); warm-ups never count',
                'tonnage' => 'weight x reps of weighted movements; a set without a weight makes it a floor. Never a headline; kilograms never feed a load curve.',
            ],
        ];
    }
}
