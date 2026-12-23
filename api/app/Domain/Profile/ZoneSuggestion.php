<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Training\Analytics\Energy;
use App\Models\AthleteProfile;

/**
 * Zone bounds computed from the anchors on file, offered to the athlete to confirm or edit:
 * never stored by themselves, and never what a reader judges an activity by (that is always the
 * explicit set in hr_zones / pace_zones). Five zones, slowest first, in the shape ZoneSets sends.
 *
 *  - Heart rate from the maximum heart rate alone: zone 2 from 59 %, zone 3 from 78 %, zone 4
 *    from 87 % and zone 5 from 97 % of it, each rounded to a whole beat. These are the shares
 *    that reproduce the five default zones of the popular training platforms, so the zones here
 *    read like the ones an athlete already knows from a watch or a training log; none of those
 *    platforms publishes its shares. Zone 1 starts at 0, so every recorded second lands in a zone.
 *  - Pace from the threshold pace, after Joe Friel's running zones ("Joe Friel's Quick Guide to
 *    Setting Zones", TrainingPeaks; The Triathlete's Training Bible), with his zones 5a, 5b and
 *    5c as one zone 5: zone 1 slower than 129 %, zone 2 to 114 %, zone 3 to 106 %, zone 4 to
 *    100 % of it, zone 5 faster.
 *
 * Without a maximum heart rate on file the athlete can be offered an estimate of it from their
 * age (maxHrEstimate); it is a number to accept or replace, and it too is never stored by itself.
 */
final class ZoneSuggestion
{
    public const BASIS_MAX_HR = 'max_hr';

    public const BASIS_THRESHOLD_SPEED = 'threshold_speed';

    /** Where zones 2 to 5 start, as shares of the maximum heart rate. */
    private const HR_OF_MAX = [0.59, 0.78, 0.87, 0.97];

    /** The age rule for an unknown maximum heart rate: this many beats per minute, minus the age. */
    private const MAX_HR_AGE_RULE = 220;

    /** Where zones 2 to 5 start, as multiples of the threshold pace (seconds per km). */
    private const PACE_OF_THRESHOLD = [1.29, 1.14, 1.06, 1.00];

    /**
     * @return array{basis: string, anchor: int|float, zones: list<array<string, mixed>>}|null null when the anchor it needs is not on file, or gives a bound that could not be saved
     */
    public static function for(string $kind, ?AthleteProfile $profile): ?array
    {
        return $kind === 'hr' ? self::hr($profile) : self::pace($profile);
    }

    /** Why there is no suggestion, or null when there is one. */
    public static function reason(string $kind, ?AthleteProfile $profile): ?string
    {
        if (self::for($kind, $profile) !== null) {
            return null;
        }
        if ($kind === 'hr') {
            return 'no_max_hr';
        }

        // a threshold pace so slow that the slowest bounds would pass what a zone may hold
        return $profile?->threshold_pace_s_per_km === null ? 'no_threshold_pace' : 'threshold_pace_too_slow';
    }

    /**
     * How the heart-rate suggestion is computed, so a screen can show the zones of a maximum that
     * is still being typed: zone `i + 2` starts at `round(max * shares[i])`.
     *
     * @return array{basis: string, shares: list<float>}
     */
    public static function hrScheme(): array
    {
        return ['basis' => self::BASIS_MAX_HR, 'shares' => self::HR_OF_MAX];
    }

    /**
     * The maximum heart rate estimated from the athlete's age on `$today` (the user's local date):
     * 220 minus the age, from the birth date, else from the birth year. Null without either, or
     * when the estimate is outside what a maximum heart rate may be.
     *
     * @return array{bpm: int, age: int}|null
     */
    public static function maxHrEstimate(?AthleteProfile $profile, string $today): ?array
    {
        $age = Energy::age($profile?->birthdate?->format('Y-m-d'), $profile?->birth_year, $today);
        if ($age === null) {
            return null;
        }
        $bpm = self::MAX_HR_AGE_RULE - $age;
        [$min, $max] = Anchors::LIMITS['max_hr'];

        return $bpm < $min || $bpm > $max ? null : ['bpm' => $bpm, 'age' => $age];
    }

    /** @return array{basis: string, anchor: int, zones: list<array<string, mixed>>}|null */
    private static function hr(?AthleteProfile $profile): ?array
    {
        if ($profile?->max_hr === null) {
            return null;
        }
        $anchor = (int) $profile->max_hr;
        $starts = [0, ...array_map(fn (float $share) => (int) round($anchor * $share), self::HR_OF_MAX)];
        $zones = [];
        foreach ($starts as $i => $lo) {
            $zones[] = ['zone_index' => $i, 'name' => 'Z'.($i + 1), 'label' => null, 'unit' => 'bpm', 'lo' => $lo, 'hi' => $starts[$i + 1] ?? null];
        }

        return ['basis' => self::BASIS_MAX_HR, 'anchor' => $anchor, 'zones' => $zones];
    }

    /** @return array{basis: string, anchor: float, zones: list<array<string, mixed>>}|null */
    private static function pace(?AthleteProfile $profile): ?array
    {
        if ($profile?->threshold_pace_s_per_km === null) {
            return null;
        }
        $anchor = (float) $profile->threshold_pace_s_per_km;
        // whole seconds: a pace is read and typed as m:ss
        $bounds = array_map(fn (float $multiple) => round($anchor * $multiple), self::PACE_OF_THRESHOLD);
        if (max($bounds) > Zones::PACE_MAX) {
            return null;
        }
        $zones = [];
        for ($i = 0; $i <= count($bounds); $i++) {
            $zones[] = [
                'zone_index' => $i, 'name' => 'P'.($i + 1), 'label' => null, 'unit' => 's_per_km',
                'fast_s_per_km' => $bounds[$i] ?? null, 'slow_s_per_km' => $i === 0 ? null : $bounds[$i - 1],
            ];
        }

        return ['basis' => self::BASIS_THRESHOLD_SPEED, 'anchor' => $anchor, 'zones' => $zones];
    }
}
