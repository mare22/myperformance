<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Catalogue;

/**
 * One food read from an open dataset, before it is written as a shared row: composition per 100 g
 * (a nutrient the dataset does not state is null, never 0), its names, provenance and portions.
 * junk() says why a row is left out, as a stable code the report counts.
 */
final class CatalogueRow
{
    /** Composition per 100 g, in the foods table's columns. */
    public const NUTRIENTS = ['kcal', 'protein_g', 'carb_g', 'fat_g', 'saturated_fat_g', 'fiber_g', 'sugar_g', 'salt_g', 'ethanol_g'];

    /**
     * @param  array<string, float|null>  $per100  keyed by NUTRIENTS
     * @param  list<string>  $aliases  words (slugged when written)
     * @param  list<array{unit: string, grams: float, note: ?string, external_id: ?string}>  $portions
     */
    public function __construct(
        public readonly string $dataset,
        public readonly string $externalId,
        public readonly string $version,
        public readonly string $name,
        public readonly array $per100,
        public readonly string $source,
        public readonly string $sourceNote,
        public readonly string $licence,
        public readonly string $attribution,
        public readonly ?string $nameEn = null,
        public readonly ?string $nameOriginal = null,
        public readonly ?string $language = null,
        public readonly ?string $brand = null,
        public readonly ?string $barcode = null,
        public readonly array $aliases = [],
        public readonly array $portions = [],
    ) {}

    /** The key a shared catalogue row is stored under: never a word, so it never names a food by itself. */
    public function key(): string
    {
        $prefix = $this->dataset === 'usda_fdc' ? 'fdc' : $this->dataset;

        return mb_substr("{$prefix}-".preg_replace('/[^A-Za-z0-9]+/', '-', $this->externalId), 0, 128);
    }

    /**
     * Whether a name can be read in the app's languages (Serbian, English): at least two Latin or
     * Cyrillic letters, and no more letters of another script than of those (`7UP` and `Plazma`
     * are names; `ه`, `355`, a barcode or a name in Chinese, Arabic or Greek are not).
     */
    public static function readableName(?string $name): bool
    {
        $name = (string) $name;
        $ours = preg_match_all('/[\p{Latin}\p{Cyrillic}]/u', $name);
        $letters = preg_match_all('/\p{L}/u', $name);

        return $ours >= 2 && $ours >= $letters - $ours;
    }

    /**
     * Why this row is not imported, or null: no name (or none that reads in Serbian or English),
     * no energy, energy over $maxKcal per 100 g,
     * a negative or impossible figure (a macro over 100 g, protein + carbohydrate + fat + alcohol
     * over 105 g per 100 g), everything zero (when $zeroIsJunk: a crowd-sourced product with
     * nothing filled in; a curated table's water or salt really is zero), or no energy stated
     * while the macros carry some.
     */
    public function junk(float $maxKcal = 950.0, bool $zeroIsJunk = true): ?string
    {
        if (trim($this->name) === '' || ! self::readableName($this->name)) {
            return 'no_name';
        }
        $kcal = $this->per100['kcal'] ?? null;
        if ($kcal === null) {
            return 'no_energy';
        }
        foreach (self::NUTRIENTS as $n) {
            $v = $this->per100[$n] ?? null;
            if ($v !== null && (! is_finite($v) || $v < 0)) {
                return 'negative';
            }
            if ($v !== null && $n !== 'kcal' && $v > 100) {
                return 'over_100g';
            }
        }
        if ($kcal > $maxKcal) {
            return 'kcal_over_'.(int) $maxKcal;
        }
        $p = $this->per100['protein_g'] ?? null;
        $c = $this->per100['carb_g'] ?? null;
        $f = $this->per100['fat_g'] ?? null;
        $a = $this->per100['ethanol_g'] ?? null;
        if (($p ?? 0) + ($c ?? 0) + ($f ?? 0) + ($a ?? 0) > 105) {
            return 'macros_over_105g';
        }
        if ($zeroIsJunk && $kcal == 0 && ($p ?? 0) == 0 && ($c ?? 0) == 0 && ($f ?? 0) == 0 && ($a ?? 0) == 0) {
            return 'all_zero';
        }
        $implied = ($p ?? 0) * 4 + ($c ?? 0) * 4 + ($f ?? 0) * 9 + ($a ?? 0) * 7;
        if ($kcal == 0 && $implied > 20) {
            return 'energy_missing';
        }

        return null;
    }

    /**
     * Stated energy against the macros' own (Atwater, alcohol 7 kcal/g), as FoodWrites keeps it:
     * something to say only past 25 %.
     *
     * @return array<string, float>|null
     */
    public function energyCheck(): ?array
    {
        $kcal = $this->per100['kcal'] ?? null;
        $p = $this->per100['protein_g'] ?? null;
        $c = $this->per100['carb_g'] ?? null;
        $f = $this->per100['fat_g'] ?? null;
        if ($kcal === null || $kcal <= 0 || $p === null || $c === null || $f === null) {
            return null;
        }
        $implied = $p * 4 + $c * 4 + $f * 9 + ($this->per100['ethanol_g'] ?? 0) * 7;
        $off = abs($kcal - $implied) / $kcal;

        return $off <= 0.25 ? null : ['stated_kcal' => round($kcal, 1), 'implied_kcal' => round($implied, 1), 'off_by_pct' => round($off * 100, 1)];
    }

    /** A number read from a dataset: null when absent or unreadable, never 0 for "not stated". */
    public static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        $text = str_replace(',', '.', trim((string) $value));

        return is_numeric($text) && is_finite((float) $text) ? (float) $text : null;
    }

    /** Two decimals, as the pantry stores composition. */
    public static function round(?float $value, int $digits = 2): ?float
    {
        return $value === null ? null : round($value, $digits);
    }
}
