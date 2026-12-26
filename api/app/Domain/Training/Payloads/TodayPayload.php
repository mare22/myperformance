<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\PlanMatcher;
use App\Domain\Plans\Workout;
use App\Domain\Training\Analytics\Load;
use App\Models\Activity;
use App\Models\DailyLoad;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\SessionRpe;
use App\Models\TrainingPlan;
use App\Models\WellnessCheckin;

/**
 * The Today screen: the last activity (with the feed
 * card's zone shares and medals), this week against the same days of last week (every sport, with
 * the sessions by sport; and the runs alone in `week_runs`, so kilometres never add a ride to a
 * run), the morning recovery against the user's own baseline, fitness / fatigue / form
 * now as positions with their evidence tiers and band edges, the spike rule over the last seven
 * days, the week strip with the planned sessions and the plan screen's own statuses when a plan
 * covers the week, and what is waiting
 * for the user's input (the last check-in, unrated sessions).
 *
 * Form is as of the last day the curves cover (`form.as_of`, and `freshness` says when that is
 * not today); TSB is yesterday's CTL minus ATL by definition.
 */
final class TodayPayload
{
    public const TREND_DAYS = 42;

    public const SPIKE_DAYS = 7;

    public const RPE_DAYS = 14;

    /** Sessions shorter than this are not asked for a rating. */
    public const RPE_MIN_MOVING_S = 300;

    /** @return array<string, mixed> */
    public static function build(Context $ctx): array
    {
        $weekStart = $ctx->weekStartOf($ctx->today);
        $weekEnd = Dates::shift($weekStart, 6);
        $all = Filters::read([], $ctx, defaultSport: 'all', defaultRange: 'this-week');
        $runs = Filters::read([], $ctx, defaultSport: 'runs', defaultRange: 'this-week');

        $fresh = Freshness::build($ctx);

        return [
            'today' => $ctx->today,
            'timezone' => $ctx->timezone,
            'week_start' => $ctx->weekStart,
            'freshness' => $fresh,
            'last_activity' => self::lastActivity(),
            'week' => Volume::weekCards($ctx, $all),
            'week_runs' => Volume::weekCards($ctx, $runs),
            'recovery' => LoadPayload::recovery($ctx),
            'form' => self::form($ctx),
            ...Load::evidence(),
            'spikes' => LoadPayload::spikes($ctx, Dates::shift($ctx->today, -(self::SPIKE_DAYS - 1))),
            'week_strip' => self::weekStrip($ctx, $weekStart, $weekEnd, $fresh),
            'checkin' => self::checkin($ctx),
            'rpe' => self::rpe($ctx),
            'next_race' => LoadPayload::targetRace($ctx),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function lastActivity(): ?array
    {
        $row = SessionQuery::fetch(SessionQuery::base(track: true, rpe: true)
            ->select(SessionQuery::columns(track: true, shapes: true, rpe: true))
            ->orderByDesc('activities.start_utc')->orderByDesc('activities.id')->limit(1))[0] ?? null;

        return $row === null ? null : ActivitiesPayload::withCardExtras([SessionQuery::shape($row, true)])[0];
    }

    /** @return array<string, mixed> */
    private static function form(Context $ctx): array
    {
        $trend = DailyLoad::query()->where('local_date', '<=', $ctx->today)
            ->where('local_date', '>=', Dates::shift($ctx->today, -(self::TREND_DAYS - 1)))
            ->orderBy('local_date')->get();
        $latest = DailyLoad::query()->where('local_date', '<=', $ctx->today)->orderByDesc('local_date')->first();
        $first = DailyLoad::query()->min('local_date');
        $history = $first === null || $latest === null ? 0 : Dates::span(substr((string) $first, 0, 10), $latest->local_date->format('Y-m-d'));
        $rows = $trend->map(fn (DailyLoad $d) => [
            'local_date' => $d->local_date->format('Y-m-d'), 'load' => $d->load, 'partial' => $d->unloaded_count > 0,
            'ctl' => $d->ctl, 'atl' => $d->atl, 'tsb' => $d->tsb,
        ])->values()->all();

        if ($latest === null) {
            return ['available' => false, 'reason' => 'no daily load on file yet', 'as_of' => null, 'trend' => [],
                'days_of_history' => 0];
        }
        $tsb = $latest->tsb;

        return [
            'available' => true,
            'reason' => null,
            'as_of' => $latest->local_date->format('Y-m-d'),
            'load' => $latest->load,
            'ctl' => $latest->ctl,
            'atl' => $latest->atl,
            'tsb' => $tsb,
            'acwr' => $latest->acwr,
            'ramp_pct' => $latest->ramp_pct,
            'monotony' => $latest->monotony,
            'strain' => $latest->strain,
            'tsb_band' => Load::tsbBand($tsb),
            'tsb_position' => Load::tsbPosition($tsb),
            'acwr_position' => Load::acwrVerdict($latest->acwr),
            'monotony_description' => Load::monotonyVerdict($latest->monotony),
            'ctl_change_7d' => Load::ctlChange($rows, 7),
            'ctl_change_28d' => Load::ctlChange($rows, 28),
            'days_of_history' => $history,
            'ctl_settled' => $history >= Load::CTL_DAYS,
            'acwr_settled' => $history >= 50,
            'trend' => $rows,
        ];
    }

    /**
     * The week with today in it. The plan is the one the plan screen shows (PlanPayload::choose)
     * when it reaches this week. Planned sessions carry the plan screen's own statuses: the whole
     * plan is matched once with PlanMatcher::matchBlock (as PlanPayload does), so a session
     * skipped or moved by hand, one done a day later by flex, or one whose flex window is still
     * open never reads as missed here while the plan says otherwise; and `unknown` (nothing
     * synced since its day) keeps an unsynced watch from reading as missed.
     *
     * @param  array{last_activity_date: ?string, stale: bool}  $fresh
     * @return array<string, mixed>
     */
    private static function weekStrip(Context $ctx, string $start, string $end, array $fresh): array
    {
        $activities = Activity::query()->where('local_date', '>=', $start)->where('local_date', '<=', $end)
            ->orderBy('start_utc')
            ->get(['id', 'local_date', 'sport_type', 'name', 'distance_m', 'moving_time_s', 'workout_type']);
        $loads = [];
        foreach (SessionQuery::fetch(SessionQuery::base()->where('activities.local_date', '>=', $start)
            ->where('activities.local_date', '<=', $end)->select(['activities.id', 'm.load'])) as $r) {
            $loads[(int) $r['id']] = $r['load'];
        }

        // the plan the plan screen shows (PlanPayload::choose), when it reaches this week: two plans
        // meeting mid-week never put one plan's dots on Today and the other's on Plan
        $plan = PlanPayload::choose($ctx, TrainingPlan::query()->orderBy('start_date')->orderBy('id')->get(), null);
        if ($plan !== null && ($plan->start_date->format('Y-m-d') > $end || $plan->end_date->format('Y-m-d') < $start)) {
            $plan = null;
        }
        /** @var list<array<string, mixed>> $rows matched session rows (PlanMatcher::row + match) */
        $rows = [];
        $matched = false;
        $week = null;
        if ($plan !== null) {
            $models = PlanSession::query()->where('training_plan_id', $plan->id)
                ->orderBy('local_date')->orderBy('seq')->orderBy('id')->get();
            $rows = $models->map(fn (PlanSession $s) => PlanMatcher::row($s))->all();
            $weekRows = PlanWeek::query()->where('training_plan_id', $plan->id)->orderBy('week_index')->get();
            // matched only where the plan screen matches (a plan with weeks), over the same window
            if ($rows !== [] && $weekRows->isNotEmpty()) {
                PlanMatcher::matchBlock($rows, $weekRows->first()->start_date->format('Y-m-d'),
                    $weekRows->last()->end_date->format('Y-m-d'), $ctx->today, $fresh);
                $matched = true;
            }
            $week = $weekRows->first(fn (PlanWeek $w) => $w->start_date->format('Y-m-d') <= $ctx->today && $ctx->today <= $w->end_date->format('Y-m-d'))
                ?? $weekRows->first(fn (PlanWeek $w) => $w->start_date->format('Y-m-d') <= $end && $w->end_date->format('Y-m-d') >= $start);
        }
        // which session each activity counted for (null: outside the plan)
        $tookBy = [];
        foreach ($rows as $r) {
            foreach ($r['links'] ?? [] as $l) {
                $tookBy[(int) $l['activity_id']] = (int) $r['id'];
            }
        }

        $days = [];
        foreach (Dates::range($start, $end) as $day) {
            $acts = $activities->filter(fn ($a) => $a->local_date->format('Y-m-d') === $day)->values();
            $planned = array_values(array_filter($rows, fn ($r) => $r['date'] <= $day && $day <= ($r['date_end'] ?? $r['date'])));
            $movedOut = array_values(array_filter($rows, fn ($r) => ($r['planned_date'] ?? null) === $day && $r['date'] !== $day));
            $days[] = [
                'date' => $day,
                'is_today' => $day === $ctx->today,
                'is_future' => $day > $ctx->today,
                'activities' => $acts->map(fn ($a) => [
                    'id' => $a->id, 'sport_type' => $a->sport_type, 'name' => $a->name,
                    'distance_m' => $a->distance_m, 'moving_time_s' => $a->moving_time_s,
                    'load' => $loads[$a->id] ?? null, 'workout_type' => $a->workout_type,
                    'session_id' => $tookBy[$a->id] ?? null,
                ])->all(),
                'planned' => array_map(fn (array $r) => self::stripSession($r), $planned),
                'statuses' => array_map(fn (array $r) => $r['status'] ?? null, $planned),
                'moved_out' => array_map(fn (array $r) => [
                    'id' => (int) $r['id'], 'sport_type' => $r['sport_type'], 'title' => $r['model']->title,
                    'name' => Workout::read($r['model']->prescription_md, $r['model']->title)['name'],
                    'planned_date' => $day, 'to_date' => $r['date'], 'status' => $r['status'] ?? null,
                ], $movedOut),
            ];
        }

        return [
            'start' => $start,
            'end' => $end,
            'days' => $days,
            'plan' => $plan === null ? null : [
                'id' => $plan->id,
                'title' => $plan->title,
                'status' => $plan->statusOn($ctx->today)->value,
                'start_date' => $plan->start_date->format('Y-m-d'),
                'end_date' => $plan->end_date->format('Y-m-d'),
                'week' => $week === null ? null : [
                    'week_index' => $week->week_index, 'kind' => $week->kind?->value, 'heading' => $week->heading,
                    'purpose' => $week->purpose, 'load_target_min' => $week->load_target_min,
                    'load_target_max' => $week->load_target_max,
                    'start_date' => $week->start_date->format('Y-m-d'), 'end_date' => $week->end_date->format('Y-m-d'),
                ],
            ],
            'matched' => $matched,
            'matching' => $matched
                ? 'PlanMatcher over the whole plan, as the plan screen matches it: each planned session\'s status '
                    .'(done, moved, skipped, missed, pending, unknown; honoured or deviation on a rest day), its day_offset '
                    .'and the activities it took (activities[].session_id; null = outside the plan). Counts and ratios are the plan screen\'s.'
                : 'not matched: no plan with weeks covers this week; planned sessions and activities are listed side by side',
        ];
    }

    /**
     * One planned session of the strip, with the plan screen's status.
     *
     * @param  array<string, mixed>  $r  a PlanMatcher row (matched or not)
     * @return array<string, mixed>
     */
    private static function stripSession(array $r): array
    {
        /** @var PlanSession $s */
        $s = $r['model'];

        return [
            'id' => $s->id,
            'sport_type' => $s->sport_type,
            'is_rest' => $s->is_rest,
            'title' => $s->title,
            'name' => Workout::read($s->prescription_md, $s->title)['name'],
            'dose_text' => $s->dose_text,
            'distance_min_m' => $s->distance_min_m,
            'distance_max_m' => $s->distance_max_m,
            'duration_min_s' => $s->duration_min_s,
            'duration_max_s' => $s->duration_max_s,
            'is_ceiling' => $s->is_ceiling,
            'load_planned' => $s->load_planned,
            'is_key' => $s->is_key,
            'start_date' => $s->local_date->format('Y-m-d'),
            'end_date' => $s->end_date?->format('Y-m-d'),
            'linked_activity_id' => $s->activity_id,
            // the plan screen's (null when this week is not matched)
            'status' => $r['status'] ?? null,
            'open' => (bool) ($r['open'] ?? false),
            'window_closes' => $r['window_closes'] ?? null,
            'day_offset' => (int) ($r['day_offset'] ?? 0),
            'planned_date' => $r['planned_date'] ?? null,
            'moved_by_hand_days' => $r['moved_by_hand_days'] ?? null,
            'skip_reason' => $r['skip_reason'] ?? null,
            'activity_ids' => array_values(array_map(fn ($l) => (int) $l['activity_id'], $r['links'] ?? [])),
        ];
    }

    /** @return array<string, mixed> */
    private static function checkin(Context $ctx): array
    {
        $last = WellnessCheckin::query()->where('local_date', '<=', $ctx->today)->orderByDesc('local_date')->first();
        $count = static fn (int $days) => WellnessCheckin::query()
            ->where('local_date', '>', Dates::shift($ctx->today, -$days))->where('local_date', '<=', $ctx->today)->count();

        return [
            'today' => $last !== null && $last->local_date->format('Y-m-d') === $ctx->today,
            'last' => $last === null ? null : [
                'date' => $last->local_date->format('Y-m-d'),
                'days_ago' => Dates::diff($last->local_date->format('Y-m-d'), $ctx->today),
                'sleep_s' => $last->sleep_s, 'sleep_quality' => $last->sleep_quality, 'fatigue' => $last->fatigue,
                'soreness' => $last->soreness, 'stress' => $last->stress, 'mood' => $last->mood,
                'motivation' => $last->motivation, 'resting_hr' => $last->resting_hr, 'hrv_rmssd_ms' => $last->hrv_rmssd_ms,
                'weight_kg' => $last->weight_kg,
            ],
            'last_7_days' => $count(7),
            'last_28_days' => $count(28),
            'scale' => 'Likert 1-5, 5 always good (soreness included)',
        ];
    }

    /** @return array<string, mixed> */
    private static function rpe(Context $ctx): array
    {
        $since = Dates::shift($ctx->today, -(self::RPE_DAYS - 1));
        $rated = SessionRpe::query()->whereNotNull('rpe')->pluck('activity_id')->map(fn ($id) => (int) $id)->flip();
        $sessions = Activity::query()->where('local_date', '>=', $since)->where('local_date', '<=', $ctx->today)
            ->where('moving_time_s', '>', self::RPE_MIN_MOVING_S)
            ->orderByDesc('start_utc')->get(['id', 'local_date', 'name', 'sport_type', 'moving_time_s', 'perceived_exertion']);
        $unrated = $sessions->filter(fn ($a) => ! $rated->has($a->id) && $a->perceived_exertion === null)->values();

        return [
            'since' => $since,
            'days' => self::RPE_DAYS,
            'sessions' => $sessions->count(),
            'rated' => $sessions->count() - $unrated->count(),
            'unrated' => $unrated->count(),
            'unrated_sessions' => $unrated->take(10)->map(fn ($a) => [
                'id' => $a->id, 'local_date' => $a->local_date->format('Y-m-d'), 'name' => $a->name,
                'sport_type' => $a->sport_type, 'moving_time_s' => $a->moving_time_s,
            ])->all(),
            'basis' => 'sessions over '.(self::RPE_MIN_MOVING_S / 60).' minutes in the last '.self::RPE_DAYS
                .' days; rated means a session RPE on file or Strava\'s perceived exertion',
        ];
    }
}
