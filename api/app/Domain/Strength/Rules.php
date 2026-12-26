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

    /*
    | The Strength page (Payloads\OverviewPayload, Payloads\ProgressPayload). Each number says
    | whether it rests on evidence or is a judgement; the judgements are cut-offs to be tuned
    | against a real history, not findings.
    */

    /**
     * The page's muscles by group, in the order it lists them (the same seventeen as MUSCLES,
     * which runs head to toe). Judgement: how a gym-goer groups them, not anatomy.
     */
    public const MUSCLE_GROUPS = [
        'legs' => ['quadriceps', 'hamstrings', 'glutes', 'calves', 'adductors', 'abductors'],
        'core' => ['abdominals', 'lower back'],
        'back' => ['lats', 'middle back', 'traps', 'neck'],
        'chest_shoulders' => ['chest', 'shoulders'],
        'arms' => ['biceps', 'triceps', 'forearms'],
    ];

    /**
     * An estimated one-rep max, kg x 36 / (37 - reps) (Brzycki's formula), is made only from sets
     * of up to this many repetitions. Evidence: a 2008 study of the bench press, where such
     * estimates held up to about ten repetitions.
     */
    public const EST_MAX_REPS = 10;

    /**
     * The window "recent" is read in: the direction of an exercise compares the last 42 days with
     * the 42 before them, the estimate line is the best of the 42 days ending at each session and
     * breaks after a longer gap, its headline and a new record last 42 days, and the capacity a
     * hard set is judged against is the best of 42 days (see HARD_PEAK_PCT for a single in them).
     * Judgement: a five-week block with its deload.
     */
    public const WINDOW_DAYS = 42;

    /**
     * The long look back: which exercises are regular, the sessions whose bests an unweighed set
     * is judged against, the muscles pinned before the user chose. Judgement: half a year.
     */
    public const HISTORY_DAYS = 182;

    /** A direction needs this many sessions in each window; "down" needs more in the last one. Judgement. */
    public const DIRECTION_MIN_SESSIONS = 2;

    public const DIRECTION_MIN_SESSIONS_DOWN = 3;

    /** Up: the estimate rose by this share. Judgement. */
    public const UP_PCT = 2.5;

    /**
     * Down: the estimate, and the weight at a repetition count done in both windows, fell by this
     * share. Evidence: a one-rep max test repeats to within about 4.2 % (the median variation in
     * Grgic 2020), so a smaller drop is noise.
     */
    public const DOWN_PCT = 5.0;

    /**
     * A weighed set of more than EST_MAX_REPS repetitions (or of an added-load exercise) against
     * the best one before: up with one more repetition at its weight, or more weight with at most
     * REPS_SLACK fewer; down with REPS_SLACK fewer at its weight, or KG_DOWN_PCT less weight
     * without more repetitions. Judgement.
     */
    public const REPS_UP = 1;

    public const REPS_SLACK = 2;

    public const KG_DOWN_PCT = 5.0;

    /** Unweighed repetitions: up with REPS_UP more; down with REPS_SLACK or this share fewer, the larger. Judgement. */
    public const REPS_DOWN_PCT = 10.0;

    /** A hold: up by 5 s or 5 %, down by 10 s or 10 %, the larger of each pair. Judgement. */
    public const TIME_UP_S = 5.0;

    public const TIME_UP_PCT = 5.0;

    public const TIME_DOWN_S = 10.0;

    public const TIME_DOWN_PCT = 10.0;

    /** A carry: this share more or fewer metres at the same weight. Judgement. */
    public const CARRY_PCT = 10.0;

    /** A regular exercise: this many sessions in HISTORY_DAYS, or the smaller number in the last four weeks. Judgement. */
    public const REGULAR_SESSIONS = 5;

    public const REGULAR_RECENT_SESSIONS = 2;

    public const REGULAR_RECENT_DAYS = 28;

    /**
     * A hard set ("teška serija") is one near the limit. With a logged RPE: this or more.
     * Judgement: on the repetitions-in-reserve scale a six is about four repetitions left, the
     * same line as HARD_REPS_LEFT.
     */
    public const HARD_RPE = 6.0;

    /**
     * Without an RPE, a weighed set is hard when at most this many more repetitions were possible
     * at its weight, judged from the capacity kg x (1 + reps / CAPACITY_REPS) (Epley's formula,
     * repetitions past CAPACITY_REPS counting as that many) of the best set of the last
     * WINDOW_DAYS (a single or a double of an earlier day cut, see HARD_PEAK_PCT). Judgement; the
     * capacity is a filter and is never shown.
     */
    public const HARD_REPS_LEFT = 4;

    public const CAPACITY_REPS = 30;

    /**
     * A set of more than HARD_PEAK_REPS repetitions is judged against the singles and doubles of
     * earlier days at HARD_PEAK_PCT of their capacity: one all-out single is a peak, and how many
     * repetitions a share of it allows differs much from person to person. Counted in full, one
     * test of the maximum left WINDOW_DAYS of ordinary heavy work without a hard set. The price:
     * for those days the line is looser than HARD_REPS_LEFT for whoever could repeat the test on
     * any day. A judged single or double keeps the full capacity, so that the singles of a ramp
     * and of technique work stay easy. Judgement.
     */
    public const HARD_PEAK_REPS = 2;

    public const HARD_PEAK_PCT = 90.0;

    /**
     * An unweighed set, a hold or an unweighed carry is hard at this share of the typical best of
     * HISTORY_DAYS: the median of the sessions' bests (a session's most repetitions in one set,
     * its longest hold at that weight or more, its farthest carry). The median, because one odd
     * set must not decide: a day's total written as a single set, or one test of the maximum,
     * would otherwise leave every ordinary set of the following HISTORY_DAYS short of hard. A
     * weighed carry is hard at HARD_CARRY_KG_PCT of the heaviest in HISTORY_DAYS. Judgement.
     */
    public const HARD_SHARE_PCT = 70.0;

    public const HARD_CARRY_KG_PCT = 80.0;

    /** A muscle's ring and meter are full at this many hard sets in one day. Judgement. */
    public const FULL_SETS = 6;

    /**
     * A muscle is fresh up to FRESH_DAYS after its last hard set, fading up to FADING_DAYS, stale
     * after. Judgement; a week is also the dose that holds strength (MAINTENANCE_DAYS).
     */
    public const FRESH_DAYS = 7;

    public const FADING_DAYS = 14;

    /** How many muscles the page shows as rings. Judgement: what fits one row of a phone. */
    public const MAX_PINS = 5;

    /** The "new records" strip holds at most this many, one per exercise. Judgement. */
    public const NEW_RECORDS_MAX = 10;

    /** An exercise's chart holds this many days; the ranges its switch offers (days) and the one it opens on. Judgement. */
    public const CHART_DAYS = 365;

    public const CHART_RANGES = [28, 84, 182, 365];

    public const CHART_DEFAULT_RANGE = 182;

    /** A list row says "5 days ago" up to this age and a date after it. Judgement. */
    public const DATE_AFTER_DAYS = 60;

    /** Earlier sessions on the exercise screen, a page at a time. */
    public const PROGRESS_PAGE = 10;

    public const PROGRESS_PAGE_MAX = 50;

    /**
     * An added-load exercise is done with the body's own weight, so a logged weight sits on top of
     * body mass: no one-rep max is estimated from it, its weighed sets are read by kilograms and
     * repetitions, its unweighed sets by repetitions. It is one whose equipment (the catalogue's,
     * or the user's own entry) is ADDED_LOAD_EQUIPMENT, or one of the catalogue ids of
     * ADDED_LOAD, which the catalogue files under other equipment. Judgement: the list is the
     * catalogue's pull-ups, chin-ups, muscle-ups, dips, push-ups and back extensions.
     */
    public const ADDED_LOAD_EQUIPMENT = 'body only';

    public const ADDED_LOAD = [
        'Weighted_Pull_Ups', 'Band_Assisted_Pull-Up', 'Gironda_Sternum_Chins', 'Mixed_Grip_Chin', 'One_Arm_Chin-Up',
        'Side_To_Side_Chins', 'Scapular_Pull-Up', 'Muscle_Up', 'Kipping_Muscle_Up',
        'Dips_-_Chest_Version', 'Parallel_Bar_Dip', 'Ring_Dips', 'Weighted_Bench_Dip',
        'Decline_Push-Up', 'Suspended_Push-Up', 'Push-Ups_With_Feet_On_An_Exercise_Ball', 'Plyo_Kettlebell_Pushups',
        'Hyperextensions_Back_Extensions',
    ];

    /** An unweighed set of an exercise with this equipment is a band set: its resistance is not on file, so it has no direction. */
    public const BAND_EQUIPMENT = 'bands';

    /**
     * An exercise that takes no muscle near its limit gives none a hard set, however long it was
     * held or however far it went. A stretch is one by its pattern (the catalogue's, which a book
     * entry carries too). Cardio has no pattern of its own: the catalogue files a treadmill, a
     * bike or a rower under the leg patterns beside the lifts, and tells them apart only by its
     * category. Both stay exercises like any other everywhere else. Judgement.
     */
    public const NO_HARD_SET_PATTERNS = ['istezanje'];

    public const NO_HARD_SET_CATEGORIES = ['cardio'];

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

    /** Whether an exercise's sets can count for its muscles at all (HardSets): not a stretch, not cardio. */
    public static function trainsMuscles(?string $pattern, ?string $category): bool
    {
        return ! in_array($pattern, self::NO_HARD_SET_PATTERNS, true) && ! in_array($category, self::NO_HARD_SET_CATEGORIES, true);
    }

    /** Whether a movement of the exercise index is an added-load exercise (see ADDED_LOAD). */
    public static function addedLoad(?string $equipment, ?string $catalogueId): bool
    {
        return $equipment === self::ADDED_LOAD_EQUIPMENT || ($catalogueId !== null && in_array($catalogueId, self::ADDED_LOAD, true));
    }

    /** @return array<string, string> muscle => its group, in the page's order */
    public static function muscleGroups(): array
    {
        $out = [];
        foreach (self::MUSCLE_GROUPS as $group => $muscles) {
            foreach ($muscles as $muscle) {
                $out[$muscle] = $group;
            }
        }

        return $out;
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
