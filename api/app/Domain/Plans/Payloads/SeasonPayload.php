<?php

declare(strict_types=1);

namespace App\Domain\Plans\Payloads;

use App\Domain\Plans\LifeEvents;
use App\Domain\Plans\PlanMatcher;
use App\Domain\Plans\PlanProjection;
use App\Domain\Training\Analytics\Predict;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Training\Payloads\Freshness;
use App\Domain\Training\Payloads\LoadPayload;
use App\Domain\Training\Payloads\RecordsPayload;
use App\Models\LifeEvent;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\TrainingPlan;
use Illuminate\Support\Collection;

/**
 * Sezona: from the plan's first week (or this week) to the goal race and past it to the season's
 * end - one row per week with the plan's kind, what it asks (km, load, time; floors when a row
 * said "-"), what happened, the counts (never a percentage), the races of that week (priority,
 * distance, climb, a prediction when the race is predictable) and the life events the athlete added
 * (weddings, travel, work). The fitness projection rides along as a described line (Tier C):
 * measured fitness carried over the plan's own load estimates, stopping where the plan gives no
 * load and at the plan's end - never invented past it.
 *
 * Rows are 7-day spans anchored on the plan's weeks (a plan week is the plan's own seven days);
 * before and after the plan they continue in steps of seven, and without a plan they follow the
 * user's week start. `focus_index` is this week's row: the phone opens there (today first).
 *
 * Query: `plan` (an id; default the plan in force), `until` (YYYY-MM-DD, a later season end).
 */
final class SeasonPayload
{
    /** At most this many weeks (a season, not a career). */
    public const MAX_WEEKS = 80;

    /** The season starts at most this many weeks before this week. */
    public const MAX_WEEKS_BACK = 26;

    /** Without a plan or a race the season shows this many weeks ahead. */
    public const DEFAULT_WEEKS_AHEAD = 12;

    /** @param array<string, mixed> $query */
    public static function build(Context $ctx, array $query = []): array
    {
        $unreadable = [];
        $plans = TrainingPlan::query()->orderBy('start_date')->orderBy('id')->get();
        $plan = PlanPayload::choose($ctx, $plans, $query['plan'] ?? null, $unreadable);
        $fresh = Freshness::build($ctx);
        $weekRows = $plan === null ? collect() : PlanWeek::query()->where('training_plan_id', $plan->getKey())->orderBy('week_index')->get();

        // the goal: the plan's goal race, else the next A race, else the next race
        $goal = null;
        $goalNote = null;
        if ($plan !== null) {
            [$goal, $goalNote] = PlanPayload::goalRace($ctx, $plan, $weekRows);
        }
        if ($goal === null) {
            $target = LoadPayload::targetRace($ctx);
            if ($target !== null) {
                $goal = ['id' => (int) $target['id'], 'name' => $target['name'], 'date' => $target['date'],
                    'days_until' => $target['days_until'], 'weeks_until' => round($target['days_until'] / 7, 1),
                    'priority' => $target['priority'], 'distance_m' => $target['distance_m'], 'format' => $target['format'],
                    'is_past' => false, 'source' => 'next_race'];
            }
        } else {
            $goal['source'] = 'plan';
        }

        // the window
        $thisWeek = $ctx->weekStartOf($ctx->today);
        $anchor = $weekRows->isNotEmpty() ? $weekRows->first()->start_date->format('Y-m-d') : $thisWeek;
        $start = min($anchor, self::alignBack($anchor, $thisWeek));
        // an old plan does not drag the season years back: at most half a year before this week
        $start = max($start, self::alignBack($start, Dates::shift($thisWeek, -self::MAX_WEEKS_BACK * 7)));
        $planEnd = $weekRows->isNotEmpty() ? $weekRows->last()->end_date->format('Y-m-d') : null;
        $candidates = array_filter([$planEnd, $goal['date'] ?? null], fn ($d) => $d !== null && $d >= $ctx->today);
        $endReason = $candidates === [] ? 'default' : (($goal['date'] ?? null) !== null && ($goal['date'] ?? '') >= ($planEnd ?? '') ? 'goal_race' : 'plan_end');
        $end = $candidates === [] ? Dates::shift($ctx->today, self::DEFAULT_WEEKS_AHEAD * 7) : max($candidates);
        $until = $query['until'] ?? null;
        if (is_scalar($until) && (string) $until !== '') {
            if (Dates::valid((string) $until) && (string) $until > $end) {
                $end = (string) $until;
                $endReason = 'query';
            } elseif (! Dates::valid((string) $until)) {
                $unreadable[] = 'until';
            }
        }

        // rows of seven days anchored on the plan's weeks
        $spans = self::spans($weekRows, $start, $end);
        $windowEnd = $spans === [] ? $end : $spans[count($spans) - 1]['end'];

        // plan against actual over the plan, once (as the plan screen matches it)
        $sessions = [];
        $unplanned = [];
        $flexMax = 0;
        if ($plan !== null && $weekRows->isNotEmpty()) {
            $sessions = PlanSession::query()->where('training_plan_id', $plan->getKey())->orderBy('local_date')->orderBy('seq')
                ->get()->map(fn (PlanSession $s) => PlanMatcher::row($s))->all();
            $flexMax = max([0, ...array_map(fn ($s) => $s['flex_days'], $sessions)]);
        }
        $rows = PlanMatcher::activities(Dates::shift($start, -$flexMax), Dates::shift($windowEnd, $flexMax));
        if ($sessions !== []) {
            $unplanned = PlanMatcher::match($sessions, $rows, $ctx->today, $fresh);
        }

        $projection = null;
        if ($sessions !== [] && $planEnd !== null && $planEnd >= $ctx->today) {
            $projection = PlanProjection::build($sessions, $ctx->today, Dates::shift(min($planEnd, $windowEnd), 1));
        }
        $projected = [];
        foreach ($projection['days'] ?? [] as $d) {
            $projected[$d['date']] = $d;
        }

        $races = self::races($ctx, $start);
        $events = LifeEvent::query()->where(fn ($q) => $q->where('local_date', '>=', $start)->orWhere('end_date', '>=', $start))
            ->orderBy('local_date')->orderBy('id')->get();

        $weeks = [];
        $focus = null;
        foreach ($spans as $i => $span) {
            /** @var PlanWeek|null $pw */
            $pw = $span['plan_week'];
            $inWeek = $pw === null ? [] : array_values(array_filter($sessions, fn ($s) => $s['date'] >= $span['start'] && $s['date'] <= $span['end']));
            $state = $span['start'] <= $ctx->today && $ctx->today <= $span['end'] ? 'current' : ($span['end'] < $ctx->today ? 'past' : 'future');
            if ($state === 'current') {
                $focus = $i;
            }
            $summary = $pw === null ? null : PlanPayload::weekSummary($ctx, $pw, $inWeek, $rows);
            $actual = $span['start'] > $ctx->today ? null : PlanPayload::actual($rows, $span['start'], min($span['end'], $ctx->today));
            // the projection at the week's end (or its last projected day inside the week)
            $point = null;
            foreach (Dates::range($span['start'], $span['end']) as $day) {
                if (isset($projected[$day])) {
                    $point = $projected[$day];
                }
            }
            $weeks[] = [
                'index' => $i,
                'start_date' => $span['start'],
                'end_date' => $span['end'],
                'state' => $state,
                'in_plan' => $pw !== null,
                'plan_week_index' => $pw === null ? null : (int) $pw->week_index,
                'kind' => $pw?->kind?->value,
                'heading' => $pw?->heading,
                'purpose' => $pw?->purpose,
                'planned' => $summary['planned'] ?? null,
                'load_target' => $summary['load_target'] ?? null,
                'actual' => $actual,
                'counts' => $summary['counts'] ?? null,
                'unplanned' => $pw === null ? null : count(array_filter($unplanned, fn ($a) => $a['local_date'] >= $span['start'] && $a['local_date'] <= $span['end'])),
                'race_ids' => array_values(array_map(fn ($r) => $r['id'], array_filter($races, fn ($r) => $r['date'] >= $span['start'] && $r['date'] <= $span['end']))),
                'event_ids' => $events->filter(fn (LifeEvent $e) => $e->local_date->format('Y-m-d') <= $span['end'] && $e->lastDay() >= $span['start'])
                    ->map(fn (LifeEvent $e) => (int) $e->getKey())->values()->all(),
                'projection' => $point === null ? null : ['date' => $point['date'], 'ctl' => $point['ctl'], 'atl' => $point['atl'],
                    'tsb_morning' => $point['tsb_morning']],
            ];
        }

        foreach ($races as &$r) {
            $r['week_index'] = null;
            foreach ($weeks as $w) {
                if ($r['date'] >= $w['start_date'] && $r['date'] <= $w['end_date']) {
                    $r['week_index'] = $w['index'];
                }
            }
            $r['is_goal'] = $goal !== null && (int) $goal['id'] === $r['id'];
        }
        unset($r);

        $caveats = [];
        if ($fresh['stale']) {
            $caveats[] = 'freshness_stale';
        }
        if ($projection !== null && $projection['stops_at'] !== null) {
            $caveats[] = 'projection_stops_at_dash';
        }
        if ($planEnd !== null && $windowEnd > $planEnd) {
            $caveats[] = 'projection_ends_with_plan';
        }

        return [
            'today' => $ctx->today,
            'timezone' => $ctx->timezone,
            'week_start' => $ctx->weekStart,
            'freshness' => $fresh,
            'plan' => $plan === null ? null : [
                'id' => (int) $plan->getKey(), 'title' => $plan->title, 'status' => $plan->statusOn($ctx->today)->value,
                'start_date' => $plan->start_date->format('Y-m-d'), 'end_date' => $plan->end_date->format('Y-m-d'),
                'source' => PlanPayload::source($plan), 'weeks' => $weekRows->count(),
            ],
            'plans' => $plans->map(fn (TrainingPlan $p) => ['id' => (int) $p->getKey(), 'title' => $p->title, 'status' => $p->statusOn($ctx->today)->value,
                'start_date' => $p->start_date->format('Y-m-d'), 'end_date' => $p->end_date->format('Y-m-d')])->values()->all(),
            'goal_race' => $goal,
            'goal_race_note' => $goalNote,
            'window' => ['start' => $start, 'end' => $windowEnd, 'end_reason' => $endReason, 'weeks' => count($weeks),
                'capped' => count($spans) >= self::MAX_WEEKS],
            'focus_index' => $focus,
            'weeks' => $weeks,
            'phases' => self::phases($weeks),
            'races' => $races,
            'events' => $events->map(fn (LifeEvent $e) => LifeEvents::view($e))->values()->all(),
            'projection' => $projection,
            'metrics' => ['projection' => ['tier' => PlanProjection::TIER, 'label' => 'fitness projection',
                'note' => 'Measured fitness carried forward over the plan\'s own load estimates: a description of where the plan leads if it happens as written, not a forecast.']],
            'filters' => ['unreadable' => $unreadable],
            'vocab' => PlanPayload::vocab() + ['event_kinds' => LifeEvents::KINDS],
            'caveats' => $caveats,
            'basis' => [
                'adherence' => PlanMatcher::ADHERENCE_NOTE,
                'weeks' => 'Rows are 7-day spans: the plan\'s own weeks inside the plan, then steps of seven days before and after it.',
            ],
        ];
    }

    /** The latest day <= $day that is a multiple of seven days from $anchor. */
    private static function alignBack(string $anchor, string $day): string
    {
        $diff = Dates::diff($anchor, $day);
        $back = (($diff % 7) + 7) % 7;

        return Dates::shift($day, -$back);
    }

    /**
     * @param  Collection<int, PlanWeek>  $weekRows
     * @return list<array{start: string, end: string, plan_week: ?PlanWeek}>
     */
    private static function spans($weekRows, string $start, string $end): array
    {
        $spans = [];
        $byStart = [];
        foreach ($weekRows as $w) {
            $byStart[$w->start_date->format('Y-m-d')] = $w;
        }
        $cursor = $start;
        while ($cursor <= $end && count($spans) < self::MAX_WEEKS) {
            $pw = $byStart[$cursor] ?? null;
            $last = $pw !== null ? $pw->end_date->format('Y-m-d') : Dates::shift($cursor, 6);
            // a plan week that starts inside this span cuts it short (plans may skip days)
            if ($pw === null) {
                foreach ($byStart as $s => $w) {
                    if ($s > $cursor && $s <= $last) {
                        $last = Dates::shift($s, -1);
                        break;
                    }
                }
            }
            $spans[] = ['start' => $cursor, 'end' => $last, 'plan_week' => $pw];
            $cursor = Dates::shift($last, 1);
        }

        return $spans;
    }

    /**
     * Every race from the window's start on (past ones with their result link, upcoming ones with
     * a prediction when the race has a predictable finish).
     *
     * @return list<array<string, mixed>>
     */
    private static function races(Context $ctx, string $start): array
    {
        $list = Race::query()->where('local_date', '>=', $start)->whereNotIn('status', ['cancelled'])
            ->orderBy('local_date')->orderBy('id')->get();
        if ($list->isEmpty()) {
            return [];
        }
        $effortRows = null;
        $coverage = null;
        $profile = null;
        $out = [];
        foreach ($list as $race) {
            $date = $race->local_date->format('Y-m-d');
            $reason = Predict::notPredictableReason(['format' => $race->format?->value, 'distance_km' => ($race->distance_m ?? 0) / 1000.0]);
            $prediction = null;
            if ($date >= $ctx->today && $reason === null) {
                $effortRows ??= RecordsPayload::effortRows();
                $coverage ??= RecordsPayload::coverage($ctx);
                $profile ??= $ctx->profiles()->on($ctx->today);
                $prediction = Predict::predict($effortRows, $ctx->today, ($race->distance_m ?? 0) / 1000.0,
                    (float) ($race->elevation_gain_m ?? 0), null, $profile, $coverage, RecordsPayload::DEFAULT_FORM_DAYS,
                    ['id' => $race->id, 'format' => $race->format?->value, 'distance_km' => ($race->distance_m ?? 0) / 1000.0]);
            }
            $out[] = [
                'id' => (int) $race->getKey(),
                'name' => $race->name,
                'date' => $date,
                'start_time' => $race->start_time === null ? null : substr((string) $race->start_time, 0, 5),
                'sport_type' => $race->sport_type,
                'priority' => $race->priority?->value,
                'status' => $race->status?->value,
                'format' => $race->format?->value,
                'distance_m' => $race->distance_m,
                'elevation_gain_m' => $race->elevation_gain_m,
                'goal_time_s' => $race->goal_time_s,
                'days_until' => Dates::diff($ctx->today, $date),
                'weeks_until' => round(Dates::diff($ctx->today, $date) / 7, 1),
                'is_past' => $date < $ctx->today,
                'activity_id' => $race->activity_id === null ? null : (int) $race->activity_id,
                'predictable' => $reason === null,
                'not_predictable_reason' => $reason,
                'prediction' => $prediction,
            ];
        }

        return $out;
    }

    /**
     * Contiguous runs of the plan's week kinds (the blocks), and the stretches outside the plan.
     *
     * @param  list<array<string, mixed>>  $weeks
     * @return list<array<string, mixed>>
     */
    private static function phases(array $weeks): array
    {
        $out = [];
        foreach ($weeks as $w) {
            $kind = $w['in_plan'] ? ($w['kind'] ?? 'unspecified') : 'outside_plan';
            $n = count($out);
            if ($n > 0 && $out[$n - 1]['kind'] === $kind) {
                $out[$n - 1]['weeks']++;
                $out[$n - 1]['end_date'] = $w['end_date'];
                $out[$n - 1]['last_index'] = $w['index'];
            } else {
                $out[] = ['kind' => $kind, 'weeks' => 1, 'start_date' => $w['start_date'], 'end_date' => $w['end_date'],
                    'first_index' => $w['index'], 'last_index' => $w['index']];
            }
        }

        return $out;
    }
}
