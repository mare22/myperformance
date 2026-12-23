<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

/**
 * The two search columns of a food, folded the way Text::fold() folds what is typed (lower case,
 * accents dropped, `đ` = `dj`, Cyrillic written in Latin), so the database compares folded text
 * with folded text and a trigram index can serve `like '%...%'`:
 *
 * - name_folded: the display name alone (ranking: a name that starts with the text first);
 * - search_folded: every spelling the food is found by - the name, the short English name, the
 *   dataset's own name, the brand, the aliases and (for a food that is not from a dataset) its
 *   key - joined with " | ", so a match never runs across two of them.
 *
 * Kept by the Food model on every save and by the catalogue importers, which write in bulk.
 */
final class FoodText
{
    /**
     * @param  list<mixed>|null  $aliases  slugs (hyphens) or words
     * @return array{name_folded: string, search_folded: string}
     */
    public static function columns(?string $name, ?string $nameEn = null, ?string $nameOriginal = null, ?string $brand = null, ?array $aliases = [], ?string $key = null): array
    {
        $parts = [Text::fold($name), Text::fold($nameEn), Text::fold($nameOriginal), Text::fold($brand)];
        foreach ($aliases ?? [] as $alias) {
            if (is_string($alias)) {
                $parts[] = Text::fold(str_replace('-', ' ', $alias));
            }
        }
        if ($key !== null && $key !== '') {
            $parts[] = Text::fold(str_replace('-', ' ', $key));
        }
        $parts = array_values(array_unique(array_filter($parts, fn (string $p) => $p !== '')));

        return ['name_folded' => Text::fold($name), 'search_folded' => implode(' | ', $parts)];
    }
}
