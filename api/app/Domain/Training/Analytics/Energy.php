<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The daily energy goal:
 * training energy per day, gross and net of the base it overlaps, how much of
 * it a day's goal may claim, resting metabolism by Mifflin-St Jeor, the base day (the user's
 * own figure wins over the estimate), macro targets and what is left.
 *
 * Every estimate ships its range (Mifflin-St Jeor misses by over 10 % for one adult in five).
 * Prose is not made here: this returns keys and numbers for the API to word (`scale`, `reason`,
 * `caveats`, `not_computable`).
 *
 * `$settings` is the user's nutrition settings (Nutrition\Goals::settings()):
 * base_kcal, activity_factor, adjustment_kcal, net_of_resting, training_credit,
 * training_credit_pct, macros {mode, protein_g_per_kg, fat_g_per_kg, percent {protein, fat, carb}}.
 * Numbers in it may be typed text with a decimal comma.
 */
final class Energy
{
    /** Days a trailing training credit averages over, today included. */
    public const TRAILING_DAYS = 7;

    /** Mifflin-St Jeor's error bar, shipped as low/high beside every estimate. */
    public const BMR_UNCERTAINTY = 0.10;

    /** FAO/WHO light occupation, training excluded (it is added separately). */
    public const DEFAULT_ACTIVITY_FACTOR = 1.4;

    /** A kilogram of body mass as energy: a convention that over-predicts loss over months. */
    public const KCAL_PER_KG_MASS = 7700.0;

    public const KCAL_PER_G = ['protein_g' => 4.0, 'carb_g' => 4.0, 'fat_g' => 9.0];

    public const MACROS = ['protein_g', 'carb_g', 'fat_g'];

    public const PROTEIN_G_PER_KG = 1.7;

    public const FAT_G_PER_KG = 0.9;

    public const ETHANOL_KEY = 'ethanol_g';

    public const MINUTES_PER_DAY = 1440.0;

    // ------------------------------------------------------------------ training energy

    /**
     * Training energy per local date over an inclusive window, gross and net.
     * Only dates with an activity appear - absent, not zero. A row whose
     * calories have not arrived yet counts in `missing_energy`. Net subtracts the base's
     * per-minute rate for the minutes the session occupied (elapsed, capped at twice moving);
     * `net_kcal` is null when no base rate is given.
     *
     * @param  iterable<array{local_date: string, sport_type: string, calories: float|int|null, moving_time_s: int|float|null, elapsed_time_s: int|float|null, deleted_at?: ?string}>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function expenditure(iterable $rows, string $start, string $end, ?float $baseKcalPerMin = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $day = (string) $row['local_date'];
            if (($row['deleted_at'] ?? null) !== null || $day < $start || $day > $end) {
                continue;
            }
            $out[$day] ??= [
                'date' => $day,
                'gross_kcal' => 0.0,
                'net_kcal' => $baseKcalPerMin !== null ? 0.0 : null,
                'moving_minutes' => 0.0,
                'occupied_minutes' => 0.0,
                'activities' => 0,
                'missing_energy' => 0,
                'by_sport' => [],
            ];
            $entry = &$out[$day];
            $entry['activities']++;
            if (($row['calories'] ?? null) === null) {
                $entry['missing_energy']++;
                unset($entry);

                continue;
            }
            $moving = (float) ($row['moving_time_s'] ?? 0);
            $elapsed = (float) ($row['elapsed_time_s'] ?? 0);
            $occupied = $moving ? min(max($moving, $elapsed), $moving * 2) : $elapsed;
            $minutes = $occupied / 60.0;
            $gross = (float) $row['calories'];
            $entry['gross_kcal'] += $gross;
            $entry['moving_minutes'] += $moving / 60.0;
            $entry['occupied_minutes'] += $minutes;
            if ($baseKcalPerMin === null) {
                $net = $gross;
            } else {
                $net = max(0.0, $gross - $baseKcalPerMin * $minutes);
                $entry['net_kcal'] += $net;
            }
            $sport = (string) $row['sport_type'];
            $entry['by_sport'][$sport] = Num::round(($entry['by_sport'][$sport] ?? 0.0) + $net, 1);
            unset($entry);
        }
        foreach ($out as &$entry) {
            $entry['gross_kcal'] = Num::round($entry['gross_kcal'], 1);
            $entry['moving_minutes'] = Num::round($entry['moving_minutes'], 1);
            $entry['occupied_minutes'] = Num::round($entry['occupied_minutes'], 1);
            if ($entry['net_kcal'] !== null) {
                $entry['net_kcal'] = Num::round($entry['net_kcal'], 1);
            }
        }
        unset($entry);

        return $out;
    }

    /**
     * How much training energy each day's goal may claim: `same_day`
     * credits that day's sessions; `trailing_7` the mean of the last seven days. Every figure
     * is on the same scale as `kcal` (averaged, then times `pct`, floored at 0). `scale` is
     * `day` or `trailing_7_mean`; `days_with_training` counts the days that contributed.
     *
     * @param  list<string>  $days
     * @param  array<string, array<string, mixed>>  $spend  expenditure()'s answer
     * @return array<string, array<string, mixed>>
     */
    public static function credited(array $days, array $spend, string $mode = 'same_day', float $pct = 1.0): array
    {
        $factor = max(0.0, $pct);
        $out = [];
        foreach ($days as $day) {
            if ($mode === 'trailing_7') {
                $found = [];
                for ($i = 0; $i < self::TRAILING_DAYS; $i++) {
                    $d = self::shift($day, -$i);
                    if (isset($spend[$d])) {
                        $found[] = $spend[$d];
                    }
                }
                $kcal = Num::pySum(array_map(self::net(...), $found)) / self::TRAILING_DAYS;
                $gross = Num::pySum(array_map(self::gross(...), $found)) / self::TRAILING_DAYS;
                $activities = array_sum(array_map(static fn (array $e) => $e['activities'], $found));
                $missing = array_sum(array_map(static fn (array $e) => $e['missing_energy'], $found));
                $bySport = [];
                foreach ($found as $e) {
                    foreach ($e['by_sport'] as $sport => $val) {
                        $bySport[$sport] = ($bySport[$sport] ?? 0.0) + $val;
                    }
                }
                $bySport = array_map(static fn ($v) => $v / self::TRAILING_DAYS, $bySport);
                $scale = 'trailing_7_mean';
                $contributing = count($found);
            } else {
                $entry = $spend[$day] ?? null;
                $kcal = $entry ? self::net($entry) : 0.0;
                $gross = self::gross($entry);
                $activities = $entry ? $entry['activities'] : 0;
                $missing = $entry ? $entry['missing_energy'] : 0;
                $bySport = $entry ? $entry['by_sport'] : [];
                $scale = 'day';
                $contributing = $entry ? 1 : 0;
            }
            $out[$day] = [
                'kcal' => Num::round($kcal * $factor, 1),
                'gross_kcal' => Num::round($gross * $factor, 1),
                'mode' => $mode,
                'pct' => $factor,
                'scale' => $scale,
                'days_with_training' => $contributing,
                'activities' => $activities,
                'missing_energy' => $missing,
                'by_sport' => array_map(static fn ($v) => Num::round($v * $factor, 1), $bySport),
            ];
        }

        return $out;
    }

    /** @param array<string, mixed>|null $entry */
    private static function net(?array $entry): float
    {
        if (! $entry) {
            return 0.0;
        }
        $value = $entry['net_kcal'] ?? null;

        return (float) ($value ?? (($entry['gross_kcal'] ?? null) ?: 0.0));
    }

    /** @param array<string, mixed>|null $entry */
    private static function gross(?array $entry): float
    {
        return (float) (($entry ?? [])['gross_kcal'] ?? 0.0 ?: 0.0);
    }

    /**
     * The base's per-minute rate training is netted at, or null (no base, or netting off).
     *
     * @param  array<string, mixed>  $base  baseEnergy()'s answer
     * @param  array<string, mixed>  $settings
     */
    public static function baseKcalPerMinute(array $base, array $settings): ?float
    {
        if (! Num::truthy($base['kcal'] ?? null) || ! Num::truthy($settings['net_of_resting'] ?? true)) {
            return null;
        }

        return (float) $base['kcal'] / self::MINUTES_PER_DAY;
    }

    /**
     * The training-credit mode and share from settings (a deliberate 0 % is kept, not defaulted).
     *
     * @param  array<string, mixed>  $settings
     * @return array{mode: string, pct: float}
     */
    public static function trainingCredit(array $settings): array
    {
        $mode = Num::truthy($settings['training_credit'] ?? null) ? (string) $settings['training_credit'] : 'same_day';
        $pct = Num::toFloat($settings['training_credit_pct'] ?? null);

        return ['mode' => $mode, 'pct' => $pct ?? 1.0];
    }

    // ------------------------------------------------------------------ the goal

    /** Whole years on `$today`, from an exact birth date (Y-m-d), else from the birth year. */
    public static function age(mixed $birthDate, mixed $birthYear, string $today): ?int
    {
        $now = new DateTimeImmutable(substr($today, 0, 10), new DateTimeZone('UTC'));
        if (Num::truthy($birthDate) && is_string($birthDate)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDate, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $y = (int) $m[1];
            $md = sprintf('%02d-%02d', (int) $m[2], (int) $m[3]);

            return (int) $now->format('Y') - $y - ($now->format('m-d') < $md ? 1 : 0);
        }
        if (! Num::truthy($birthYear)) {
            return null;
        }

        return (int) $now->format('Y') - (int) $birthYear;
    }

    /**
     * Resting metabolism by Mifflin-St Jeor, with its +-10 % range; null kcal (and the missing
     * inputs named) when weight, height or age is unknown. Sex is read by its first letter
     * (anything but M is the female offset; unknown is M).
     *
     * @return array{kcal: ?int, low: ?int, high: ?int, formula: string, missing: list<string>}
     */
    public static function bmr(mixed $weightKg, mixed $heightCm, ?int $age, ?string $sex): array
    {
        $missing = [];
        foreach (['weight_kg' => $weightKg, 'height_cm' => $heightCm, 'birth_date' => $age] as $name => $value) {
            if (! Num::truthy($value)) {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            return ['kcal' => null, 'low' => null, 'high' => null, 'formula' => 'mifflin_st_jeor', 'missing' => $missing];
        }
        $letter = $sex !== null && $sex !== '' ? mb_substr(mb_strtoupper($sex), 0, 1) : 'M';
        $offset = $letter === 'M' ? 5.0 : -161.0;
        $kcal = 10.0 * (float) $weightKg + 6.25 * (float) $heightCm - 5.0 * $age + $offset;

        return [
            'kcal' => Num::roundInt($kcal),
            'low' => Num::roundInt($kcal * (1 - self::BMR_UNCERTAINTY)),
            'high' => Num::roundInt($kcal * (1 + self::BMR_UNCERTAINTY)),
            'formula' => 'mifflin_st_jeor',
            'missing' => [],
        ];
    }

    /**
     * What a day costs before training, and whose number it is: the user's `base_kcal` wins
     * (source `athlete`), else BMR x activity factor (source `estimate`, with its range).
     *
     * @param  array<string, mixed>  $bmr  bmr()'s answer
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function baseEnergy(array $bmr, array $settings): array
    {
        $factor = Num::toFloat($settings['activity_factor'] ?? null) ?: self::DEFAULT_ACTIVITY_FACTOR;
        $estimate = $bmr['kcal'] === null ? null : Num::roundInt($bmr['kcal'] * $factor);
        $low = $bmr['low'] === null ? null : Num::roundInt($bmr['low'] * $factor);
        $high = $bmr['high'] === null ? null : Num::roundInt($bmr['high'] * $factor);

        $typed = Num::toFloat($settings['base_kcal'] ?? null);
        if ($typed) {
            $own = Num::roundInt($typed);

            return [
                'kcal' => $own, 'source' => 'athlete', 'low' => $own, 'high' => $own,
                'estimate_kcal' => $estimate, 'estimate_low' => $low, 'estimate_high' => $high,
                'activity_factor' => $factor, 'bmr' => $bmr,
            ];
        }

        return [
            'kcal' => $estimate, 'source' => 'estimate', 'low' => $low, 'high' => $high,
            'estimate_kcal' => $estimate, 'estimate_low' => $low, 'estimate_high' => $high,
            'activity_factor' => $factor, 'bmr' => $bmr,
        ];
    }

    /**
     * Grams of each macronutrient for a calorie goal. `g_per_kg` (default): protein and fat
     * anchored to body mass, carbohydrate the remainder (floored at 0, `clamped_kcal` says by
     * how much); `percent`: shares of the goal. `percent` in the answer is the resulting split,
     * an output. `reason` is `no_kcal` or `no_weight` when nothing could be computed.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function macroTargets(?int $kcal, mixed $weightKg, array $settings): array
    {
        $macros = is_array($settings['macros'] ?? null) ? $settings['macros'] : [];
        $mode = Num::truthy($macros['mode'] ?? null) ? (string) $macros['mode'] : 'g_per_kg';
        $weight = Num::toFloat($weightKg);
        $out = ['mode' => $mode, 'protein_g' => null, 'carb_g' => null, 'fat_g' => null, 'percent' => null, 'reason' => null];
        if ($kcal === null) {
            $out['reason'] = 'no_kcal';

            return $out;
        }
        if ($mode === 'percent') {
            $pct = is_array($macros['percent'] ?? null) ? $macros['percent'] : [];
            $p = Num::toFloat($pct['protein'] ?? null) ?: 0.0;
            $f = Num::toFloat($pct['fat'] ?? null) ?: 0.0;
            $c = Num::toFloat($pct['carb'] ?? null) ?: 0.0;
            $out['protein_g'] = Num::roundInt($kcal * $p / 100.0 / self::KCAL_PER_G['protein_g']);
            $out['fat_g'] = Num::roundInt($kcal * $f / 100.0 / self::KCAL_PER_G['fat_g']);
            $out['carb_g'] = Num::roundInt($kcal * $c / 100.0 / self::KCAL_PER_G['carb_g']);
            $out['percent_of_goal'] = ['protein' => $p, 'fat' => $f, 'carb' => $c];
        } else {
            if (! $weight) {
                $out['reason'] = 'no_weight';

                return $out;
            }
            $pPerKg = Num::toFloat($macros['protein_g_per_kg'] ?? null) ?: self::PROTEIN_G_PER_KG;
            $fPerKg = Num::toFloat($macros['fat_g_per_kg'] ?? null) ?: self::FAT_G_PER_KG;
            $protein = Num::roundInt($weight * $pPerKg);
            $fat = Num::roundInt($weight * $fPerKg);
            $carbKcal = $kcal - $protein * self::KCAL_PER_G['protein_g'] - $fat * self::KCAL_PER_G['fat_g'];
            $out['protein_g'] = $protein;
            $out['fat_g'] = $fat;
            $out['carb_g'] = max(0, Num::roundInt($carbKcal / self::KCAL_PER_G['carb_g']));
            if ($carbKcal < 0) {
                $out['clamped_kcal'] = Num::roundInt(-$carbKcal);
            }
            $out['per_kg'] = ['protein' => $pPerKg, 'fat' => $fPerKg, 'weight_kg' => $weight];
        }

        $total = Num::pySum(array_map(static fn (string $m) => ($out[$m] ?: 0) * self::KCAL_PER_G[$m], self::MACROS));
        $basisKcal = $total ?: $kcal;
        $percent = null;
        if ($basisKcal) {
            $percent = [];
            foreach (self::MACROS as $m) {
                $percent[str_replace('_g', '', $m)] = Num::roundInt(($out[$m] ?: 0) * self::KCAL_PER_G[$m] / $basisKcal * 100);
            }
        }
        $out['percent'] = $percent;
        $out['macro_kcal'] = Num::roundInt($total);

        return $out;
    }

    /**
     * One day's calorie and macro goal and what is left of it.
     * `$training` is credited()'s entry for the day; without it there is no goal
     * (`not_computable` = `no_training`), as there is none without a base (`no_base`).
     * `$totals` is what was eaten ({kcal, protein_g, carb_g, fat_g, ethanol_g}); a missing
     * total leaves its `remaining` null, never a full day's deficit.
     *
     * @param  array<string, mixed>  $base  baseEnergy()'s answer
     * @param  array<string, mixed>|null  $training
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    public static function dailyTarget(
        string $day,
        array $base,
        ?array $training,
        mixed $weightKg,
        array $settings,
        array $totals = [],
        int $unparsed = 0,
    ): array {
        $adjustment = (int) (Num::toFloat($settings['adjustment_kcal'] ?? null) ?: 0);

        $notComputable = null;
        if ($base['kcal'] === null) {
            $notComputable = 'no_base';
        } elseif ($training === null) {
            $notComputable = 'no_training';
        }
        $trainKcal = $training === null ? null : Num::toFloat($training['kcal'] ?? null);
        $kcal = null;
        if ($notComputable === null) {
            $kcal = Num::roundInt($base['kcal'] + ($trainKcal ?: 0.0) + $adjustment);
        }
        $macros = self::macroTargets($kcal, $weightKg, $settings);
        $remaining = self::remaining($kcal, $macros, $totals, $unparsed);

        $caveats = [];
        if ($training !== null) {
            if ($trainKcal) {
                $caveats[] = 'training_is_device_estimate';
                if (Num::truthy($settings['net_of_resting'] ?? true)) {
                    $caveats[] = 'training_netted';
                }
            }
            if (Num::truthy($training['missing_energy'] ?? null)) {
                $caveats[] = 'training_missing_energy';
            }
        }
        if (Num::truthy($macros['clamped_kcal'] ?? null)) {
            $caveats[] = 'carbs_clamped';
        }
        if ($base['source'] === 'estimate') {
            $caveats[] = 'base_is_estimate';
        }
        if ($unparsed) {
            $caveats[] = 'meals_not_costed';
        }
        if (Num::truthy($totals[self::ETHANOL_KEY] ?? null)) {
            $caveats[] = 'alcohol_outside_macros';
        }

        return [
            'date' => $day,
            'kcal' => $kcal,
            'not_computable' => $notComputable,
            'source' => $base['source'],
            'base' => $base,
            'training' => $training ?? ['kcal' => null, 'mode' => null],
            'adjustment_kcal' => $adjustment,
            'macros' => $macros,
            'remaining' => $remaining,
            'caveats' => $caveats,
        ];
    }

    /**
     * What is left of the goal, or null where either side is unknown; `upper_bound` when some
     * of the day is not costed yet.
     *
     * @param  array<string, mixed>  $macros
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    public static function remaining(?int $kcal, array $macros, array $totals, int $unparsed): array
    {
        $sub = static fn ($target, $eaten) => $target === null || $eaten === null
            ? null : Num::round((float) $target - (float) $eaten, 1);

        return [
            'kcal' => $sub($kcal, $totals['kcal'] ?? null),
            'protein_g' => $sub($macros['protein_g'] ?? null, $totals['protein_g'] ?? null),
            'carb_g' => $sub($macros['carb_g'] ?? null, $totals['carb_g'] ?? null),
            'fat_g' => $sub($macros['fat_g'] ?? null, $totals['fat_g'] ?? null),
            'upper_bound' => (bool) $unparsed,
            'qualified_by_unparsed' => $unparsed,
        ];
    }

    private static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable(substr($day, 0, 10), new DateTimeZone('UTC')))->modify("{$days} days")->format('Y-m-d');
    }
}
