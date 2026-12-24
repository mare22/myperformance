<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Logbook;
use App\Domain\Strength\Muscles;
use App\Domain\Strength\Progress;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\User;

/**
 * GET /strength/overview: the Strength page. The whole logged history is read once (Logbook) and
 * every figure comes from the pure rules (Progress, HardSets, Muscles, Records); kilograms,
 * seconds and metres are raw, dates local, and what is not known is null, never 0.
 *
 * - `bounds`: every number a screen draws against: a muscle's ring is full at `full_sets` hard
 *   sets, fresh up to `fresh_days` and fading up to `fading_days`; at most `max_pins` muscles are
 *   pinned; an estimate is made from sets of up to `est_max_reps` repetitions and read over
 *   `window_days`; a set is hard at an RPE of `hard_rpe` or with at most `hard_reps_left`
 *   repetitions left; a row says its age in days up to `date_after_days` and a date after.
 * - `muscles`: always all seventeen, in the page's order and groups (Muscles). `pins_chosen` is
 *   false while the pinned ones are the default. A stretch and cardio give no muscle a hard set
 *   (Rules::trainsMuscles); they are rows of `exercises` like any other.
 * - `last_session`: the latest session with a set and its exercises in the order they were done
 *   (`user_exercise_ids` point into `exercises`); `time` is the session's own, null when it has
 *   none. Null with no session.
 * - `new_records`: the records set in the last `window_days` days, one per exercise (its
 *   heaviest), newest first, at most Rules::NEW_RECORDS_MAX. A record of an exercise's first
 *   day beat nothing and is not among them.
 * - `exercises`: every exercise with a logged set, the most recently trained first. `top` is the
 *   top set of its last session in its own measure; `direction` up, level, down or null (too few
 *   sessions to say, a fall seen in too few, or a band); `trend` the line beside a direction,
 *   oldest first, in the series the direction was read in, null without one; `regular` whether
 *   it belongs in the main list.
 */
final class OverviewPayload
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx): array
    {
        $index = ExerciseIndex::load($ctx->today);
        $log = Logbook::load($ctx, $index);

        $rows = [];
        foreach ($log->refs() as $ref) {
            $movement = $index->get($ref);
            $progress = $log->progress($ref);
            $last = $progress->last();
            if ($movement === null || $last === null) {
                continue;
            }
            $top = $progress->reading($last['sets'])['top'];
            $rows[] = [
                'order' => [...Progress::order($last), -$log->position($last['session_id'], $ref)],
                'record' => $progress->newRecord(),
                'row' => ProgressPayload::exercise($movement, $progress) + [
                    'aliases' => array_values($movement['aliases']),
                    'last_date' => $last['local_date'],
                    'days' => Dates::diff($last['local_date'], $ctx->today),
                    'top' => $top === null ? null : ProgressPayload::set($top),
                    'direction' => $progress->direction(),
                    'trend' => $progress->trend(),
                    'regular' => $progress->regular(),
                ],
            ];
        }
        usort($rows, fn (array $a, array $b) => [$b['order'], mb_strtolower((string) $a['row']['name'])] <=> [$a['order'], mb_strtolower((string) $b['row']['name'])]);

        $records = [];
        foreach ($rows as $row) {
            if ($row['record'] !== null) {
                $records[] = [
                    'user_exercise_id' => $row['row']['user_exercise_id'],
                    'name' => $row['row']['name'],
                    'name_sr' => $row['row']['name_sr'],
                    'local_date' => $row['record']['local_date'],
                    'set' => ProgressPayload::set($row['record']['set']),
                ];
            }
        }
        // the rows are newest first already, and the sort keeps their order within a day
        usort($records, fn (array $a, array $b) => $b['local_date'] <=> $a['local_date']);

        return [
            'today' => $ctx->today,
            'bounds' => [
                'full_sets' => Rules::FULL_SETS,
                'fresh_days' => Rules::FRESH_DAYS,
                'fading_days' => Rules::FADING_DAYS,
                'max_pins' => Rules::MAX_PINS,
                'window_days' => Rules::WINDOW_DAYS,
                'est_max_reps' => Rules::EST_MAX_REPS,
                'hard_rpe' => Rules::HARD_RPE,
                'hard_reps_left' => Rules::HARD_REPS_LEFT,
                'date_after_days' => Rules::DATE_AFTER_DAYS,
            ],
        ] + self::board($ctx, $index, $log) + [
            'last_session' => self::lastSession($index, $log),
            'new_records' => array_slice($records, 0, Rules::NEW_RECORDS_MAX),
            'exercises' => array_column($rows, 'row'),
        ];
    }

    /**
     * The `muscles` block alone (also the answer of PUT /strength/muscles/pins).
     *
     * @return array{muscles: list<array<string, mixed>>, pins_chosen: bool}
     */
    public static function muscles(Context $ctx): array
    {
        $index = ExerciseIndex::load($ctx->today);

        return self::board($ctx, $index, Logbook::load($ctx, $index));
    }

    /**
     * The user's own pins, or null while they have not chosen. A row read before the column
     * exists has none (new code is served before its migration has run), and a name that is no
     * muscle is dropped.
     *
     * @return list<string>|null
     */
    public static function pins(User $user): ?array
    {
        $pins = $user->strength_pins;

        return is_array($pins) ? array_slice(Muscles::ordered(array_values(array_filter($pins, 'is_string'))), 0, Rules::MAX_PINS) : null;
    }

    /** @return array{muscles: list<array<string, mixed>>, pins_chosen: bool} */
    private static function board(Context $ctx, ExerciseIndex $index, Logbook $log): array
    {
        $hard = [];
        foreach ($log->refs() as $ref) {
            $progress = $log->progress($ref);
            $primary = $index->get($ref)['primary'] ?? [];
            foreach ($progress->hardSets() as $i => $n) {
                if ($n === 0) {
                    continue;
                }
                $date = $progress->sessions()[$i]['local_date'];
                foreach ($primary as $muscle) {
                    $hard[$muscle][$date] = ($hard[$muscle][$date] ?? 0) + $n;
                }
            }
        }

        return Muscles::board($hard, self::pins($ctx->user), $ctx->today);
    }

    /** @return array<string, mixed>|null */
    private static function lastSession(ExerciseIndex $index, Logbook $log): ?array
    {
        $session = $log->latest();
        if ($session === null) {
            return null;
        }

        return [
            'id' => $session['session_id'],
            'client_id' => $session['client_id'],
            'local_date' => $session['local_date'],
            'time' => $session['time'],
            'activity_id' => $session['activity_id'],
            'user_exercise_ids' => array_values(array_filter(array_map(
                fn (string $ref) => $index->get($ref)['user_exercise_id'] ?? null, $session['refs']))),
        ];
    }
}
