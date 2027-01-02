<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\Cards;
use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Logbook;
use App\Domain\Strength\Progress;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;
use App\Models\UserExercise;

/**
 * GET /strength/exercises/{exercise}/progress: one exercise's screen of the Strength page (a book
 * entry, and every entry wrapping the same catalogue row). The rules are Progress's; kilograms,
 * seconds and metres are raw, dates local, and what is not known is null, never 0.
 *
 * - `exercise`: its names, muscles and what it is measured in: `measure` (weight_reps, reps,
 *   time, distance) with `per_side`, `limb` (leg, arm, side: what a set done on each side is said
 *   by, "per leg"), and `added_load` (the weight sits on top of body mass).
 * - `last`: the latest session with it and every set of it there, warm-ups included (`kind`);
 *   `top` on a set marks the heaviest ones, `top` on the session is its top set. Null when it
 *   was never trained.
 * - `records`: all time, from the second session on, heaviest first. `reps` is the repetition
 *   count a weighed record is for and null for any other (most repetitions, a hold, a carry);
 *   `activity_id` is the activity of the session it was set in, null for a max on file and for a
 *   session that has no activity.
 * - `chart`: `kind` estimate (the line is the rolling best estimated one-rep max, `unit` kg) or
 *   top (each day's top set in `unit`); one point per day trained in the last `days` days, oldest
 *   first (two sessions of one day are one point), with the best real set of that day (`top`) and
 *   `breaks_before` where more than `bounds.window_days` days passed since the point before. The
 *   ranges a screen may cut it to are `ranges` (days), opened on `default_range`.
 * - `estimate`: the headline "≈ kg", the estimate line's last value; null for a chart of kind
 *   top and once its day is more than `bounds.window_days` days old. Unrounded kilograms to two
 *   decimals: the screen shows whole kilograms and always marks it as an estimate.
 * - `sessions`: the sessions before the last one, newest first, a page at a time (`offset`,
 *   `limit` 1 to Rules::PROGRESS_PAGE_MAX, default Rules::PROGRESS_PAGE).
 */
final class ProgressPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, UserExercise $entry, array $query): array
    {
        $limit = max(1, min(Rules::PROGRESS_PAGE_MAX, (int) ($query['limit'] ?? Rules::PROGRESS_PAGE) ?: Rules::PROGRESS_PAGE));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $index = ExerciseIndex::load($ctx->today);
        $movement = $index->forBook((int) $entry->getKey()) ?? abort(404);
        $progress = Logbook::load($ctx, $index, $movement['ids'])->progress($movement['ref']);

        $earlier = array_reverse($progress->sessions());
        $last = array_shift($earlier);
        $estimate = $progress->estimate();

        return [
            'today' => $ctx->today,
            'bounds' => ['window_days' => Rules::WINDOW_DAYS, 'est_max_reps' => Rules::EST_MAX_REPS],
            'exercise' => self::exercise($movement, $progress),
            'last' => $last === null ? null : self::session($progress, $last),
            'records' => array_map(fn (array $r) => ['reps' => $r['reps'], 'set' => self::set($r['set']), 'local_date' => $r['local_date'], 'activity_id' => $r['activity_id']], $progress->records()),
            'estimate' => $estimate === null ? null : ['kg' => round($estimate, 2)],
            'chart' => [
                'kind' => $progress->estimated() ? 'estimate' : 'top',
                'unit' => $progress->measure()->unit(),
                'days' => Rules::CHART_DAYS,
                'ranges' => Rules::CHART_RANGES,
                'default_range' => Rules::CHART_DEFAULT_RANGE,
                'points' => array_map(fn (array $p) => [
                    'local_date' => $p['local_date'],
                    'value' => round($p['value'], 2),
                    'breaks_before' => $p['breaks_before'],
                    'top' => self::set($p['top']),
                ], $progress->points()),
            ],
            'sessions' => array_map(fn (array $s) => self::session($progress, $s), array_slice($earlier, $offset, $limit)),
            'total' => count($earlier),
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $offset + $limit < count($earlier),
        ];
    }

    /**
     * An exercise as the Strength page names it. `limb` is the word for those of its sets that were
     * done on each side, so it is asked for as of such a set (never null), also when most of its
     * sets are done with both together and `per_side` is false.
     *
     * @param  array<string, mixed>  $movement  a movement of the exercise index
     * @return array<string, mixed>
     */
    public static function exercise(array $movement, Progress $progress): array
    {
        return [
            'user_exercise_id' => $movement['user_exercise_id'],
            'name' => $movement['name'],
            'name_sr' => $movement['name_sr'],
            'measure' => $progress->measure()->metric,
            'per_side' => $progress->measure()->perSide,
            'limb' => Cards::limb($movement['primary'][0] ?? null, $movement['equipment'], true),
            'added_load' => $progress->addedLoad,
            'primary_muscles' => array_values($movement['primary']),
            'secondary_muscles' => array_values($movement['secondary']),
        ];
    }

    /**
     * One session's sets of the exercise.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function session(Progress $progress, array $session): array
    {
        $reading = $progress->reading($session['sets']);
        $sets = [];
        foreach ($session['sets'] as $i => $set) {
            $sets[] = self::set($set) + ['kind' => (string) ($set['kind'] ?? 'normal'), 'top' => $reading['leads'][$i]];
        }

        return [
            'session_id' => $session['session_id'],
            'client_id' => $session['client_id'],
            'activity_id' => $session['activity_id'],
            'local_date' => $session['local_date'],
            'sets' => $sets,
            'top' => $reading['top'] === null ? null : self::set($reading['top']),
        ];
    }

    /**
     * A set as the Strength page ships it: what was done, nothing derived.
     *
     * @param  array<string, mixed>  $set
     * @return array{weight_kg: float|null, reps: int|null, seconds: float|null, distance_m: float|null, per_side: bool}
     */
    public static function set(array $set): array
    {
        return [
            'weight_kg' => $set['weight_kg'] ?? null,
            'reps' => $set['reps'] ?? null,
            'seconds' => $set['seconds'] ?? null,
            'distance_m' => $set['distance_m'] ?? null,
            'per_side' => ! empty($set['per_side']),
        ];
    }
}
