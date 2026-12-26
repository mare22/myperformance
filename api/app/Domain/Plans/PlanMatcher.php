<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Training\Analytics\Sports;
use App\Domain\Training\Payloads\Dates;
use App\Domain\Training\Payloads\SessionQuery;
use App\Models\PlanSession;

/**
 * Plan against actual:
 * which activities satisfied which planned session, each
 * session's status, and the per-session ratio with its basis and direction. Never an adherence
 * percentage: counts and ratios answer different questions and stay apart.
 *
 * The cascade, each step seeing only what the one before left:
 *   0. the plan's explicit link (a `strava:<id>` tag, or a link made by hand) wins outright;
 *      a skip short-circuits;
 *   1. same day, compatible sport - the ordinary case;
 *   2. a session that is the only one of its sport that day absorbs every remaining activity of
 *      that sport on that day, summed (warm-up, intervals and cool-down as three files);
 *   3. only then +/- flex days, onto days the plan does not speak for with that sport: `moved`,
 *      with the offset, never silently `done`.
 * Size never gates a link: 14.01 km against a prescribed 13 km is "14.01 of 13 planned".
 *
 * Status: `skipped` (a reason on file), `done` / `moved` (linked; moved when on another day than
 * planned - by flex, or because the athlete moved it by hand), rest days `pending` / `honoured` /
 * `deviation`, else `pending` while the flex window is open, `unknown` when no activity has
 * synced since the session's day (or the data is stale: an unsynced watch is not a missed
 * session), and `missed` only after that.
 *
 * Pure apart from reading the window's activities (through the user scope).
 */
final class PlanMatcher
{
    /** How far past an edge a measured dose may land before a row says so (GPS noise). */
    public const RANGE_TOLERANCE = 0.02;

    /** Training statuses a session can have, and the rest-day ones. */
    public const STATUSES = ['pending', 'done', 'moved', 'skipped', 'missed', 'unknown', 'honoured', 'deviation'];

    /** Why there is no single adherence figure anywhere (for an agent; the screen has its own words). */
    public const ADHERENCE_NOTE = 'Counts and ratios answer different questions and are reported apart. Every ratio is '
        .'actual / planned, unbounded, with its direction named; a ceiling row can never read under. Planned load is the '
        .'plan author\'s forward estimate and actual load comes from the streams, so the two are not the same instrument - '
        .'estimator_mismatch says when a ratio crosses them. There is deliberately no single adherence score.';

    /**
     * A planned session as the matcher reads it.
     *
     * @return array<string, mixed>
     */
    public static function row(PlanSession $s): array
    {
        $date = $s->local_date->format('Y-m-d');

        return [
            'id' => (int) $s->getKey(),
            'date' => $date,
            'date_end' => $s->end_date?->format('Y-m-d'),
            'seq' => (int) $s->seq,
            'plan_week_id' => (int) $s->plan_week_id,
            'sport_type' => (string) $s->sport_type,
            'is_rest' => (bool) $s->is_rest,
            'is_key' => (bool) $s->is_key,
            'is_ceiling' => (bool) $s->is_ceiling,
            'flex_days' => $s->effectiveFlexDays(),
            'explicit_activity_id' => $s->activity_id === null ? null : (int) $s->activity_id,
            'skip_reason' => $s->skip_reason?->value,
            'distance_min_m' => $s->distance_min_m,
            'distance_max_m' => $s->distance_max_m,
            'duration_min_s' => $s->duration_min_s,
            'duration_max_s' => $s->duration_max_s,
            'load_planned' => $s->load_planned,
            'load_estimated' => (bool) $s->load_estimated,
            'planned_date' => $s->planned_date?->format('Y-m-d'),
            'model' => $s,
        ];
    }

    /** Which actual sport_type values may satisfy a planned one (`Run` through the runs alias; Rest none). */
    public static function compatible(string $planned): array
    {
        if ($planned === PlanSession::REST) {
            return [];
        }

        return $planned === 'Run' ? Sports::RUNS : [$planned];
    }

    /** @return list<string> every day a session covers */
    public static function days(array $s): array
    {
        return Dates::range($s['date'], $s['date_end'] ?? $s['date']);
    }

    /**
     * The activities in a window as the plan compares them, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function activities(string $from, string $to): array
    {
        $rows = SessionQuery::fetch(SessionQuery::base()
            ->where('activities.local_date', '>=', $from)->where('activities.local_date', '<=', $to)
            ->select(['activities.id', 'activities.name', 'activities.sport_type', 'activities.local_date',
                'activities.distance_m', 'activities.moving_time_s', 'activities.elevation_gain_m', 'activities.start_utc',
                'm.load', 'm.load_source'])
            ->orderBy('activities.start_utc')->orderBy('activities.id'));

        return array_map(static fn (array $r) => [
            'activity_id' => (int) $r['id'],
            'name' => $r['name'],
            'sport_type' => (string) $r['sport_type'],
            'local_date' => $r['local_date'],
            // Strava stores 0.0 for a distance or a climb it did not measure: absent, not zero
            'distance_m' => $r['distance_m'] === null || (float) $r['distance_m'] == 0.0 ? null : (float) $r['distance_m'],
            'moving_time_s' => $r['moving_time_s'] === null ? null : (int) $r['moving_time_s'],
            'elevation_gain_m' => $r['elevation_gain_m'] === null ? null : (float) $r['elevation_gain_m'],
            'load' => $r['load'] === null ? null : round((float) $r['load'], 1),
            'load_source' => $r['load_source'],
        ], $rows);
    }

    /**
     * Match a whole block at once, as every surface must (a session's flex window may reach into
     * the next week, an explicit link may point anywhere in the plan): the activities from the
     * first day less the longest flex window to the last day plus it. PlanPayload and the week
     * strip on Today (TodayPayload) both read their statuses from here, so the two never disagree.
     *
     * @param  list<array<string, mixed>>  $sessions  rows from row(), changed in place
     * @param  array{last_activity_date: ?string, stale: bool}  $fresh
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the window's activities, and the unplanned ones
     */
    public static function matchBlock(array &$sessions, string $first, string $last, string $today, array $fresh): array
    {
        $flexMax = max([0, ...array_map(fn ($s) => $s['flex_days'], $sessions)]);
        $rows = self::activities(Dates::shift($first, -$flexMax), Dates::shift($last, $flexMax));
        $unplanned = self::match($sessions, $rows, $today, $fresh);

        return [$rows, $unplanned];
    }

    /**
     * Sessions first planned inside [start, end] that now stand on a day outside it (moved by
     * hand into another week): the week they left keeps a trace of them.
     *
     * @param  list<array<string, mixed>>  $sessions  matched rows
     * @param  callable(string): ?int  $weekOf  the plan week index a date falls in
     * @return list<array{id: int, sport_type: string, title: ?string, planned_date: string, to_date: string, to_week_index: ?int, status: ?string}>
     */
    public static function movedOut(array $sessions, string $start, string $end, callable $weekOf): array
    {
        $out = [];
        foreach ($sessions as $s) {
            $from = $s['planned_date'] ?? null;
            if ($from === null || $from < $start || $from > $end || ($s['date'] >= $start && $s['date'] <= $end)) {
                continue;
            }
            $out[] = [
                'id' => (int) $s['id'],
                'sport_type' => (string) $s['sport_type'],
                'title' => $s['model']->title ?? null,
                'planned_date' => $from,
                'to_date' => $s['date'],
                'to_week_index' => $weekOf($s['date']),
                'status' => $s['status'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Link, resolve and compare every session; returns the activities no session took.
     *
     * @param  list<array<string, mixed>>  $sessions  rows from row(), changed in place
     * @param  list<array<string, mixed>>  $rows  activities() over the window
     * @param  array{last_activity_date: ?string, stale: bool}  $fresh
     * @return list<array<string, mixed>> unplanned activities
     */
    public static function match(array &$sessions, array $rows, string $today, array $fresh): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r['activity_id']] = $r;
        }
        $claimed = [];

        // which (day, sport) pairs the plan speaks for: step 3 must not steal Thursday's run for Wednesday
        $spokenFor = [];
        foreach ($sessions as $s) {
            foreach (self::days($s) as $day) {
                foreach (self::compatible($s['sport_type']) as $sport) {
                    $spokenFor["{$day}|{$sport}"] = true;
                }
            }
        }
        foreach ($sessions as &$s) {
            $s['links'] = [];
        }
        unset($s);

        // 0 - explicit
        foreach ($sessions as &$s) {
            $want = $s['explicit_activity_id'];
            if ($want !== null && isset($byId[$want]) && ! isset($claimed[$want])) {
                $claimed[$want] = true;
                $s['links'][] = ['activity_id' => $want, 'source' => 'explicit', 'method' => 'explicit', 'day_offset' => 0];
            }
        }
        unset($s);

        $candidates = static function (string $day, array $sports) use ($rows, &$claimed): array {
            return array_values(array_filter($rows, static fn ($r) => $r['local_date'] === $day
                && in_array($r['sport_type'], $sports, true) && ! isset($claimed[$r['activity_id']])));
        };

        // 1 and 2 - same day
        foreach ($sessions as $i => &$s) {
            if ($s['links'] !== [] || $s['skip_reason'] !== null) {
                continue;
            }
            $sports = self::compatible($s['sport_type']);
            if ($sports === []) {
                continue;
            }
            $days = self::days($s);
            $siblings = 0;
            foreach ($sessions as $j => $other) {
                if ($j !== $i && array_intersect(self::compatible($other['sport_type']), $sports) !== []
                    && array_intersect(self::days($other), $days) !== []) {
                    $siblings++;
                }
            }
            foreach ($days as $day) {
                $found = $candidates($day, $sports);
                if ($found === []) {
                    continue;
                }
                $take = $siblings === 0 ? $found : [$found[0]];
                foreach ($take as $r) {
                    $claimed[$r['activity_id']] = true;
                    $s['links'][] = ['activity_id' => $r['activity_id'], 'source' => 'auto',
                        'method' => count($take) > 1 ? 'aggregate' : 'day_sport', 'day_offset' => 0];
                }
                if ($siblings > 0) {
                    break;
                }
            }
        }
        unset($s);

        // 3 - flex, last
        foreach ($sessions as &$s) {
            if ($s['links'] !== [] || $s['skip_reason'] !== null || $s['flex_days'] <= 0) {
                continue;
            }
            $sports = self::compatible($s['sport_type']);
            if ($sports === []) {
                continue;
            }
            $start = $s['date'];
            $end = $s['date_end'] ?? $s['date'];
            for ($offset = 1; $offset <= $s['flex_days'] && $s['links'] === []; $offset++) {
                foreach ([[$end, 1], [$start, -1]] as [$anchor, $sign]) {
                    $day = Dates::shift($anchor, $offset * $sign);
                    foreach ($candidates($day, $sports) as $r) {
                        if (isset($spokenFor["{$day}|{$r['sport_type']}"])) {
                            continue;
                        }
                        $claimed[$r['activity_id']] = true;
                        $s['links'][] = ['activity_id' => $r['activity_id'], 'source' => 'auto', 'method' => 'flex', 'day_offset' => $offset * $sign];
                        break 2;
                    }
                }
            }
        }
        unset($s);

        // which session each linked activity counted for (a run on a rest day may be the plan's own)
        $owner = [];
        foreach ($sessions as $k => $s) {
            foreach ($s['links'] as $l) {
                $owner[$l['activity_id']] = $k;
            }
        }
        $restRuns = [];
        foreach ($sessions as $k => $s) {
            if (! $s['is_rest']) {
                continue;
            }
            $days = self::days($s);
            $restRuns[$k] = [];
            foreach ($rows as $r) {
                if (! in_array($r['local_date'], $days, true) || ! Sports::isRun($r['sport_type'])) {
                    continue;
                }
                $took = $owner[$r['activity_id']] ?? null;
                if ($took !== null && ! $sessions[$took]['is_rest'] && in_array($r['local_date'], self::days($sessions[$took]), true)) {
                    continue;
                }
                $restRuns[$k][] = $r;
            }
        }

        $last = $fresh['last_activity_date'] ?? null;
        foreach ($sessions as $k => &$s) {
            $actuals = [];
            foreach ($s['links'] as $l) {
                if (isset($byId[$l['activity_id']])) {
                    $actuals[] = $byId[$l['activity_id']];
                }
            }
            $s['actual'] = $actuals === [] ? null : self::sum($actuals);
            $s['actual_activities'] = $actuals;
            $spanEnd = $s['date_end'] ?? $s['date'];
            $s['window_closes'] = Dates::shift($spanEnd, $s['flex_days']);
            // moved by hand: the days between the date first planned and the date now
            $byHand = $s['planned_date'] !== null ? Dates::diff($s['planned_date'], $s['date']) : 0;
            $s['moved_by_hand_days'] = $byHand === 0 ? null : $byHand;
            $s['day_offset'] = 0;

            if ($s['skip_reason'] !== null && ! $s['is_rest']) {
                $s['status'] = 'skipped';
            } elseif ($s['links'] !== []) {
                $flex = 0;
                foreach ($s['links'] as $l) {
                    if ($l['day_offset'] !== 0) {
                        $flex = $l['day_offset'];
                        break;
                    }
                }
                $s['day_offset'] = $flex + $byHand;
                $s['status'] = $s['day_offset'] !== 0 ? 'moved' : 'done';
            } elseif ($s['is_rest']) {
                $s['status'] = $today <= $spanEnd ? 'pending' : (($restRuns[$k] ?? []) !== [] ? 'deviation' : 'honoured');
            } elseif ($today <= $s['window_closes']) {
                $s['status'] = 'pending';
            } elseif ($last === null || $last < $spanEnd || ($fresh['stale'] ?? false)) {
                $s['status'] = 'unknown';
            } else {
                $s['status'] = 'missed';
            }
            // pending with its day behind today but its flex window still open: "open", not "ahead"
            $s['open'] = $s['status'] === 'pending' && ! $s['is_rest'] && $spanEnd < $today;
            $s += self::ratio($s, $s['actual']);
        }
        unset($s);

        foreach ($sessions as $k => &$s) {
            $s['rest_runs'] = array_map(fn ($r) => $r + ['counted_for' => self::countedFor($sessions, $owner[$r['activity_id']] ?? null, $r['activity_id'])],
                $restRuns[$k] ?? []);
        }
        unset($s);

        return array_values(array_filter($rows, static fn ($r) => ! isset($claimed[$r['activity_id']])));
    }

    /**
     * Compare on the first dimension both sides have: distance (measured on both sides), then
     * duration, then load - never without `estimator_mismatch`, since the planned load is a
     * forward guess and the actual one comes from the streams. A ceiling has no floor: at or under
     * it (with RANGE_TOLERANCE) is `within`, above is `over`, and it never reads `under`.
     *
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>|null  $actual
     * @return array{basis: string, ratio: ?float, direction: ?string, estimator_mismatch: bool, range_note: ?string}
     */
    public static function ratio(array $s, ?array $actual): array
    {
        $none = ['basis' => 'none', 'ratio' => null, 'direction' => null, 'estimator_mismatch' => false, 'range_note' => null];
        if ($actual === null) {
            return $none;
        }
        $band = static function (?float $lo, ?float $hi, ?float $value, string $basis) use ($s): ?array {
            if ($value === null || ($lo === null && $hi === null)) {
                return null;
            }
            if ($s['is_ceiling']) {
                $top = $hi ?? $lo;
                $within = $value <= $top * (1 + self::RANGE_TOLERANCE);

                return ['basis' => $basis, 'ratio' => null, 'direction' => $within ? 'within' : 'over',
                    'estimator_mismatch' => false, 'range_note' => $within ? null : 'above_ceiling'];
            }
            $target = $lo === null ? $hi : ($hi === null ? $lo : ($lo + $hi) / 2);
            $ratio = $target ? round($value / $target, 2) : null;
            $note = null;
            if ($lo !== null && $hi !== null && $lo != $hi) {
                if ($value > $hi * (1 + self::RANGE_TOLERANCE)) {
                    $note = 'above_band';
                } elseif ($value < $lo * (1 - self::RANGE_TOLERANCE)) {
                    $note = 'below_band';
                }
            }
            $direction = $ratio === null ? null : (abs($ratio - 1) < self::RANGE_TOLERANCE ? 'on' : ($ratio > 1 ? 'over' : 'under'));

            return ['basis' => $basis, 'ratio' => $ratio, 'direction' => $direction,
                'estimator_mismatch' => $basis === 'load', 'range_note' => $note];
        };
        $f = static fn ($v) => $v === null ? null : (float) $v;
        foreach ([
            [$f($s['distance_min_m']), $f($s['distance_max_m']), $f($actual['distance_m']), 'distance'],
            [$f($s['duration_min_s']), $f($s['duration_max_s']), $f($actual['moving_time_s']), 'duration'],
            [$f($s['load_planned']), $f($s['load_planned']), $f($actual['load']), 'load'],
        ] as [$lo, $hi, $value, $basis]) {
            $got = $band($lo, $hi, $value, $basis);
            if ($got !== null) {
                return $got;
            }
        }

        return $none;
    }

    /**
     * One session's actual side, summed when several files made it up.
     *
     * @param  list<array<string, mixed>>  $actuals
     * @return array<string, mixed>
     */
    public static function sum(array $actuals): array
    {
        $total = static function (string $key) use ($actuals): ?float {
            $values = array_values(array_filter(array_column($actuals, $key), static fn ($v) => $v !== null));

            return $values === [] ? null : round(array_sum($values), 1);
        };
        $sports = array_values(array_unique(array_column($actuals, 'sport_type')));
        sort($sports);

        return [
            'activity_ids' => array_column($actuals, 'activity_id'),
            'count' => count($actuals),
            'distance_m' => $total('distance_m'),
            'moving_time_s' => ($t = $total('moving_time_s')) === null ? null : (int) $t,
            'elevation_gain_m' => $total('elevation_gain_m'),
            'load' => $total('load'),
            'load_source' => count($actuals) === 1 ? $actuals[0]['load_source'] : 'sum',
            'sport_types' => $sports,
        ];
    }

    /**
     * The session a run on a rest day counted for, or null (then it is in that day's unplanned list).
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return array<string, mixed>|null
     */
    private static function countedFor(array $sessions, ?int $k, int $activityId): ?array
    {
        if ($k === null) {
            return null;
        }
        $s = $sessions[$k];
        $offset = 0;
        foreach ($s['links'] as $l) {
            if ($l['activity_id'] === $activityId) {
                $offset = $l['day_offset'];
            }
        }

        return ['session_id' => $s['id'], 'date' => $s['date'], 'date_end' => $s['date_end'], 'sport_type' => $s['sport_type'],
            'status' => $s['status'] ?? null, 'day_offset' => $offset];
    }

    /**
     * The counts of a set of sessions (a week, a block). `training` (sessions that are not
     * prescribed rest) is the denominator of "5 of 7 done"; done, moved, skipped, missed and
     * unknown count training sessions only and add up to `training` with `training_pending`;
     * a moved session is counted in `done` too. Never a percentage.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return array<string, mixed>
     */
    public static function counts(array $sessions, string $today): array
    {
        $c = array_fill_keys(['planned', 'done', 'moved', 'skipped', 'missed', 'pending', 'unknown', 'honoured', 'deviation'], 0);
        $c['planned'] = count($sessions);
        $c['training'] = 0;
        $c['training_pending'] = 0;
        $c['training_open'] = 0;
        $c['key_planned'] = 0;
        $c['key_done'] = 0;
        $offsets = [];
        foreach ($sessions as $s) {
            $status = $s['status'] ?? null;
            if (! $s['is_rest']) {
                $c['training']++;
                if ($status === 'pending') {
                    $c['training_pending']++;
                    if (($s['date_end'] ?? $s['date']) < $today) {
                        $c['training_open']++;
                    }
                }
            }
            if ($s['is_key']) {
                $c['key_planned']++;
                if (in_array($status, ['done', 'moved'], true)) {
                    $c['key_done']++;
                }
            }
            if ($status === 'moved') {
                $offsets[] = abs((int) ($s['day_offset'] ?? 0));
            }
            if ($s['is_rest'] && ! in_array($status, ['pending', 'honoured', 'deviation'], true)) {
                continue;
            }
            if ($status !== null && isset($c[$status])) {
                $c[$status]++;
            }
            if ($status === 'moved') {
                $c['done']++;
            }
        }
        // null when nothing moved: 0 would claim everything happened on the day
        $c['avg_shift_days'] = $offsets === [] ? null : round(array_sum($offsets) / count($offsets), 1);

        return $c;
    }

    /**
     * One row per calendar day of [start, end] (every day, also empty ones: the week strip
     * draws seven), with the day's own sums. A dash is not a zero: a session its author declined
     * to cost makes the day's planned load a floor (`planned_load_partial`). An extra easy run is
     * not an overshoot: unmatched activities sum into `unplanned_load`, never `actual_load`.
     *
     * The planned side is `$sessions` (the span's own). The actual side is every activity that
     * happened on the day, whichever session of the block took it (`$block`, default
     * `$sessions`): last week's Sunday run done on this Monday by flex counts on this Monday, as
     * the Today strip draws it and as the week's actual sums already count it. `activities[]` lists
     * them all with the session each counted for (`session_id`, `counted_for`; null = outside
     * the plan): the plan's own first, then those outside it.
     *
     * @param  list<array<string, mixed>>  $sessions  matched rows planned in the span
     * @param  list<array<string, mixed>>  $unplanned
     * @param  list<array<string, mixed>>|null  $block  every matched row of the block
     * @return list<array<string, mixed>>
     */
    public static function dayRows(array $sessions, array $unplanned, string $start, string $end, string $today, ?array $block = null): array
    {
        $days = [];
        foreach (Dates::range($start, $end) as $date) {
            $days[$date] = [
                'date' => $date,
                'state' => $date === $today ? 'today' : ($date < $today ? 'past' : 'future'),
                'session_ids' => [],
                'statuses' => [],
                'rest_only' => false,
                'has_sessions' => false,
                'planned_load' => null,
                'planned_load_partial' => false,
                'planned_load_estimated' => false,
                'planned_distance_min_m' => null,
                'planned_distance_max_m' => null,
                'planned_distance_partial' => false,
                'planned_duration_max_s' => null,
                'actual_load' => null,
                'actual_distance_m' => null,
                'actual_moving_time_s' => null,
                'actual_activities' => 0,
                'activities' => [],
                'unplanned' => [],
                'unplanned_load' => null,
            ];
        }
        $restOnly = [];
        foreach ($sessions as $s) {
            // a session spanning days is on every day it covers (the race is still run on Sunday morning)
            foreach (self::days($s) as $date) {
                if (! isset($days[$date])) {
                    continue;
                }
                $d = &$days[$date];
                $d['session_ids'][] = $s['id'];
                $d['statuses'][] = $s['status'] ?? null;
                $d['has_sessions'] = true;
                $restOnly[$date] = ($restOnly[$date] ?? true) && $s['is_rest'];
                // the planned figures count once, on the session's first day
                if ($date === $s['date']) {
                    if (! $s['is_rest']) {
                        if ($s['load_planned'] === null) {
                            $d['planned_load_partial'] = true;
                        } else {
                            $d['planned_load'] = round(($d['planned_load'] ?? 0.0) + (float) $s['load_planned'], 1);
                            if ($s['load_estimated']) {
                                $d['planned_load_estimated'] = true;
                            }
                        }
                        $lo = $s['distance_min_m'];
                        $hi = $s['distance_max_m'];
                        if ($hi === null) {
                            if (! in_array($s['sport_type'], TrainingPlanFile::DISTANCELESS_SPORTS, true) && $s['duration_max_s'] === null) {
                                $d['planned_distance_partial'] = true;
                            }
                        } else {
                            $d['planned_distance_max_m'] = round(($d['planned_distance_max_m'] ?? 0.0) + $hi, 1);
                            $d['planned_distance_min_m'] = round(($d['planned_distance_min_m'] ?? 0.0) + ($lo ?? $hi), 1);
                        }
                        if ($s['duration_max_s'] !== null) {
                            $d['planned_duration_max_s'] = (int) (($d['planned_duration_max_s'] ?? 0) + $s['duration_max_s']);
                        }
                    } elseif ($s['load_planned']) {
                        $d['planned_load'] = round(($d['planned_load'] ?? 0.0) + (float) $s['load_planned'], 1);
                    }
                }
                unset($d);
            }
        }
        foreach ($restOnly as $date => $only) {
            $days[$date]['rest_only'] = $only;
        }

        // an activity counts on the day it happened, whichever session of the block took it
        $block ??= $sessions;
        $taken = [];
        foreach ($block as $k => $s) {
            foreach ($s['actual_activities'] ?? [] as $a) {
                $date = $a['local_date'];
                if (! isset($days[$date]) || isset($taken[$a['activity_id']])) {
                    continue;
                }
                $taken[$a['activity_id']] = true;
                $d = &$days[$date];
                $d['actual_activities']++;
                if ($a['load'] !== null) {
                    $d['actual_load'] = round(($d['actual_load'] ?? 0.0) + $a['load'], 1);
                }
                if ($a['distance_m'] !== null) {
                    $d['actual_distance_m'] = round(($d['actual_distance_m'] ?? 0.0) + $a['distance_m'], 1);
                }
                if ($a['moving_time_s'] !== null) {
                    $d['actual_moving_time_s'] = ($d['actual_moving_time_s'] ?? 0) + $a['moving_time_s'];
                }
                $d['activities'][] = $a + ['session_id' => (int) $s['id'], 'counted_for' => self::countedFor($block, $k, (int) $a['activity_id'])];
                unset($d);
            }
        }
        foreach ($unplanned as $a) {
            if (! isset($days[$a['local_date']]) || isset($taken[$a['activity_id']])) {
                continue;
            }
            $d = &$days[$a['local_date']];
            $d['unplanned'][] = $a;
            $d['activities'][] = $a + ['session_id' => null, 'counted_for' => null];
            if ($a['load'] !== null) {
                $d['unplanned_load'] = round(($d['unplanned_load'] ?? 0.0) + $a['load'], 1);
            }
            unset($d);
        }

        return array_values($days);
    }
}
