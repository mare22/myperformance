<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * A session's sets as the exercises card shows them: one card per movement, whatever the number of
 * lines its sets were written on (a parse starts a new line whenever the weight changes). Pure.
 *
 * - **A card** is a movement (a line nobody resolved is its own) + what its sets are counted in +
 *   whether they are done per side. Cards stand in the order of their first set, sets as done.
 * - **What a set is counted in** is its line's metric (a time, a distance, else repetitions) when
 *   the set has that value, else the first value it has, in the order Measure::ofSet looks.
 * - **The headline** is the heaviest working set's kilograms, and for an exercise without a weight
 *   the total of what is counted.
 */
final class Cards
{
    public const COUNTS = ['reps', 'time', 'distance'];

    /** What a card is counted in => the field of a set that holds it. */
    private const FIELD = ['reps' => 'reps', 'time' => 'seconds', 'distance' => 'distance_m'];

    private const UNIT = ['reps' => 'reps', 'time' => 's', 'distance' => 'm'];

    /** The body part a per-side set is said by ("reps per leg"), from the exercise's muscle; any other muscle is the trunk. */
    private const LEG = ['quadriceps', 'hamstrings', 'glutes', 'calves', 'abductors', 'adductors'];

    private const ARM = ['biceps', 'triceps', 'forearms', 'shoulders', 'chest', 'lats', 'middle back', 'traps'];

    /** One bar held in both hands: an arm exercise with it is not done a side at a time. */
    private const ONE_BAR = ['barbell', 'e-z curl bar'];

    /**
     * The cards of a session's lines.
     *
     * @param  list<array<string, mixed>>  $lines  {id, ref, metric, sets: [...]} in order (SessionPayload::lines)
     * @return list<array{key: string, line: array<string, mixed>, line_ids: list<int>, count: string, per_side: bool, sets: list<array<string, mixed>>}> `line` is the first one
     */
    public static function group(array $lines): array
    {
        $cards = [];
        foreach ($lines as $line) {
            foreach ($line['sets'] as $set) {
                $count = self::countOf($line['metric'], $set);
                $side = ! empty($set['per_side']);
                $key = ($line['ref'] ?? 'line:'.$line['id']).':'.$count.($side ? ':side' : '');
                $cards[$key] ??= ['key' => $key, 'line' => $line, 'line_ids' => [], 'count' => $count, 'per_side' => $side, 'sets' => []];
                if (! in_array($line['id'], $cards[$key]['line_ids'], true)) {
                    $cards[$key]['line_ids'][] = $line['id'];
                }
                $cards[$key]['sets'][] = $set;
            }
        }

        return array_values($cards);
    }

    /** @param  array<string, mixed>  $set */
    public static function countOf(?string $metric, array $set): string
    {
        $own = in_array($metric, ['time', 'distance'], true) ? $metric : 'reps';
        foreach ([$own, 'distance', 'time', 'reps'] as $count) {
            if (($set[self::FIELD[$count]] ?? null) !== null) {
                return $count;
            }
        }

        return $own;
    }

    /**
     * The metric a line of these sets is stored with (SetMath::METRICS): the inverse of countOf.
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function metric(string $count, array $sets): string
    {
        return $count === 'reps' && self::weighed($sets) ? 'weight_reps' : $count;
    }

    /**
     * What the medal is looked for in (Progress::medal): the records of the card's own kind of set.
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function measure(string $count, bool $perSide, array $sets): Measure
    {
        return Measure::of(self::metric($count, array_values(array_filter($sets, [SetMath::class, 'isWorking']))), $perSide);
    }

    /**
     * The body part a set per side is named by, or null where "per side" makes no sense: one bar in
     * both hands and no leg to change, unless the sets on file say it was done so.
     */
    public static function limb(?string $muscle, ?string $equipment, bool $perSide): ?string
    {
        $limb = match (true) {
            in_array($muscle, self::LEG, true) => 'leg',
            in_array($muscle, self::ARM, true) => 'arm',
            default => 'side',
        };

        return $limb !== 'leg' && ! $perSide && in_array($equipment, self::ONE_BAR, true) ? null : $limb;
    }

    /**
     * What was moved: a weight on file, the body's own, a band, or null, a gap: an exercise done
     * with a weight nobody wrote down is not "body weight". An added-load exercise
     * (Rules::addedLoad) is the body's own weight until some is added, whatever equipment the
     * catalogue files it under (dips: "other").
     *
     * @param  list<array<string, mixed>>  $sets
     */
    public static function load(array $sets, ?string $equipment, bool $addedLoad): ?string
    {
        return match (true) {
            self::weighed($sets) => 'weight',
            $addedLoad => 'bodyweight',
            $equipment === Rules::BAND_EQUIPMENT => 'band',
            default => null,
        };
    }

    /**
     * All sets, warm-ups too, and a per-side set as it is written (not doubled). Null = no set has it.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{sets: int, reps: int|null, seconds: float|null, distance_m: float|null}
     */
    public static function totals(array $sets): array
    {
        $sum = function (string $field) use ($sets): int|float|null {
            $values = array_filter(array_column($sets, $field), fn ($v) => $v !== null);

            return $values === [] ? null : round(array_sum($values), 2);
        };
        $reps = $sum('reps');

        return ['sets' => count($sets), 'reps' => $reps === null ? null : (int) $reps, 'seconds' => $sum('seconds'), 'distance_m' => $sum('distance_m')];
    }

    /**
     * The number of the card's head. `$medal` is the index of its record set: the headline is a
     * record only when it is that set's weight, never when it is a total.
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{unit: string, value: int|float|null, record: bool}
     */
    public static function headline(string $count, array $sets, ?int $medal): array
    {
        if (! self::weighed($sets)) {
            return ['unit' => self::UNIT[$count], 'value' => self::totals($sets)[self::FIELD[$count]], 'record' => false];
        }
        // the heaviest working set; a warm-up only when no working set has a weight
        $heaviest = fn (array $pool) => array_reduce($pool, fn (?float $best, array $set) => $set['weight_kg'] === null ? $best : max($best ?? 0.0, (float) $set['weight_kg']));
        $kg = $heaviest(array_filter($sets, [SetMath::class, 'isWorking'])) ?? $heaviest($sets);

        return ['unit' => 'kg', 'value' => $kg, 'record' => $medal !== null && (float) ($sets[$medal]['weight_kg'] ?? 0.0) === $kg];
    }

    /** @param  list<array<string, mixed>>  $sets */
    private static function weighed(array $sets): bool
    {
        return array_filter(array_column($sets, 'weight_kg'), fn ($kg) => $kg !== null) !== [];
    }
}
