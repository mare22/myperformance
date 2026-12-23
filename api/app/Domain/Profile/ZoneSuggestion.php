<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Models\AthleteProfile;

/**
 * Zone bounds computed from the thresholds on file, offered to the athlete to confirm or edit:
 * never stored by themselves, and never what a reader judges an activity by (that is always the
 * explicit set in hr_zones / pace_zones). Five zones, slowest first, in the shape ZoneSets sends.
 *
 * The schemes are Joe Friel's running zones ("Joe Friel's Quick Guide to Setting Zones",
 * TrainingPeaks; The Triathlete's Training Bible), with his zones 5a, 5b and 5c as one zone 5:
 *  - heart rate from the lactate-threshold heart rate: zone 2 from 85 %, zone 3 from 90 %,
 *    zone 4 from 95 %, zone 5 from 100 % of it;
 *  - pace from the threshold pace: zone 1 slower than 129 %, zone 2 to 114 %, zone 3 to 106 %,
 *    zone 4 to 100 % of it, zone 5 faster.
 * Without a threshold heart rate the heart-rate zones fall back to the five ten-percent bands of
 * the maximum heart rate that sport watches use by default (zone 2 from 60 %, up to zone 5 from
 * 90 %). Zone 1 starts at 0 in both, so every recorded second lands in a zone.
 */
final class ZoneSuggestion
{
    public const BASIS_THRESHOLD_HR = 'threshold_hr';

    public const BASIS_MAX_HR = 'max_hr';

    public const BASIS_THRESHOLD_SPEED = 'threshold_speed';

    /** Where zones 2 to 5 start, as shares of the threshold heart rate. */
    private const HR_OF_THRESHOLD = [0.85, 0.90, 0.95, 1.00];

    /** Where zones 2 to 5 start, as shares of the maximum heart rate. */
    private const HR_OF_MAX = [0.60, 0.70, 0.80, 0.90];

    /** Where zones 2 to 5 start, as multiples of the threshold pace (seconds per km). */
    private const PACE_OF_THRESHOLD = [1.29, 1.14, 1.06, 1.00];

    /**
     * @return array{basis: string, anchor: int|float, zones: list<array<string, mixed>>}|null null when the threshold it needs is not on file, or gives a bound that could not be saved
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
            return 'no_threshold_or_max_hr';
        }

        // a threshold pace so slow that the slowest bounds would pass what a zone may hold
        return $profile?->threshold_pace_s_per_km === null ? 'no_threshold_pace' : 'threshold_pace_too_slow';
    }

    /** @return array{basis: string, anchor: int, zones: list<array<string, mixed>>}|null */
    private static function hr(?AthleteProfile $profile): ?array
    {
        if ($profile?->lthr !== null) {
            [$basis, $anchor, $shares] = [self::BASIS_THRESHOLD_HR, (int) $profile->lthr, self::HR_OF_THRESHOLD];
        } elseif ($profile?->max_hr !== null) {
            [$basis, $anchor, $shares] = [self::BASIS_MAX_HR, (int) $profile->max_hr, self::HR_OF_MAX];
        } else {
            return null;
        }
        $starts = [0, ...array_map(fn (float $share) => (int) round($anchor * $share), $shares)];
        $zones = [];
        foreach ($starts as $i => $lo) {
            $zones[] = ['zone_index' => $i, 'name' => 'Z'.($i + 1), 'label' => null, 'unit' => 'bpm', 'lo' => $lo, 'hi' => $starts[$i + 1] ?? null];
        }

        return ['basis' => $basis, 'anchor' => $anchor, 'zones' => $zones];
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
