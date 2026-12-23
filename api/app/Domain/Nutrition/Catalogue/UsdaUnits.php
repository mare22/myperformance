<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Catalogue;

/**
 * A USDA household measure ("1 cup, chopped = 160 g", "1 large = 50 g", "1 fl oz = 31 g") as a
 * pantry portion: a Serbian unit word and the grams in one of it. Weights (oz, lb) need no
 * portion and odd measures (cubic inch, a can size code) are left out; fluid ounces and
 * millilitres become the food's `ml` portion, its density (grams per ml), which the pantry uses
 * for ml and l. A yield from a pound ("unit (yield from 1 lb ready-to-cook chicken)", "piece,
 * cooked (yield from 1 lb raw meat)": what a pound bought gives, not one piece) is left out too -
 * read as `kom` it made a 57 g chicken breast; one chop or steak cooked from one raw stays. The
 * dataset's own wording is kept as the portion's note.
 */
final class UsdaUnits
{
    /** English measure word (first word of the modifier in SR Legacy) => Serbian unit. */
    private const UNITS = [
        'cup' => 'šolja', 'cups' => 'šolja',
        'tbsp' => 'kašika', 'tablespoon' => 'kašika', 'tablespoons' => 'kašika',
        'tsp' => 'kašičica', 'teaspoon' => 'kašičica', 'teaspoons' => 'kašičica',
        'slice' => 'kriška', 'slices' => 'kriška', 'wedge' => 'kriška',
        'piece' => 'kom', 'pieces' => 'kom', 'item' => 'kom', 'each' => 'kom', 'unit' => 'kom', 'whole' => 'kom',
        'egg' => 'kom', 'fruit' => 'kom', 'muffin' => 'kom', 'bagel' => 'kom', 'roll' => 'kom', 'biscuit' => 'kom',
        'doughnut' => 'kom', 'pancake' => 'kom', 'tortilla' => 'kom', 'sandwich' => 'kom', 'cake' => 'kom',
        'cookie' => 'kom', 'cracker' => 'kom', 'pie' => 'kom', 'pizza' => 'kom', 'nut' => 'kom', 'kernel' => 'kom',
        'large' => 'veliki komad', 'medium' => 'srednji komad', 'small' => 'mali komad',
        'serving' => 'porcija', 'portion' => 'porcija', 'nlea serving' => 'porcija', 'racc' => 'porcija',
        'fillet' => 'file', 'steak' => 'odrezak', 'chop' => 'kotlet', 'breast' => 'prsa', 'drumstick' => 'batak',
        'thigh' => 'karabatak', 'wing' => 'krilce', 'leaf' => 'list', 'leaves' => 'list', 'head' => 'glavica',
        'clove' => 'čen', 'ear' => 'klip', 'link' => 'kobasica', 'patty' => 'pljeskavica', 'bar' => 'štanglica',
        'can' => 'konzerva', 'jar' => 'tegla', 'package' => 'pakovanje', 'pkg' => 'pakovanje', 'container' => 'pakovanje',
        'packet' => 'kesica', 'scoop' => 'merica', 'stalk' => 'stabljika', 'spear' => 'stabljika', 'sprig' => 'grančica',
        'strip' => 'traka', 'bunch' => 'veza', 'pod' => 'mahuna',
    ];

    /** Millilitres in one fluid measure, for the density portion. */
    private const FLUID = ['fl oz' => 29.5735, 'milliliter' => 1.0, 'ml' => 1.0];

    /**
     * @return array{unit: string, grams: float, note: string}|null grams in ONE of the unit
     */
    public static function portion(?float $amount, ?string $unitName, ?string $modifier, ?string $description, ?float $gramWeight): ?array
    {
        if ($gramWeight === null || $gramWeight <= 0) {
            return null;
        }
        $amount = $amount !== null && $amount > 0 ? $amount : 1.0;
        $unitName = mb_strtolower(trim((string) $unitName));
        $modifier = trim((string) $modifier);
        if (self::poundYield($modifier.' '.(string) $description)) {
            return null;
        }
        $word = $unitName;
        if ($word === '' || $word === 'undetermined' || $word === 'quantity not specified') {
            // SR Legacy keeps the measure in the modifier: "cup, chopped", "large", "fl oz", "slice (1 oz)"
            $word = mb_strtolower(trim((string) preg_split('/[,(]/', $modifier !== '' ? $modifier : (string) $description)[0]));
        }
        $word = trim((string) preg_replace('/\s+/', ' ', $word));
        $words = [$unitName === '' || $unitName === 'undetermined' ? '' : $unitName, $modifier, (string) $description];
        $note = trim(self::amountText($amount).' '.implode(', ', array_values(array_filter(array_unique($words), fn ($w) => $w !== ''))));

        if (isset(self::FLUID[$word])) {
            $density = $gramWeight / ($amount * self::FLUID[$word]);

            return $density >= 0.3 && $density <= 2.0 ? ['unit' => 'ml', 'grams' => round($density, 3), 'note' => $note] : null;
        }
        $unit = self::UNITS[$word] ?? null;
        if ($unit === null) {
            return null;
        }

        return ['unit' => $unit, 'grams' => round($gramWeight / $amount, 1), 'note' => $note];
    }

    /**
     * A food's portions, first of each unit (the dataset's sequence order) kept, plus `kom` = the
     * medium size (or the only size) when the measures name sizes and no plain piece.
     *
     * @param  list<array{unit: string, grams: float, note: string, external_id: ?string}>  $portions  in sequence order
     * @return list<array{unit: string, grams: float, note: ?string, external_id: ?string}>
     */
    public static function distinct(array $portions): array
    {
        $out = [];
        foreach ($portions as $p) {
            $out[$p['unit']] ??= $p;
        }
        if (! isset($out['kom'])) {
            $sizes = array_values(array_filter([$out['srednji komad'] ?? null, $out['veliki komad'] ?? null, $out['mali komad'] ?? null]));
            if (isset($out['srednji komad'])) {
                $out['kom'] = ['unit' => 'kom'] + $out['srednji komad'];
            } elseif (count($sizes) === 1) {
                $out['kom'] = ['unit' => 'kom'] + $sizes[0];
            }
        }

        return array_values($out);
    }

    /** "yield from 1 lb ready-to-cook chicken": a share of what a pound bought, not one piece of the food. */
    public static function poundYield(string $text): bool
    {
        return preg_match('/\byield\s+from\s+[\d.\/ ]+\s*(lb|lbs|pound|pounds)\b/i', $text) === 1;
    }

    private static function amountText(float $amount): string
    {
        return rtrim(rtrim(sprintf('%.2F', $amount), '0'), '.');
    }
}
