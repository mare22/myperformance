<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Training\Analytics\Sports;

/**
 * The coarse family of a sport_type (Strava's vocabulary): on foot, a ride, a swim, the gym or
 * other - which of Garmin's cadence fields a session reads (GarminMapper).
 */
final class SportFamily
{
    public const FOOT = 'foot';

    public const RIDE = 'ride';

    public const SWIM = 'swim';

    public const GYM = 'gym';

    public const OTHER = 'other';

    /** Strava's cycling sport types. */
    public const RIDES = ['Ride', 'MountainBikeRide', 'GravelRide', 'EBikeRide', 'EMountainBikeRide', 'VirtualRide', 'Velomobile', 'Handcycle'];

    public static function of(?string $sportType): string
    {
        return match (true) {
            $sportType === null => self::OTHER,
            in_array($sportType, Sports::FOOT, true) => self::FOOT,
            in_array($sportType, self::RIDES, true) => self::RIDE,
            $sportType === 'Swim' => self::SWIM,
            in_array($sportType, Sports::GYM, true) => self::GYM,
            default => self::OTHER,
        };
    }
}
