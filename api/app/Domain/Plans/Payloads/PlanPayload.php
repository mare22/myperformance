<?php

declare(strict_types=1);

namespace App\Domain\Plans\Payloads;

use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Plans\PlanMatcher;
use App\Domain\Plans\PlanProjection;
use App\Domain\Plans\Workout;
use App\Domain\Plans\WorkoutView;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Training\Payloads\Freshness;
use App\Models\Enums\PlanWeekKind;
use App\Models\Enums\SkipReason;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\TrainingPlan;
use Illuminate\Support\Collection;

/**
 * Plan: the plan, which day is today in it (`focus`), today in
 * full, the selected week (purpose line, notes, every session with what was asked, what happened,
 * its status and its ratio with basis and direction, the seven days with their sums, the counts
 * with training as the denominator, load target vs planned vs actual), every week's summary (any
 * week is reachable), the block, the next session, the goal race with its countdown, the prose
 * sections and a Tier C projection.
 *
 * Plan against actual is counts (done / moved / missed / skipped / pending / unknown) plus
 * per-session ratios - never an adherence percentage, never a verdict from "missed". `unknown`
 * (decided by the last synced activity and freshness) keeps an unsynced watch from reading as a
 * missed session. A dash load is not a zero; a ceiling never reads "under"; 2 % tolerance at
 * every edge. Prose and conditionals stay prose, verbatim.
 *
 * Query: `plan` (an id; default the plan in force), `week` (an index, or `next`) or `date` (the
 * week containing it); default the week holding today, else the next, else the last.
 */
final class PlanPayload
{
    /** @param array<string, mixed> $query */
    public static function build(Context $ctx, array $query = []): array
    {
        $plans = TrainingPlan::query()->orderBy('start_date')->orderBy('id')->get();
        $unreadable = [];
        $plan = self::choose($ctx, $plans, $query['plan'] ?? null, $unreadable);
        $fresh = Freshness::build($ctx);

        $base = [
            'today' => $ctx->today,
            'timezone' => $ctx->timezone,
            'week_start' => $ctx->weekStart,
            'freshness' => $fresh,
            'plans' => $plans->sortByDesc(fn (TrainingPlan $p) => $p->start_date->format('Y-m-d'))->map(fn (TrainingPlan $p) => [
                'id' => (int) $p->getKey(), 'title' => $p->title, 'status' => $p->statusOn($ctx->today)->value,
                'start_date' => $p->start_date->format('Y-m-d'), 'end_date' => $p->end_date->format('Y-m-d'),
                'source' => self::source($p), 'selected' => $plan !== null && $p->is($plan),
            ])->values()->all(),
            'plan' => null,
            'not_found_reason' => null,
            'focus' => null,
            'today_block' => null,
            'selected_week' => null,
            'week' => null,
            'weeks' => [],
            'next_session' => null,
            'goal_race' => null,
            'goal_race_note' => null,
            'block' => null,
            'unplanned' => [],
            'plan_sections' => [],
            'parse_notes' => [],
            'projection' => null,
            'filters' => ['unreadable' => $unreadable],
            'vocab' => self::vocab(),
            'rules' => self::rules(),
            'caveats' => [],
            'basis' => ['adherence' => PlanMatcher::ADHERENCE_NOTE],
        ];
        if ($plan === null) {
            $base['not_found_reason'] = $plans->isEmpty() ? 'no_plans' : 'no_plan_selected';

            return $base;
        }

        $weekRows = PlanWeek::query()->where('training_plan_id', $plan->getKey())->orderBy('week_index')->get();
        $sessionModels = PlanSession::query()->where('training_plan_id', $plan->getKey())
            ->orderBy('local_date')->orderBy('seq')->orderBy('id')->get();
        $base['plan'] = self::planView($ctx, $plan, $weekRows->isNotEmpty());
        $base['plan_sections'] = self::sections($plan);
        $base['parse_notes'] = array_values((array) ($plan->parse_notes ?? []));
        [$base['goal_race'], $base['goal_race_note']] = self::goalRace($ctx, $plan, $weekRows);
        if ($fresh['stale']) {
            $base['caveats'][] = 'freshness_stale';
        }
        if ($weekRows->isEmpty()) {
            $base['not_found_reason'] = 'no_weeks';

            return $base;
        }

        // match the whole block once: a session's flex window may reach into the next week
        $sessions = $sessionModels->map(fn (PlanSession $s) => PlanMatcher::row($s))->all();
        $first = $weekRows->first()->start_date->format('Y-m-d');
        $last = $weekRows->last()->end_date->format('Y-m-d');
        [$rows, $unplannedAll] = PlanMatcher::matchBlock($sessions, $first, $last, $ctx->today, $fresh);
        $goalDate = $base['goal_race']['date'] ?? null;
        foreach ($sessions as &$s) {
            $s['is_goal_race'] = $goalDate !== null && $s['date'] === $goalDate && $s['is_key'] && ! $s['is_rest'];
        }
        unset($s);

        $weeks = $weekRows->map(fn (PlanWeek $w) => [
            'model' => $w,
            'week_index' => (int) $w->week_index,
            'start_date' => $w->start_date->format('Y-m-d'),
            'end_date' => $w->end_date->format('Y-m-d'),
        ])->all();
        $selected = self::selectWeek($weeks, $query, $ctx->today, $unreadable);
        $base['filters']['unreadable'] = $unreadable;
        $current = null;
        foreach ($weeks as $w) {
            if ($w['start_date'] <= $ctx->today && $ctx->today <= $w['end_date']) {
                $current = $w['week_index'];
            }
        }
        $firstFuture = null;
        foreach ($weeks as $w) {
            if ($w['start_date'] > $ctx->today) {
                $firstFuture = $w['week_index'];
                break;
            }
        }

        $weekOf = static function (string $date) use ($weeks): ?int {
            foreach ($weeks as $w) {
                if ($w['start_date'] <= $date && $date <= $w['end_date']) {
                    return $w['week_index'];
                }
            }

            return null;
        };
        $summaries = [];
        $selectedWeek = null;
        foreach ($weeks as $i => $w) {
            $inWeek = array_values(array_filter($sessions, fn ($s) => $s['date'] >= $w['start_date'] && $s['date'] <= $w['end_date']));
            $summary = self::weekSummary($ctx, $w['model'], $inWeek, $rows);
            // moved by hand into another week: not in this week's counts, but never without a trace
            $summary['moved_out'] = PlanMatcher::movedOut($sessions, $w['start_date'], $w['end_date'], $weekOf);
            $summary['selected'] = $w['week_index'] === $selected;
            $summary['prev_index'] = $weeks[$i - 1]['week_index'] ?? null;
            $summary['next_index'] = $weeks[$i + 1]['week_index'] ?? null;
            $summaries[] = $summary;
            if ($w['week_index'] === $selected) {
                $unplanned = array_values(array_filter($unplannedAll,
                    fn ($a) => $a['local_date'] >= $w['start_date'] && $a['local_date'] <= $w['end_date']));
                $selectedWeek = $summary + [
                    'notes_md' => $w['model']->notes_md,
                    'notes_words' => $w['model']->notes_md === null ? 0 : (int) preg_match_all('/\w+/u', $w['model']->notes_md),
                    'sessions' => array_map(fn ($s) => self::sessionView($s, $ctx), $inWeek),
                    // planned from this week's sessions; done from every session of the block (flex crosses weeks)
                    'days' => PlanMatcher::dayRows($inWeek, $unplanned, $w['start_date'], $w['end_date'], $ctx->today, $sessions),
                    'unplanned' => $unplanned,
                    'denominator' => count($inWeek).' sessions written for '.$w['start_date'].'..'.$w['end_date']
                        .', matched against activities on the same local date plus each session\'s own flex window',
                ];
            }
        }

        $through = $current !== null
            ? $weeks[array_search($current, array_column($weeks, 'week_index'), true)]['end_date']
            : ($firstFuture !== null ? $weeks[array_search($firstFuture, array_column($weeks, 'week_index'), true)]['end_date'] : null);
        if ($through !== null) {
            $base['projection'] = PlanProjection::build($sessions, $ctx->today, Dates::shift($through, 1));
        }

        $focus = self::focus($weeks, $ctx->today);
        $base['focus'] = $focus;
        $base['today_block'] = self::todayBlock($ctx, $focus, $sessions, $unplannedAll);
        $base['selected_week'] = $selected;
        $base['week'] = $selectedWeek;
        $base['weeks'] = $summaries;
        $base['next_session'] = self::nextSession($sessions, $ctx->today);
        $base['unplanned'] = array_values(array_filter($unplannedAll, fn ($a) => $a['local_date'] >= $first && $a['local_date'] <= $last));
        $base['block'] = self::block($summaries, $ctx->today, $first, $last);

        return $base;
    }

    // ------------------------------------------------------------------ the plan

    /**
     * The plan asked for, else the one in force: the active one (the latest to start when two
     * cover today), else the next upcoming, else the latest that is not a draft, else the latest.
     * A plan's status is what it is today (TrainingPlan::statusOn), not what was stored when it
     * came in: a plan that has ended is no longer the active one.
     *
     * @param  Collection<int, TrainingPlan>  $plans
     * @param  list<string>  $unreadable
     */
    public static function choose(Context $ctx, $plans, mixed $want, array &$unreadable = []): ?TrainingPlan
    {
        if ($want !== null && $want !== '') {
            if (is_scalar($want) && ctype_digit((string) $want)) {
                $hit = $plans->first(fn (TrainingPlan $p) => (int) $p->getKey() === (int) $want);
                if ($hit !== null) {
                    return $hit;
                }
            }
            $unreadable[] = 'plan';
        }
        $status = fn (TrainingPlan $p) => $p->statusOn($ctx->today)->value;

        return $plans->filter(fn ($p) => $status($p) === 'active')->last()
            ?? $plans->filter(fn ($p) => $status($p) === 'upcoming')->first()
            ?? $plans->filter(fn ($p) => $status($p) !== 'draft')->last()
            ?? $plans->last();
    }

    /** `file` when the plan was imported from a plan file (its text is kept), `app` otherwise. */
    public static function source(TrainingPlan $plan): string
    {
        return $plan->source_md !== null ? 'file' : 'app';
    }

    /** @return array<string, mixed> */
    private static function planView(Context $ctx, TrainingPlan $plan, bool $structured): array
    {
        $source = self::source($plan);

        return [
            'id' => (int) $plan->getKey(),
            'slug' => $plan->slug,
            'title' => $plan->title,
            'status' => $plan->statusOn($ctx->today)->value,
            'start_date' => $plan->start_date->format('Y-m-d'),
            'end_date' => $plan->end_date->format('Y-m-d'),
            'race_id' => $plan->race_id === null ? null : (int) $plan->race_id,
            'source' => $source,
            'structured' => $structured,
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function sections(TrainingPlan $plan): array
    {
        $out = [];
        foreach (array_values((array) ($plan->sections ?? [])) as $i => $s) {
            $out[] = [
                'number' => $i + 1,
                'title' => $s['title'] ?? null,
                'level' => $s['level'] ?? null,
                'where' => $s['where'] ?? null,
                'md' => $s['md'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * The plan's goal race with its countdown and the week it falls in; null and a code when the
     * plan names none or it is gone. The countdown is this and nothing else.
     *
     * @param  Collection<int, PlanWeek>  $weeks
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function goalRace(Context $ctx, TrainingPlan $plan, $weeks): array
    {
        if ($plan->race_id === null) {
            return [null, 'no_goal_race'];
        }
        $race = Race::query()->find($plan->race_id);
        if ($race === null) {
            return [null, 'goal_race_missing'];
        }
        $date = $race->local_date->format('Y-m-d');
        $week = $weeks->first(fn (PlanWeek $w) => $w->start_date->format('Y-m-d') <= $date && $w->end_date->format('Y-m-d') >= $date);

        return [[
            'id' => (int) $race->getKey(),
            'name' => $race->name,
            'date' => $date,
            'start_time' => $race->start_time === null ? null : substr((string) $race->start_time, 0, 5),
            'days_until' => Dates::diff($ctx->today, $date),
            'weeks_until' => round(Dates::diff($ctx->today, $date) / 7, 1),
            'is_past' => $date < $ctx->today,
            'priority' => $race->priority?->value,
            'distance_m' => $race->distance_m,
            'elevation_gain_m' => $race->elevation_gain_m,
            'format' => $race->format?->value,
            'week_index' => $week === null ? null : (int) $week->week_index,
        ], null];
    }

    // ------------------------------------------------------------------ weeks

    /**
     * @param  list<array<string, mixed>>  $weeks
     * @param  array<string, mixed>  $query
     * @param  list<string>  $unreadable
     */
    private static function selectWeek(array $weeks, array $query, string $today, array &$unreadable): int
    {
        $indexes = array_column($weeks, 'week_index');
        $want = $query['week'] ?? null;
        if (is_scalar($want) && (string) $want !== '') {
            $want = (string) $want;
            if ($want === 'next') {
                foreach ($weeks as $w) {
                    if ($w['start_date'] > $today) {
                        return $w['week_index'];
                    }
                }

                return end($indexes);
            }
            if (ctype_digit($want) && in_array((int) $want, $indexes, true)) {
                return (int) $want;
            }
            $unreadable[] = 'week';
        }
        $date = $query['date'] ?? null;
        if (is_scalar($date) && (string) $date !== '') {
            if (Dates::valid((string) $date)) {
                foreach ($weeks as $w) {
                    if ($w['start_date'] <= $date && $date <= $w['end_date']) {
                        return $w['week_index'];
                    }
                }
            }
            $unreadable[] = 'date';
        }
        foreach ($weeks as $w) {
            if ($w['start_date'] <= $today && $today <= $w['end_date']) {
                return $w['week_index'];
            }
        }
        foreach ($weeks as $w) {
            if ($w['start_date'] > $today) {
                return $w['week_index'];
            }
        }

        return end($indexes);
    }

    /**
     * One week's summary: what it asks (kind, purpose, load target, planned sums - floors when a
     * row said "-"), what happened (straight from the activities, every sport; runs apart), the
     * counts and the load against its target band once the week is over.
     *
     * @param  list<array<string, mixed>>  $sessions  matched rows of this week
     * @param  list<array<string, mixed>>  $rows  the block's activities
     * @return array<string, mixed>
     */
    public static function weekSummary(Context $ctx, PlanWeek $w, array $sessions, array $rows): array
    {
        $start = $w->start_date->format('Y-m-d');
        $end = $w->end_date->format('Y-m-d');
        $state = $start <= $ctx->today && $ctx->today <= $end ? 'current' : ($end < $ctx->today ? 'past' : 'future');
        $counts = PlanMatcher::counts($sessions, $ctx->today);
        $training = array_values(array_filter($sessions, fn ($s) => ! $s['is_rest']));
        $loads = array_values(array_filter(array_column($sessions, 'load_planned'), fn ($v) => $v !== null));
        $sumOrNull = static function (array $values): ?float {
            $values = array_values(array_filter($values, fn ($v) => $v !== null));

            return $values === [] ? null : round(array_sum(array_map('floatval', $values)), 1);
        };
        $planned = [
            'load' => $loads === [] ? null : round(array_sum($loads), 1),
            'load_partial' => array_filter($training, fn ($s) => $s['load_planned'] === null) !== [],
            'load_estimated' => array_filter($sessions, fn ($s) => $s['load_planned'] !== null && $s['load_estimated']) !== [],
            'distance_min_m' => $sumOrNull(array_map(fn ($s) => $s['distance_min_m'] ?? $s['distance_max_m'], $sessions)),
            'distance_max_m' => $sumOrNull(array_column($sessions, 'distance_max_m')),
            // a gym session has no distance because it has none; a hike with no dose is a floor
            'distance_partial' => array_filter($training, fn ($s) => $s['distance_max_m'] === null && $s['duration_max_s'] === null
                && ! in_array($s['sport_type'], TrainingPlanFile::DISTANCELESS_SPORTS, true)) !== [],
            'run_distance_max_m' => $sumOrNull(array_map(fn ($s) => Sports::isRun($s['sport_type']) ? $s['distance_max_m'] : null, $sessions)),
            'duration_max_s' => ($d = $sumOrNull(array_column($sessions, 'duration_max_s'))) === null ? null : (int) $d,
        ];
        $actual = self::actual($rows, $start, min($end, $ctx->today));
        if ($start > $ctx->today) {
            $actual = null; // nothing can have happened yet
        }

        $suppressed = null;
        if ($state === 'current') {
            $suppressed = $counts['training_pending'] > 0 ? 'week_not_over_sessions_ahead' : 'week_not_over';
        } elseif ($state === 'future') {
            $suppressed = 'week_not_started';
        }
        $min = $w->load_target_min;
        $max = $w->load_target_max;
        $position = null;
        if ($state === 'past' && $actual !== null && $actual['load'] !== null && ($min !== null || $max !== null)) {
            $t = PlanMatcher::RANGE_TOLERANCE;
            $position = $min !== null && $actual['load'] < $min * (1 - $t) ? 'below'
                : ($max !== null && $actual['load'] > $max * (1 + $t) ? 'above' : 'within');
        }

        return [
            'week_index' => (int) $w->week_index,
            'start_date' => $start,
            'end_date' => $end,
            'kind' => $w->kind?->value,
            'heading' => $w->heading,
            'purpose' => $w->purpose,
            'state' => $state,
            'partial' => $state === 'current',
            'aligns_with_week_start' => $ctx->weekStartOf($start) === $start,
            'session_count' => count($sessions),
            'counts' => $counts,
            'planned' => $planned,
            'actual' => $actual,
            'load_target' => [
                'min' => $min,
                'max' => $max,
                'planned' => $planned['load'],
                'planned_partial' => $planned['load_partial'],
                'actual' => $actual['load'] ?? null,
                // below / within / above the band (2 % tolerance) - a position, never a verdict; null until the week is over
                'position' => $position,
            ],
            'ratio_suppressed_reason' => $suppressed,
        ];
    }

    /**
     * What a span really cost, every sport, straight from the activities; runs apart.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function actual(array $rows, string $start, string $end): array
    {
        $in = array_values(array_filter($rows, fn ($r) => $r['local_date'] >= $start && $r['local_date'] <= $end));
        $sum = static function (array $values, int $digits = 1): ?float {
            $values = array_values(array_filter($values, fn ($v) => $v !== null));

            return $values === [] ? null : round(array_sum($values), $digits);
        };
        $runs = array_values(array_filter($in, fn ($r) => Sports::isRun($r['sport_type'])));

        return [
            'activities' => count($in),
            'distance_m' => $sum(array_column($in, 'distance_m')),
            'run_distance_m' => $sum(array_column($runs, 'distance_m')),
            'moving_time_s' => ($t = $sum(array_column($in, 'moving_time_s'), 0)) === null ? null : (int) $t,
            'load' => $sum(array_column($in, 'load')),
            'unloaded' => count(array_filter($in, fn ($r) => $r['load'] === null)),
        ];
    }

    // ------------------------------------------------------------------ sessions and days

    /**
     * A matched session as every surface draws it: what was asked, what happened, the status,
     * the ratio with basis and direction, and whether a hand edit is still possible.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    public static function sessionView(array $s, Context $ctx): array
    {
        /** @var PlanSession $m */
        $m = $s['model'];
        $spanEnd = $s['date_end'] ?? $s['date'];
        $workout = WorkoutView::of($m, $ctx, $s['date']);

        return [
            'id' => $s['id'],
            'client_id' => $m->client_id,
            'version' => (int) ($m->version ?? 1),
            'plan_id' => (int) $m->training_plan_id,
            'date' => $s['date'],
            'date_end' => $s['date_end'],
            'seq' => $s['seq'],
            'sport_type' => $s['sport_type'],
            'is_rest' => $s['is_rest'],
            'title' => $m->title,
            'name' => $workout['name'],
            'rest' => $workout['rest'],
            'workout' => $workout['workout'],
            'prescription_md' => $m->prescription_md,
            'dose_text' => $m->dose_text,
            'distance_min_m' => $s['distance_min_m'],
            'distance_max_m' => $s['distance_max_m'],
            'duration_min_s' => $s['duration_min_s'],
            'duration_max_s' => $s['duration_max_s'],
            'is_ceiling' => $s['is_ceiling'],
            'load_planned' => $s['load_planned'],
            'load_estimated' => $s['load_estimated'],
            'is_key' => $s['is_key'],
            'is_goal_race' => $s['is_goal_race'] ?? false,
            'flex_days' => $s['flex_days'],
            'start_time' => $m->start_time === null ? null : substr((string) $m->start_time, 0, 5),
            'strength' => $m->strength,
            'labels' => $m->labels,
            'note' => $m->note,
            'skip_reason' => $s['skip_reason'],
            'skip_note' => $m->skip_note,
            'planned_date' => $s['planned_date'],
            'moved_by_hand_days' => $s['moved_by_hand_days'] ?? null,
            'linked_activity_id' => $s['explicit_activity_id'],
            'status' => $s['status'] ?? null,
            'open' => $s['open'] ?? false,
            'day_offset' => $s['day_offset'] ?? 0,
            'window_closes' => $s['window_closes'] ?? null,
            'links' => $s['links'] ?? [],
            'actual' => $s['actual'] ?? null,
            'actual_activities' => $s['actual_activities'] ?? [],
            'basis' => $s['basis'] ?? 'none',
            'ratio' => $s['ratio'] ?? null,
            'direction' => $s['direction'] ?? null,
            'estimator_mismatch' => $s['estimator_mismatch'] ?? false,
            'range_note' => $s['range_note'] ?? null,
            'rest_runs' => $s['rest_runs'] ?? [],
            // what a hand edit may still change (a day that is over is never rewritten)
            'editable' => [
                'move' => $s['date'] >= $ctx->today,
                'dose' => $s['date'] >= $ctx->today,
                'skip' => ! $s['is_rest'],
                'link' => ! $s['is_rest'],
                'delete' => $s['date'] >= $ctx->today,
            ],
            'over' => $spanEnd < $ctx->today,
            'edited_at' => $m->edited_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Which day of the block "today" means: today inside a week; before the block the first day
     * (and how far off); after it the last day; in a gap between two fences the next week's first.
     *
     * @param  list<array<string, mixed>>  $weeks
     * @return array<string, mixed>
     */
    public static function focus(array $weeks, string $today): array
    {
        $hit = null;
        foreach ($weeks as $w) {
            if ($w['start_date'] <= $today && $today <= $w['end_date']) {
                $hit = $w;
            }
        }
        if ($hit !== null) {
            [$week, $date, $reason] = [$hit, $today, 'today'];
        } elseif ($today < $weeks[0]['start_date']) {
            [$week, $date, $reason] = [$weeks[0], $weeks[0]['start_date'], 'before_plan'];
        } elseif ($today > $weeks[count($weeks) - 1]['end_date']) {
            $week = $weeks[count($weeks) - 1];
            [$date, $reason] = [$week['end_date'], 'after_plan'];
        } else {
            $week = $weeks[count($weeks) - 1];
            foreach ($weeks as $w) {
                if ($w['start_date'] > $today) {
                    $week = $w;
                    break;
                }
            }
            [$date, $reason] = [$week['start_date'], 'between_weeks'];
        }

        return ['date' => $date, 'week_index' => $week['week_index'], 'reason' => $reason, 'days_until' => Dates::diff($today, $date)];
    }

    /**
     * The focus day in full: its sessions (a multi-day one running through it included), its
     * day row (with what was done for another day's session: `day.activities[].counted_for`) and
     * what was done outside the plan.
     *
     * @param  array<string, mixed>  $focus
     * @param  list<array<string, mixed>>  $sessions
     * @param  list<array<string, mixed>>  $unplanned
     * @return array<string, mixed>
     */
    private static function todayBlock(Context $ctx, array $focus, array $sessions, array $unplanned): array
    {
        $day = $focus['date'];
        $on = array_values(array_filter($sessions, fn ($s) => $s['date'] <= $day && $day <= ($s['date_end'] ?? $s['date'])));
        $extra = array_values(array_filter($unplanned, fn ($a) => $a['local_date'] === $day));
        $rows = PlanMatcher::dayRows($on, $extra, $day, $day, $ctx->today, $sessions);

        return [
            'date' => $day,
            'reason' => $focus['reason'],
            'is_today' => $day === $ctx->today,
            'sessions' => array_map(fn ($s) => self::sessionView($s, $ctx), $on),
            'day' => $rows[0] ?? null,
            'unplanned' => $extra,
        ];
    }

    /**
     * The first session after today that is not rest and still pending ("when do I train
     * again"); strictly after today - a session still open today is today's.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return array<string, mixed>|null
     */
    private static function nextSession(array $sessions, string $today): ?array
    {
        foreach ($sessions as $s) {
            if ($s['date'] > $today && ! $s['is_rest'] && ($s['status'] ?? null) === 'pending') {
                /** @var PlanSession $m */
                $m = $s['model'];

                return [
                    'id' => $s['id'], 'date' => $s['date'], 'date_end' => $s['date_end'], 'sport_type' => $s['sport_type'],
                    'title' => $m->title, 'name' => Workout::read($m->prescription_md, $m->title)['name'],
                    'dose_text' => $m->dose_text, 'distance_max_m' => $s['distance_max_m'],
                    'duration_max_s' => $s['duration_max_s'], 'load_planned' => $s['load_planned'], 'is_key' => $s['is_key'],
                    'start_time' => $m->start_time === null ? null : substr((string) $m->start_time, 0, 5),
                    'days_until' => Dates::diff($today, $s['date']),
                ];
            }
        }

        return null;
    }

    /**
     * The block as a whole: where today is in it, and the finished weeks summed (counts as "17
     * of 21", planned and actual kilometres and load, with which of them is a floor).
     *
     * @param  list<array<string, mixed>>  $weeks  summaries
     * @return array<string, mixed>
     */
    private static function block(array $weeks, string $today, string $first, string $last): array
    {
        $done = array_values(array_filter($weeks, fn ($w) => $w['state'] === 'past'));
        $sum = static function (array $values): ?float {
            $values = array_values(array_filter($values, fn ($v) => $v !== null));

            return $values === [] ? null : round(array_sum($values), 1);
        };
        $kinds = [];
        foreach ($weeks as $w) {
            $kind = $w['kind'];
            $lastRun = $kinds === [] ? null : $kinds[count($kinds) - 1];
            if ($lastRun !== null && $lastRun['kind'] === $kind) {
                $kinds[count($kinds) - 1]['weeks']++;
                $kinds[count($kinds) - 1]['end_date'] = $w['end_date'];
                $kinds[count($kinds) - 1]['last_week_index'] = $w['week_index'];
            } else {
                $kinds[] = ['kind' => $kind, 'weeks' => 1, 'start_date' => $w['start_date'], 'end_date' => $w['end_date'],
                    'first_week_index' => $w['week_index'], 'last_week_index' => $w['week_index']];
            }
        }
        $current = null;
        foreach ($weeks as $i => $w) {
            if ($w['state'] === 'current') {
                $current = $i + 1;
            }
        }

        return [
            'first_week_start' => $first,
            'last_week_end' => $last,
            'weeks_total' => count($weeks),
            'weeks_done' => count($done),
            'current_position' => $current,
            'days_to_end' => Dates::diff($today, $last),
            'phases' => $kinds,
            'completed_planned_distance_m' => $sum(array_map(fn ($w) => $w['planned']['distance_max_m'], $done)),
            'completed_planned_distance_partial' => array_filter($done, fn ($w) => $w['planned']['distance_partial']) !== [],
            'completed_actual_run_distance_m' => $sum(array_map(fn ($w) => $w['actual']['run_distance_m'] ?? null, $done)),
            'completed_planned_load' => $sum(array_map(fn ($w) => $w['planned']['load'], $done)),
            'completed_planned_load_partial' => array_filter($done, fn ($w) => $w['planned']['load_partial']) !== [],
            'completed_actual_load' => $sum(array_map(fn ($w) => $w['actual']['load'] ?? null, $done)),
            // "17 of 21" over the finished weeks - a count beside a count, never a percentage
            'completed_done' => $done === [] ? null : array_sum(array_map(fn ($w) => $w['counts']['done'], $done)),
            'completed_training' => $done === [] ? null : array_sum(array_map(fn ($w) => $w['counts']['training'], $done)),
            'counts' => self::sumCounts($weeks),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $weeks
     * @return array<string, int>
     */
    private static function sumCounts(array $weeks): array
    {
        $out = [];
        foreach ($weeks as $w) {
            foreach ($w['counts'] as $k => $v) {
                if (is_int($v)) {
                    $out[$k] = ($out[$k] ?? 0) + $v;
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ vocabulary

    /** @return array<string, list<string>> the closed sets the screen translates (codes, never prose) */
    public static function vocab(): array
    {
        return [
            'statuses' => PlanMatcher::STATUSES,
            'kinds' => PlanWeekKind::values(),
            'skip_reasons' => SkipReason::values(),
            'bases' => ['distance', 'duration', 'load', 'none'],
            'directions' => ['on', 'over', 'under', 'within'],
            'range_notes' => ['above_ceiling', 'above_band', 'below_band'],
            'positions' => ['below', 'within', 'above'],
        ];
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'range_tolerance' => PlanMatcher::RANGE_TOLERANCE,
            'default_flex_days' => PlanSession::DEFAULT_FLEX_DAYS,
            'key_flex_days' => 0,
        ];
    }
}
