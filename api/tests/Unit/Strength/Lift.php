<?php

declare(strict_types=1);

namespace Tests\Unit\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * Invented sets and sessions for the Strength page's rule tests. Days are counted as the rules
 * count them: day 1 is TODAY, day 43 is the first day of the window before the last one.
 */
final class Lift
{
    public const TODAY = '2026-06-17';

    /** @return array<string, mixed> a set of $reps repetitions at $kg */
    public static function kg(float $kg, int $reps, bool $perSide = false, string $kind = 'normal', ?float $rpe = null): array
    {
        return self::set(['weight_kg' => $kg, 'reps' => $reps, 'per_side' => $perSide, 'kind' => $kind, 'rpe' => $rpe]);
    }

    /** @return array<string, mixed> an unweighed set of $reps repetitions */
    public static function reps(int $reps, bool $perSide = false, string $kind = 'normal', ?float $rpe = null): array
    {
        return self::set(['reps' => $reps, 'per_side' => $perSide, 'kind' => $kind, 'rpe' => $rpe]);
    }

    /** @return array<string, mixed> a hold of $seconds, with $kg on top or none */
    public static function hold(float $seconds, ?float $kg = null): array
    {
        return self::set(['seconds' => $seconds, 'weight_kg' => $kg]);
    }

    /** @return array<string, mixed> a carry over $metres, with $kg in the hands or none */
    public static function carry(float $metres, ?float $kg = null): array
    {
        return self::set(['distance_m' => $metres, 'weight_kg' => $kg]);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function set(array $fields): array
    {
        return $fields + ['reps' => null, 'weight_kg' => null, 'seconds' => null, 'distance_m' => null,
            'per_side' => false, 'kind' => 'normal', 'rpe' => null];
    }

    /** @return list<array<string, mixed>> the same set $times over */
    public static function times(int $times, array $set): array
    {
        return array_fill(0, $times, $set);
    }

    /** The local date of day $n, where day 1 is TODAY. */
    public static function day(int $n): string
    {
        return Dates::shift(self::TODAY, -($n - 1));
    }

    /**
     * A session on day $n holding $sets (one set, or a list of them).
     *
     * @param  array<string, mixed>|list<array<string, mixed>>  $sets
     * @return array<string, mixed>
     */
    public static function session(int $n, array $sets): array
    {
        return [
            'session_id' => 1000 - $n,
            'client_id' => null,
            'activity_id' => null,
            'local_date' => self::day($n),
            'time' => null,
            'sets' => array_is_list($sets) ? $sets : [$sets],
        ];
    }

    /**
     * One session per day of $days, each holding $sets.
     *
     * @param  list<int>  $days
     * @param  array<string, mixed>|list<array<string, mixed>>  $sets
     * @return list<array<string, mixed>>
     */
    public static function sessions(array $days, array $sets): array
    {
        return array_map(fn (int $n) => self::session($n, $sets), $days);
    }

    /**
     * What Direction reads: the sets of each session, nothing else.
     *
     * @param  array<string, mixed>|list<array<string, mixed>>  $sets
     * @return list<list<array<string, mixed>>>
     */
    public static function window(int $sessions, array $sets): array
    {
        return array_fill(0, $sessions, array_is_list($sets) ? $sets : [$sets]);
    }
}
