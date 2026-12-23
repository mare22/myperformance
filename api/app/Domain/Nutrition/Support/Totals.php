<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use App\Domain\Training\Analytics\Num;

/**
 * Sums over meal items. A total is known only when every item
 * carries the figure: two of four items without a protein number make the meal's protein unknown,
 * not "what the other two had" (missing is not zero). Ethanol sums what declared it and stays null
 * otherwise (a meal without alcohol says nothing about alcohol).
 */
final class Totals
{
    public const MACROS = ['protein_g', 'carb_g', 'fat_g'];

    /** Every figure a total carries, in the order payloads print them. */
    public const FIGURES = ['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'];

    /** @return array<string, null> */
    public static function empty(): array
    {
        return array_fill_keys(self::FIGURES, null);
    }

    /**
     * @param  iterable<array<string, mixed>>  $items  rows with the FIGURES keys
     * @return array<string, float|null>
     */
    public static function of(iterable $items): array
    {
        $rows = is_array($items) ? $items : iterator_to_array($items, false);
        if ($rows === []) {
            return self::empty();
        }
        $out = [];
        foreach (self::FIGURES as $figure) {
            if ($figure === 'ethanol_g') {
                $drink = array_filter(array_map(fn ($r) => self::num($r[$figure] ?? null), $rows));
                $out[$figure] = $drink === [] ? null : Num::round(array_sum($drink), 1);

                continue;
            }
            $values = array_map(fn ($r) => self::num($r[$figure] ?? null), $rows);
            $out[$figure] = in_array(null, $values, true) ? null : Num::round(array_sum($values), 1);
        }

        return $out;
    }

    /**
     * Sum one figure over rows that all carry it; null as soon as one does not.
     *
     * @param  list<array<string, mixed>|null>  $rows
     */
    public static function sumOrNull(array $rows, string $figure): ?float
    {
        if ($rows === []) {
            return null;
        }
        $sum = 0.0;
        foreach ($rows as $row) {
            $value = $row === null ? null : self::num($row[$figure] ?? null);
            if ($value === null) {
                return null;
            }
            $sum += $value;
        }

        return $sum;
    }

    /**
     * Shares of the energy the macronutrients carry: protein and carbs
     * 4 kcal/g, fat 9, alcohol 7 - the macros' own Atwater energy is the denominator, so an eaten
     * split and a goal split compare. Null when any macro is unknown.
     *
     * @param  array<string, mixed>  $macros
     * @return array<string, float>|null
     */
    public static function split(array $macros): ?array
    {
        $energy = [];
        foreach (['protein_g' => 4.0, 'carb_g' => 4.0, 'fat_g' => 9.0] as $key => $factor) {
            $value = self::num($macros[$key] ?? null);
            if ($value === null) {
                return null;
            }
            $energy[str_replace('_g', '', $key)] = $value * $factor;
        }
        $ethanol = self::num($macros['ethanol_g'] ?? null);
        if ($ethanol) {
            $energy['ethanol'] = $ethanol * 7.0;
        }
        $total = array_sum($energy);
        if ($total <= 0) {
            return null;
        }

        return array_map(fn (float $v) => Num::round($v / $total * 100, 1), $energy);
    }

    public static function num(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;

        return is_finite($f) ? $f : null;
    }
}
