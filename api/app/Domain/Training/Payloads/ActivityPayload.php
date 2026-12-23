<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Strava\StravaId;
use App\Domain\Training\ActivityEdits;
use App\Domain\Training\Analytics\Figures;
use App\Domain\Training\Analytics\Load;
use App\Domain\Training\Analytics\Spike;
use App\Domain\Training\Analytics\Sports;
use App\Http\Controllers\Maps\BasemapController;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\ActivityTrack;
use App\Models\ActivityZoneTime;
use App\Models\BestEffort;
use App\Models\DailyLoad;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\SessionRpe;
use App\Models\WellnessCheckin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * One activity's screen: the session
 * row exactly as the feed shapes it (so tapping a card cannot change a number on it), every
 * computed metric with its basis, splits, laps, best efforts with their rank among all of this
 * user's efforts, zone time with the bounds valid on that date, whether chart streams exist
 * (the series are GET .../streams, StreamChart), the map track,
 * the session RPE, that day's journal (the entries dated that day, and the rows written that
 * day under an injury or an illness, which may have begun earlier) and check-in and load, the
 * spike rule for this session, and the neighbours' ids.
 *
 * Route-bound: the Activity arrives through the user scope, so another user's id is a 404 before
 * this runs. The only payload with absolute coordinates (route.track, streams.series.latlng).
 */
final class ActivityPayload
{
    /** What each load source means (Analytics\Load::compute promotes the first that exists). */
    public const LOAD_SOURCES = [
        'rtss' => 'running stress from normalised graded pace against threshold pace',
        'hrtss' => 'heart-rate stress from heart-rate reserve against threshold heart rate',
        'duration' => 'duration only, at a fixed rate per hour for the sport: no usable pace or heart rate',
        'srpe' => 'session RPE times minutes',
        'none' => 'no load could be computed',
    ];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, Activity $activity, array $query = []): array
    {
        $id = (int) $activity->getKey();
        $date = $activity->local_date->format('Y-m-d');
        $raw = SessionQuery::fetch(SessionQuery::base(track: true, rpe: true)
            ->where('activities.id', $id)
            ->select(SessionQuery::columns(track: true, rpe: true)))[0] ?? null;
        if ($raw === null) {
            abort(404);
        }
        $session = SessionQuery::shape($raw);
        $notApplicable = $session['not_applicable'];
        $metric = $activity->metrics;
        $zones = ZoneSets::load();

        return [
            'activity' => $session + [
                'strava_id' => StravaId::wire($activity->strava_id),
                'source' => $activity->source?->value,
                'garmin_activity_id' => $activity->garmin_activity_id === null ? null : (string) $activity->garmin_activity_id,
                'description' => $activity->description,
                'start_utc' => $activity->start_utc?->toIso8601String(),
                'timezone' => $activity->timezone,
                'device_name' => $activity->device_name,
                'avg_speed_mps' => in_array('distance', $notApplicable, true) ? null : $activity->avg_speed_mps,
                'max_speed_mps' => in_array('distance', $notApplicable, true) ? null : $activity->max_speed_mps,
                'avg_cadence' => $activity->avg_cadence,
                'cadence_steps_factor' => Sports::isFoot($activity->sport_type) ? 2 : null,
                'avg_watts' => $activity->avg_watts,
                'weighted_avg_watts' => $activity->weighted_avg_watts,
                'kilojoules' => $activity->kilojoules,
                'suffer_score' => $activity->suffer_score,
                'elev_high_m' => $session['elevation_gain_m'] === null ? null : $activity->elev_high_m,
                'elev_low_m' => $session['elevation_gain_m'] === null ? null : $activity->elev_low_m,
                'pr_count' => $activity->pr_count,
                'achievement_count' => $activity->achievement_count,
                'is_race' => in_array($activity->workout_type, [1, 11], true),
                'detail_synced' => $activity->detail_synced_at !== null,
                'streams_synced' => $activity->streams_synced_at !== null,
            ],
            'metrics' => self::metrics($raw, $metric, $session),
            'not_applicable' => $notApplicable,
            'derived' => $session['derived'],
            'splits' => self::splits($activity, $session),
            'laps' => self::laps($activity, $session),
            'best_efforts' => self::bestEfforts($activity),
            'zones' => self::zones($activity, $date, $zones),
            // the chart series are their own request (GET .../activities/{id}/streams): a long
            // stream file costs more to read than everything else here together
            'streams' => StreamChart::meta($activity),
            'route' => self::route($id, $activity),
            'rpe' => self::rpe($activity),
            'day' => self::day($date),
            'spike' => self::spike($activity, $date),
            'neighbours' => self::neighbours($activity),
            'edit' => ActivityEdits::view($activity),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function metrics(array $raw, ?ActivityMetric $m, array $session): array
    {
        $shaped = Figures::shape([
            'sport_type' => $raw['sport_type'], 'distance_m' => $raw['distance_m'], 'moving_time_s' => $raw['moving_time_s'],
            'total_elevation_gain_m' => $raw['total_elevation_gain_m'], 'elev_high_m' => $raw['elev_high_m'],
            'elev_low_m' => $raw['elev_low_m'], 'trainer' => $raw['trainer'], 'manual' => $raw['manual'],
            'span_m' => $raw['span_m'] ?? null,
            'gap_avg_speed_mps' => $m?->gap_avg_speed_mps, 'gap_distance_m' => $m?->gap_distance_m,
            'ngp_speed_mps' => $m?->ngp_speed_mps, 'efficiency_factor' => $m?->efficiency_factor,
            'decoupling_pct' => $m?->decoupling_pct, 'elevation_loss_m' => $m?->elevation_loss_m,
            'vam_m_per_h' => $m?->vam_m_per_h,
        ]);
        $ngp = $shaped['ngp_speed_mps'];
        $source = $m?->load_source?->value ?? 'none';
        $distance = (float) ($raw['distance_m'] ?? 0);
        $climb = $session['elevation_gain_m'];

        return [
            'available' => $m !== null,
            'gap_s_per_km' => $shaped['gap_s_per_km'],
            'gap_distance_m' => $shaped['gap_distance_m'],
            'ngp_s_per_km' => $ngp !== null && $ngp > 0 ? round(1000 / $ngp, 1) : null,
            'normalized_grade_pct' => in_array('gap', $shaped['not_applicable'], true) ? null : $m?->normalized_grade_pct,
            'decoupling_pct' => $shaped['decoupling_pct'],
            'efficiency_factor' => $shaped['efficiency_factor'],
            'intensity_factor' => $m?->intensity_factor,
            'load' => $m?->load,
            'load_source' => $source,
            'load_basis' => self::LOAD_SOURCES[$source] ?? null,
            'rtss' => $m?->rtss,
            'hrtss' => $m?->hrtss,
            'trimp' => $m?->trimp,
            'hr_reserve_avg_pct' => $m?->hr_reserve_avg_pct,
            'vam_m_per_h' => $shaped['vam_m_per_h'],
            'elevation_loss_m' => $shaped['elevation_loss_m'],
            'elevation_gain_computed_m' => $climb === null ? null : $m?->elevation_gain_computed_m,
            'elevation_per_km' => $climb !== null && $distance > 0 ? round($climb / ($distance / 1000), 1) : null,
            'formula_version' => $m?->formula_version,
            'computed_at' => $m?->computed_at?->toIso8601String(),
            'tiers' => ['load' => Load::METRIC_TIERS['load']],
            'basis' => [
                'efficiency_factor' => 'grade-adjusted speed (m/min) per heartbeat, from the stream',
                'decoupling_pct' => 'second half against first half, GAP speed per heartbeat; positive is drift',
                'gap' => 'grade adjusted pace: Minetti energy cost of the slope, 40 % of the downhill saving credited',
                'ngp' => 'a 4th-power mean of 30 s rolling GAP speed',
                'vam_m_per_h' => 'metres climbed per hour over samples of 3 % grade or steeper',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $session
     * @return list<array<string, mixed>>
     */
    private static function splits(Activity $activity, array $session): array
    {
        if ($activity->edited_distance_m !== null) {
            return []; // cut at the watch's kilometres, not the corrected ones (ActivityEdits)
        }
        $foot = Sports::isFoot($activity->sport_type);
        $climbMeasured = $session['elevation_gain_m'] !== null;

        return $activity->splits()->get()->map(fn ($s) => [
            'split_index' => $s->split_index,
            'distance_m' => $s->distance_m,
            'elapsed_time_s' => $s->elapsed_time_s,
            'moving_time_s' => $s->moving_time_s,
            'elevation_difference_m' => $climbMeasured ? $s->elevation_difference_m : null,
            'avg_speed_mps' => $s->avg_speed_mps,
            'pace_s_per_km' => $foot && $s->avg_speed_mps > 0 ? round(1000 / $s->avg_speed_mps, 1) : null,
            'gap_s_per_km' => $foot && $s->avg_gap_speed_mps > 0 ? round(1000 / $s->avg_gap_speed_mps, 1) : null,
            'avg_hr' => $s->avg_hr,
            'pace_zone' => $s->pace_zone,
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $session
     * @return list<array<string, mixed>>
     */
    private static function laps(Activity $activity, array $session): array
    {
        $foot = Sports::isFoot($activity->sport_type);
        // a corrected session's laps: the watch's distances rescaled, and no per-lap climb the
        // treadmill never recorded (ActivityEdits)
        $climbMeasured = $session['elevation_gain_m'] !== null && $activity->edited_elevation_gain_m === null;
        $laps = $activity->laps()->get();
        $k = ActivityEdits::lapFactor($activity, (float) $laps->sum('distance_m')) ?? 1.0;
        $scale = static fn (?float $v) => $v === null ? null : $v * $k;

        return $laps->map(fn ($l) => [
            'lap_index' => $l->lap_index,
            'name' => $l->name,
            'distance_m' => $scale($l->distance_m),
            'elapsed_time_s' => $l->elapsed_time_s,
            'moving_time_s' => $l->moving_time_s,
            'avg_speed_mps' => $scale($l->avg_speed_mps),
            'max_speed_mps' => $scale($l->max_speed_mps),
            'pace_s_per_km' => $foot && $l->avg_speed_mps > 0 ? round(1000 / ($l->avg_speed_mps * $k), 1) : null,
            'avg_hr' => $l->avg_hr,
            'max_hr' => $l->max_hr,
            'avg_cadence' => $l->avg_cadence,
            'avg_watts' => $l->avg_watts,
            'elevation_gain_m' => $climbMeasured ? $l->elevation_gain_m : null,
            'start_index' => $l->start_index,
            'end_index' => $l->end_index,
            'pace_zone' => $l->pace_zone,
        ])->values()->all();
    }

    /**
     * Best efforts with Strava's PR rank at the time (`pr_rank`) and their rank today among
     * every effort of that name on file (`rank`, 1 = the current best; `of` efforts in all).
     *
     * @return list<array<string, mixed>>
     */
    private static function bestEfforts(Activity $activity): array
    {
        $efforts = $activity->edited_distance_m !== null ? collect() : $activity->bestEfforts()->get();
        if ($efforts->isEmpty()) {
            return [];
        }
        $names = $efforts->pluck('name')->unique()->values()->all();
        $all = [];
        foreach (self::liveEfforts()->whereIn('best_efforts.name', $names)
            ->toBase()->get(['best_efforts.name', 'best_efforts.elapsed_time_s']) as $e) {
            $all[$e->name][] = (int) $e->elapsed_time_s;
        }

        $out = $efforts->map(function ($e) use ($all) {
            $times = $all[$e->name] ?? [];
            $t = (int) $e->elapsed_time_s;
            $faster = count(array_filter($times, static fn (int $x) => $x < $t));

            return [
                'name' => $e->name,
                'distance_m' => $e->distance_m,
                'elapsed_time_s' => $e->elapsed_time_s,
                'moving_time_s' => $e->moving_time_s,
                'pace_s_per_km' => $e->distance_m > 0 && $t > 0 ? round($t / ($e->distance_m / 1000), 1) : null,
                'pr_rank' => $e->pr_rank,
                'rank' => $t > 0 ? $faster + 1 : null,
                'of' => count($times),
                'is_best' => $t > 0 && $faster === 0,
                'start_index' => $e->start_index,
                'end_index' => $e->end_index,
            ];
        })->all();
        usort($out, static fn ($a, $b) => ($a['distance_m'] ?? 0) <=> ($b['distance_m'] ?? 0));

        return $out;
    }

    /** Best efforts of live activities (the scope applies to best_efforts; the join adds liveness). */
    public static function liveEfforts(): Builder
    {
        return BestEffort::query()->join('activities as ea', function (JoinClause $j): void {
            $j->on('ea.id', '=', 'best_efforts.activity_id')->on('ea.user_id', '=', 'best_efforts.user_id');
        })->whereNull('ea.deleted_at')->whereNull('ea.edited_distance_m') // cut at a watch's wrong kilometres
            ->where('best_efforts.elapsed_time_s', '>', 0);
    }

    /** @return array<string, mixed> */
    private static function zones(Activity $activity, string $date, ZoneSets $sets): array
    {
        $rows = ActivityZoneTime::query()->where('activity_id', $activity->getKey())
            ->orderBy('model')->orderBy('zone_index')->get();
        $byModel = [];
        foreach ($rows as $r) {
            $byModel[$r->model->value][] = $r;
        }
        $foot = Sports::isFoot($activity->sport_type);
        $paceApplies = Sports::isRun($activity->sport_type) && ($activity->distance_m ?? 0) >= 500;
        // the derive writes pace-zone time under exactly one of gap / pace (the profile's use_gap)
        $paceModel = isset($byModel['pace']) ? 'pace' : (isset($byModel['gap']) ? 'gap'
            : ($sets->basis('gap', $date)['use_gap'] === false ? 'pace' : 'gap'));

        $out = [];
        foreach (['hr' => 'hr', 'pace' => $paceModel] as $slot => $model) {
            if ($slot === 'pace' && ! $paceApplies) {
                $out[$slot] = ['model' => $model, 'applies' => false, 'available' => false,
                    'reason' => $foot ? 'too_short_or_not_a_run' : 'not_on_foot', 'valid_from' => null,
                    'counts' => 'moving', 'total_s' => null, 'zones' => []];

                continue;
            }
            $set = $sets->on($model, $date);
            $have = $byModel[$model] ?? [];
            $total = array_sum(array_map(static fn ($r) => (float) $r->seconds, $have));
            $seconds = [];
            foreach ($have as $r) {
                $seconds[$r->zone_index] = (float) $r->seconds;
            }
            $zonesOut = [];
            foreach ($set['zones'] as $z) {
                $s = $seconds[$z['zone_index']] ?? ($have === [] ? null : 0.0);
                $zonesOut[] = $z + ['seconds' => $s, 'share_pct' => $s !== null && $total > 0 ? round($s / $total * 100, 1) : null];
            }
            $reason = null;
            if ($have === []) {
                $reason = match (true) {
                    $set['zones'] === [] => 'no_zones_configured',
                    $activity->derived_at === null => 'derive_pending',
                    $activity->streams_synced_at === null => 'no_stream',
                    default => $slot === 'hr' ? 'no_heart_rate' : 'no_pace_signal',
                };
            }
            $out[$slot] = [
                'model' => $model,
                'applies' => true,
                'available' => $have !== [],
                'reason' => $reason,
                'valid_from' => $set['valid_from'],
                'counts' => $slot === 'hr' ? 'elapsed' : 'moving',
                'total_s' => $have === [] ? null : round($total, 1),
                'zones' => $zonesOut,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function route(int $id, Activity $activity): array
    {
        $track = ActivityTrack::query()->where('activity_id', $id)->first();
        // basemap: whether this install has a map archive to draw the route on (config/maps.php);
        // without one the screen draws the route on a plain ground and asks for no tiles
        $basemap = BasemapController::path('basemap') !== null;
        $out = ['track' => null, 'bounds' => null, 'points' => 0, 'source' => null, 'reason' => null, 'basemap' => $basemap];
        if ($track === null) {
            return ['reason' => 'derive_pending'] + $out;
        }
        $points = $track->getAttribute('track');
        if (! is_array($points) || $points === []) {
            return ['reason' => $activity->summary_polyline ? 'no_track' : 'no_gps'] + $out;
        }

        return [
            'track' => $points,
            'bounds' => $track->getAttribute('bounds'),
            'points' => $track->points ?? count($points),
            'source' => $track->source?->value,
            'reason' => null,
            'basemap' => $basemap,
        ];
    }

    /** @return array<string, mixed> */
    private static function rpe(Activity $activity): array
    {
        $own = SessionRpe::query()->where('activity_id', $activity->getKey())->first();
        $value = $own?->rpe;
        $source = $value !== null ? 'session' : ($activity->perceived_exertion !== null ? 'device' : null);
        $rpe = $value ?? $activity->perceived_exertion;
        $minutes = $activity->moving_time_s ? $activity->moving_time_s / 60 : null;

        return [
            'value' => $rpe,
            'source' => $source,
            'scale' => 'cr10',
            'note' => $own?->note,
            'srpe_load' => $rpe !== null && $minutes !== null ? round($rpe * $minutes, 1) : null,
            'rated' => $rpe !== null,
            'strava_value' => $activity->perceived_exertion,
        ];
    }

    /** @return array<string, mixed> */
    private static function day(string $date): array
    {
        $load = DailyLoad::query()->where('local_date', $date)->first();
        $checkin = WellnessCheckin::query()->where('local_date', $date)->first();

        return [
            'date' => $date,
            'journal' => JournalEntry::query()->where('local_date', $date)->orderBy('id')->get()->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->type?->value, 'area' => $e->area, 'label' => $e->label,
                'severity' => $e->severity, 'note' => $e->note, 'value' => $e->value,
                'resolved' => $e->resolved, 'resolved_on' => $e->resolved_on?->format('Y-m-d'),
            ])->values()->all(),
            // what was written for that day under an injury or an illness, each row with what names its record
            'followups' => JournalFollowup::query()->where('local_date', $date)->with('journalEntry')->orderBy('id')->get()->map(fn ($f) => [
                'id' => $f->id, 'entry_id' => $f->journal_entry_id, 'type' => $f->journalEntry?->type?->value,
                'area' => $f->journalEntry?->area, 'side' => $f->journalEntry?->side?->value, 'label' => $f->journalEntry?->label,
                'kind' => $f->kind->value, 'rating' => $f->rating, 'training' => $f->training?->value,
                'symptoms' => array_values((array) ($f->symptoms ?? [])), 'note' => $f->note,
            ])->values()->all(),
            'checkin' => $checkin === null ? null : [
                'sleep_s' => $checkin->sleep_s, 'sleep_quality' => $checkin->sleep_quality, 'fatigue' => $checkin->fatigue,
                'soreness' => $checkin->soreness, 'stress' => $checkin->stress, 'mood' => $checkin->mood,
                'motivation' => $checkin->motivation, 'resting_hr' => $checkin->resting_hr,
                'hrv_rmssd_ms' => $checkin->hrv_rmssd_ms, 'weight_kg' => $checkin->weight_kg, 'note' => $checkin->note,
            ],
            'load' => $load === null ? null : [
                'load' => $load->load, 'activity_count' => $load->activity_count, 'unloaded_count' => $load->unloaded_count,
                'partial' => $load->unloaded_count > 0, 'ctl' => $load->ctl, 'atl' => $load->atl, 'tsb' => $load->tsb,
                'acwr' => $load->acwr,
            ],
        ];
    }

    /**
     * This session against the biggest of the 30 days before it (the one load rule with strong
     * evidence; distance studied, time and descent descriptions). Null off foot.
     *
     * @return array<string, mixed>|null
     */
    private static function spike(Activity $activity, string $date): ?array
    {
        if (! Sports::isFoot($activity->sport_type)) {
            return null;
        }
        $rows = SessionQuery::fetch(SessionQuery::base()
            ->whereIn('activities.sport_type', Sports::FOOT)
            ->where('activities.local_date', '>=', Dates::shift($date, -Spike::LOOKBACK_DAYS))
            ->where('activities.local_date', '<=', $date)
            ->select(SessionQuery::columns())
            ->orderBy('activities.start_utc'));
        $result = LoadPayload::compactSpikes(Spike::sessionSpikes($rows, $date, $date));
        $mine = null;
        foreach ($result['sessions'] as $s) {
            if ((int) $s['id'] === (int) $activity->getKey()) {
                $mine = $s;
            }
        }

        return [
            'lookback_days' => Spike::LOOKBACK_DAYS,
            'distance' => $mine['distance'] ?? null,
            'time' => $mine['time'] ?? null,
            'descent' => $mine['descent'] ?? null,
            'measures' => $result['measures'],
            'bands' => $result['bands'],
            'source' => $result['source'],
        ];
    }

    /** @return array{prev_id: ?int, next_id: ?int} */
    private static function neighbours(Activity $activity): array
    {
        $at = $activity->start_utc;
        $id = (int) $activity->getKey();
        $prev = Activity::query()->where(fn ($w) => $w->where('start_utc', '<', $at)
            ->orWhere(fn ($x) => $x->where('start_utc', $at)->where('id', '<', $id)))
            ->orderByDesc('start_utc')->orderByDesc('id')->value('id');
        $next = Activity::query()->where(fn ($w) => $w->where('start_utc', '>', $at)
            ->orWhere(fn ($x) => $x->where('start_utc', $at)->where('id', '>', $id)))
            ->orderBy('start_utc')->orderBy('id')->value('id');

        return ['prev_id' => $prev === null ? null : (int) $prev, 'next_id' => $next === null ? null : (int) $next];
    }
}
