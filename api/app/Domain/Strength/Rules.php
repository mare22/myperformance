<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * The gym module's fixed numbers, in one place.
 * Every one ships on the wire where a screen needs it; no screen restates one.
 */
final class Rules
{
    /**
     * The main lifts a gym board writes percentages for, by catalogue id (the identity), in card
     * order. A lift has a card only when the user has a weighed set or a tested max for it.
     */
    public const KEY_LIFTS = [
        'Back_Squat',
        'Barbell_Deadlift',
        'Standing_Military_Press',
        'Barbell_Bench_Press_-_Medium_Grip',
        'Front_Squat_Clean_Grip',
    ];

    /** The percentage table under a one-rep max: 40 .. 100 % in 5 % steps. */
    public const PERCENT_MIN = 40;

    public const PERCENT_MAX = 100;

    public const PERCENT_STEP = 5;

    /** The percentages are rounded to the nearest 2,5 kg (a pair of 1,25 kg plates), halves up. */
    public const ROUND_STEP_KG = 2.5;

    /** Plates per side of a standard bar, for a barbell lift's percentage rows. Arithmetic, not a model. */
    public const BAR_KG = 20.0;

    public const PLATES_KG = [25.0, 20.0, 15.0, 10.0, 5.0, 2.5, 1.25];

    /** "Heavy": a working set or a test at this share of the card's one-rep max or more. */
    public const HEAVY_PCT = 80.0;

    /** The maintenance window: one heavy set a week holds strength (Spiering 2021; Ronnestad 2010). */
    public const MAINTENANCE_DAYS = 7;

    /** Fractional set counting per muscle (Pelland et al. 2026): primary 1.0, secondary 0.5. */
    public const PRIMARY_SETS = 1.0;

    public const SECONDARY_SETS = 0.5;

    /** Weekly sets per muscle: under 2 is "under", 2 to 5.5 "held", 6 and more "over". */
    public const COVERAGE_UNDER = 2.0;

    public const COVERAGE_OVER = 6.0;

    /** free-exercise-db's 17 muscles, head to toe. */
    public const MUSCLES = [
        'neck', 'traps', 'shoulders', 'chest', 'biceps', 'triceps', 'forearms',
        'lats', 'middle back', 'lower back', 'abdominals', 'glutes', 'abductors',
        'adductors', 'quadriceps', 'hamstrings', 'calves',
    ];

    /** The five patterns the weekly ledger has a row for. */
    public const LEDGER_PATTERNS = ['cucanj', 'kuk', 'potisak', 'vuca', 'trup'];

    /** Typo detectors, set far above anything a person writes. */
    public const WEIGHT_KG_MAX = 500.0;

    public const REPS_MAX = 500;

    public const SECONDS_MAX = 7200.0;

    public const DISTANCE_M_MAX = 100000.0;

    public const BODY_MASS_MAX = 300.0;

    public const MAX_EXERCISES = 40;

    public const MAX_SETS = 60;

    public const SENTENCE_MAX = 4000;

    public const NOTE_MAX = 1000;

    /** @return list<int> 40, 45 .. 100 */
    public static function percentSteps(): array
    {
        return range(self::PERCENT_MIN, self::PERCENT_MAX, self::PERCENT_STEP);
    }

    /** The coverage band of a week's set count for one muscle; null = not known (no costed session). */
    public static function coverageState(?float $sets): string
    {
        if ($sets === null || $sets <= 0) {
            return 'none';
        }
        if ($sets < self::COVERAGE_UNDER) {
            return 'under';
        }

        return $sets < self::COVERAGE_OVER ? 'held' : 'over';
    }
}
