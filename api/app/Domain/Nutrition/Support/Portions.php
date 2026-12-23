<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use App\Models\Food;
use App\Models\FoodPortion;

/**
 * Unit -> grams for a food: grams and kilograms by
 * themselves; millilitres and litres through the food's `ml` portion (its density) or 1 g/ml;
 * anything else only through a portion the pantry knows for that food (kriška, kašika, kom...).
 * A unit nobody has weighed is null - the caller asks, never guesses.
 *
 * Several portions for one (food, unit): the user's own beats a shared one, then the stronger
 * source.
 */
final class Portions
{
    /** Spellings of the units resolved without a portion row. */
    public const MASS_UNITS = [
        'g' => 'g', 'gr' => 'g', 'gram' => 'g', 'grama' => 'g', 'grami' => 'g',
        'kg' => 'kg', 'kilogram' => 'kg', 'kilograma' => 'kg',
        'ml' => 'ml', 'mililitar' => 'ml', 'mililitara' => 'ml',
        'l' => 'l', 'lit' => 'l', 'litar' => 'l', 'litra' => 'l', 'litre' => 'l', 'litara' => 'l', 'litru' => 'l',
    ];

    public static function normalUnit(?string $unit): string
    {
        $unit = mb_strtolower(trim((string) $unit));

        return $unit === '' ? 'g' : $unit;
    }

    /**
     * The best portion of $unit among a food's portions (own first, then the stronger source).
     *
     * @param  iterable<FoodPortion>  $portions
     */
    public static function pick(iterable $portions, string $unit): ?FoodPortion
    {
        $unit = Text::fold(self::normalUnit($unit));
        $best = null;
        foreach ($portions as $p) {
            // folded both ways: "kriska" typed finds the "kriška" weighed
            if (Text::fold((string) $p->unit) !== $unit) {
                continue;
            }
            if ($best === null || self::better($p, $best)) {
                $best = $p;
            }
        }

        return $best;
    }

    /**
     * Grams for an amount in a unit, or null when the unit is not known for this food.
     *
     * @param  iterable<FoodPortion>  $portions  the food's portions (own and shared)
     */
    public static function grams(float $amount, ?string $unit, iterable $portions): ?float
    {
        $unit = self::normalUnit($unit);
        $mass = self::MASS_UNITS[$unit] ?? self::MASS_UNITS[Text::fold($unit)] ?? null;
        $list = is_array($portions) ? $portions : iterator_to_array($portions, false);

        $grams = match ($mass) {
            'g' => $amount,
            'kg' => $amount * 1000.0,
            'ml' => $amount * (self::pick($list, 'ml')?->grams ?? 1.0),
            'l' => $amount * 1000.0 * (self::pick($list, 'ml')?->grams ?? 1.0),
            default => ($p = self::pick($list, $unit)) === null ? null : $amount * (float) $p->grams,
        };

        return $grams === null ? null : round($grams, 1);
    }

    /** Units that are a whole container, not a serving. */
    public const CONTAINERS = ['pakovanje', 'tegla', 'konzerva'];

    /** A catalogue container heavier than this is never what a food is counted in by default. */
    public const SHARED_CONTAINER_MAX_G = 250.0;

    /**
     * The portion a shopping list or a screen should count a food in: its strongest non-mass
     * portion (own first), or null when it has only grams. A container (pakovanje, tegla,
     * konzerva) comes after a serving of the same standing, and a catalogue container over
     * 250 g (a kilo of yoghurt, a jar of pickles) is not one at all: nobody logs it whole.
     *
     * @param  iterable<FoodPortion>  $portions
     */
    public static function countable(iterable $portions): ?FoodPortion
    {
        $best = null;
        foreach ($portions as $p) {
            $unit = mb_strtolower((string) $p->unit);
            if (isset(self::MASS_UNITS[$unit])) {
                continue;
            }
            if ($p->user_id === null && in_array($unit, self::CONTAINERS, true) && (float) $p->grams > self::SHARED_CONTAINER_MAX_G) {
                continue;
            }
            if ($best === null || self::better($p, $best) || (! self::better($best, $p) && self::container($best) && ! self::container($p))) {
                $best = $p;
            }
        }

        return $best;
    }

    private static function container(FoodPortion $p): bool
    {
        return in_array(mb_strtolower((string) $p->unit), self::CONTAINERS, true);
    }

    /**
     * A portion as payloads print it.
     *
     * @return array<string, mixed>
     */
    public static function shape(FoodPortion $p): array
    {
        return [
            'id' => $p->getKey(),
            'unit' => $p->unit,
            'grams' => $p->grams,
            'source' => $p->source?->value,
            'own' => $p->user_id !== null,
            'note' => $p->note,
        ];
    }

    /**
     * One food's composition numbers per 100 g.
     *
     * @return array<string, float|null>
     */
    public static function per100(Food $food): array
    {
        $out = [];
        foreach (Food::PER_100G as $column) {
            $out[$column] = $food->getAttribute($column);
        }

        return $out;
    }

    private static function better(FoodPortion $a, FoodPortion $b): bool
    {
        $ownA = $a->user_id !== null;
        $ownB = $b->user_id !== null;
        if ($ownA !== $ownB) {
            return $ownA;
        }

        return (int) $a->source_rank > (int) $b->source_rank;
    }
}
