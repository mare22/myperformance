<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/** Strava sport_type families, verbatim names. */
final class Sports
{
    /** The `runs` alias. */
    public const RUNS = ['Run', 'TrailRun', 'VirtualRun'];

    /** Every sport on foot: the only ones where pace, GAP and decoupling are figures at all. */
    public const FOOT = ['Run', 'TrailRun', 'VirtualRun', 'Walk', 'Hike'];

    /** The `strength` alias. */
    public const GYM = ['WeightTraining', 'Workout', 'Crossfit', 'HighIntensityIntervalTraining', 'Yoga', 'Pilates'];

    public static function isRun(?string $sportType): bool
    {
        return in_array($sportType, self::RUNS, true);
    }

    public static function isFoot(?string $sportType): bool
    {
        return in_array($sportType, self::FOOT, true);
    }
}
