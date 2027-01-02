<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * The records of one exercise, all time, in its own measure. Pure. Only what was really done sets
 * a record: an estimate never does.
 *
 * - **Weighed** (weight and reps): a repetition count has a record when a set of exactly that
 *   many repetitions is beaten by no other, where a set beats another with at least its
 *   repetitions and at least its kilograms. From 5 x 100, 3 x 95 and 12 x 80 the records are the
 *   five and the twelve: the three is beaten by the five.
 * - **Unweighed repetitions**: the most in one set.
 * - **A hold, a carry**: every pair of kilograms and seconds (metres) no other pair beats; an
 *   unweighed one weighs nothing.
 * - **An added-load exercise**: the most repetitions unloaded, then the unbeaten loaded sets.
 *
 * Equal sets: the earliest date holds the record. Heaviest first. A record names the activity of
 * the session it was set in (`activity_id`), which a max on file and a session off the watch do
 * not have.
 */
final class Records
{
    /**
     * @param  list<array{set: array<string, mixed>, local_date: string, activity_id?: int|null}>  $candidates  every working set of the exercise (and its maxes on file, as sets) with its date and its session's activity
     * @return list<array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}> `reps` is the count a weighed record is for, null for any other
     */
    public static function of(Measure $measure, array $candidates, bool $addedLoad): array
    {
        $in = fn (Measure $series) => array_values(array_filter($candidates, fn (array $c) => $series->holds($c['set'])));
        $weighed = Measure::of('weight_reps', $measure->perSide);
        $unweighed = Measure::of('reps', $measure->perSide);

        if ($addedLoad && in_array($measure->metric, ['weight_reps', 'reps'], true)) {
            return [...self::most($in($unweighed)), ...self::unbeaten($in($weighed), 'reps', true)];
        }

        return match ($measure->metric) {
            'weight_reps' => self::unbeaten($in($weighed), 'reps', true),
            'reps' => self::most($in($unweighed)),
            'time' => self::unbeaten($in(Measure::of('time', $measure->perSide)), 'seconds', false),
            default => self::unbeaten([
                ...$in(Measure::of('distance', $measure->perSide, false, true)),
                ...$in(Measure::of('distance', $measure->perSide)),
            ], 'distance_m', false),
        };
    }

    /**
     * The record to announce: the heaviest of those set within the last Rules::WINDOW_DAYS days
     * (today is day 1), or for an unweighed measure the one there is. Null when none is that new.
     *
     * @param  list<array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}>  $records
     * @return array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}|null
     */
    public static function newest(array $records, string $today): ?array
    {
        $best = null;
        foreach ($records as $record) {
            $age = Dates::diff($record['local_date'], $today);
            if ($age < 0 || $age >= Rules::WINDOW_DAYS) {
                continue;
            }
            $rank = [(float) ($record['set']['weight_kg'] ?? 0.0), (float) ($record['set']['reps'] ?? 0)];
            if ($best === null || $rank > $best[0]) {
                $best = [$rank, $record];
            }
        }

        return $best === null ? null : $best[1];
    }

    /**
     * The most repetitions in one set, as a list of at most one record.
     *
     * @param  list<array{set: array<string, mixed>, local_date: string, activity_id?: int|null}>  $candidates
     * @return list<array{reps: null, set: array<string, mixed>, local_date: string, activity_id: int|null}>
     */
    private static function most(array $candidates): array
    {
        $best = null;
        foreach ($candidates as $c) {
            if ($best === null || [(int) $c['set']['reps'], $best['local_date']] > [(int) $best['set']['reps'], $c['local_date']]) {
                $best = $c;
            }
        }

        return $best === null ? [] : [self::record(null, $best)];
    }

    /**
     * The pairs (kilograms, $field) no other pair beats, heaviest first.
     *
     * @param  list<array{set: array<string, mixed>, local_date: string, activity_id?: int|null}>  $candidates
     * @return list<array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}>
     */
    private static function unbeaten(array $candidates, string $field, bool $perReps): array
    {
        // one candidate per distinct pair: of two equal sets the first one done holds the record
        $pairs = [];
        foreach ($candidates as $c) {
            $pair = [(float) ($c['set']['weight_kg'] ?? 0.0), (float) ($c['set'][$field] ?? 0.0)];
            $key = $pair[0].'|'.$pair[1];
            if (! isset($pairs[$key]) || $c['local_date'] < $pairs[$key][1]['local_date']) {
                $pairs[$key] = [$pair, $c];
            }
        }
        $kept = [];
        foreach ($pairs as $key => [[$kg, $other], $c]) {
            foreach ($pairs as $rival => [[$k, $o]]) {
                if ($rival !== $key && $k >= $kg && $o >= $other) {
                    continue 2;
                }
            }
            $kept[] = [[$kg, $other], self::record($perReps ? (int) $c['set']['reps'] : null, $c)];
        }
        usort($kept, fn (array $a, array $b) => $b[0] <=> $a[0]);

        return array_column($kept, 1);
    }

    /**
     * The candidate that holds a record, as a record.
     *
     * @param  array{set: array<string, mixed>, local_date: string, activity_id?: int|null}  $candidate
     * @return array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}
     */
    private static function record(?int $reps, array $candidate): array
    {
        return ['reps' => $reps, 'set' => $candidate['set'], 'local_date' => $candidate['local_date'], 'activity_id' => $candidate['activity_id'] ?? null];
    }
}
