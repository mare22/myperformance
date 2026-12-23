<?php

declare(strict_types=1);

namespace App\Domain\Nutrition;

use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Totals;
use App\Domain\Training\Analytics\Num;
use App\Models\Recipe;
use App\Models\RecipeItem;

/**
 * One recipe as every surface reads it. A recipe is a template
 * with no stock of servings: energy per serving is the exact division of the costed ingredients
 * by `servings`; the mass of a serving is known only once the cooked dish was weighed
 * (`cooked_g`), so `per_100g` and `serving_g` exist only then. Before that `raw_g` is the
 * ingredients' mass before cooking, named as such (`mass_basis.code = raw`).
 *
 * A recipe with an uncosted line is not loggable; what its costed lines add up to ships as
 * `lower_bound` (a floor, never a total). Nothing here is worded: `mass_basis.code` and
 * `caveats[]` are codes the screen translates.
 */
final class RecipeView
{
    /**
     * @param  list<int>  $wished  recipe ids with an open wish
     * @return array<string, mixed>
     */
    public static function build(Recipe $recipe, array $wished = [], bool $withItems = true): array
    {
        $servings = $recipe->servings;
        $divisible = $servings !== null && $servings > 0;
        $items = $recipe->relationLoaded('items') ? $recipe->items : $recipe->items()->get();
        $unresolved = is_array($recipe->unresolved) ? $recipe->unresolved : [];
        $lines = $items->count() + count($unresolved);
        $costed = $items->filter(fn (RecipeItem $i) => $i->kcal !== null);
        $parsed = $recipe->status?->value === 'parsed' && $costed->count() === $items->count() && $items->isNotEmpty() && $unresolved === [];

        $rows = $costed->map(fn (RecipeItem $i) => self::itemFigures($i))->values()->all();
        $totals = $parsed ? Totals::of($rows) : null;

        $grams = $items->map(fn (RecipeItem $i) => $i->grams)->all();
        $rawG = $grams !== [] && ! in_array(null, $grams, true) ? Num::round(array_sum($grams), 1) : null;
        $cooked = $recipe->cooked_g;

        $perServing = null;
        if ($totals !== null && $divisible) {
            $perServing = [];
            foreach (['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'] as $f) {
                $perServing[$f] = $totals[$f] === null ? null : Num::round($totals[$f] / $servings, 1);
            }
        }
        $servingG = $cooked !== null && $divisible ? Num::round($cooked / $servings, 1) : null;
        $rawServingG = $rawG !== null && $divisible ? Num::round($rawG / $servings, 1) : null;
        $per100 = null;
        if ($totals !== null && $cooked && $divisible) {
            $per100 = [];
            foreach (['kcal', 'protein_g', 'carb_g', 'fat_g'] as $f) {
                $per100[$f] = $totals[$f] === null ? null : Num::round($totals[$f] * 100.0 / $cooked, 1);
            }
        }
        $massBasis = match (true) {
            ! $divisible => ['code' => 'no_servings'],
            $cooked !== null => ['code' => 'cooked', 'cooked_g' => $cooked, 'servings' => $servings, 'serving_g' => $servingG],
            $rawG !== null => ['code' => 'raw', 'raw_g' => $rawG, 'servings' => $servings, 'raw_serving_g' => $rawServingG],
            default => ['code' => 'unknown'],
        };

        $lowerBound = null;
        if ($totals === null && $rows !== []) {
            $partial = Totals::of($rows);
            if ($partial['kcal'] !== null) {
                $lowerBound = $partial;
            }
        }
        $conf = null;
        foreach ($items as $i) {
            $c = $i->confidence?->value ?? 'medium';
            $order = ['low' => 0, 'medium' => 1, 'high' => 2];
            if ($conf === null || $order[$c] < $order[$conf]) {
                $conf = $c;
            }
        }

        $caveats = [];
        if (! $divisible) {
            $caveats[] = 'no_servings';
        }
        if ($lowerBound !== null) {
            $caveats[] = $unresolved !== [] || $costed->count() < $items->count() ? 'lines_not_costed' : 'waiting_for_answer';
        }
        if ($recipe->status?->value === 'needs_input') {
            $caveats[] = 'needs_input';
        }
        if ($totals !== null && $cooked === null) {
            $caveats[] = 'serving_mass_unknown';
        }
        if ($conf === 'low') {
            $caveats[] = 'low_confidence_line';
        }

        $out = [
            'id' => $recipe->getKey(),
            'key' => $recipe->key,
            'name' => $recipe->name,
            'sentence' => $recipe->sentence ?? '',
            'servings' => $servings,
            'cooked_g' => $cooked,
            'note' => $recipe->note,
            'status' => $recipe->status?->value,
            'version' => $recipe->version,
            'archived' => $recipe->archived_at !== null,
            'lines' => $lines,
            'lines_costed' => $costed->count(),
            'unresolved' => array_values($unresolved),
            'totals' => $totals,
            'lower_bound' => $lowerBound,
            'per_serving' => $perServing,
            'per_100g' => $per100,
            'raw_g' => $rawG,
            'serving_g' => $servingG,
            'raw_serving_g' => $rawServingG,
            'mass_basis' => $massBasis,
            'confidence' => $conf,
            'caveats' => $caveats,
            'loggable' => $parsed && $perServing !== null && $perServing['kcal'] !== null,
            'wished' => in_array((int) $recipe->getKey(), $wished, true),
            'created_at' => Stale::stamp($recipe->created_at),
            'updated_at' => Stale::stamp($recipe->updated_at),
        ];
        if ($withItems) {
            $out['items'] = $items->map(fn (RecipeItem $i) => [
                'id' => $i->getKey(),
                'position' => $i->position,
                'line' => $i->line,
                'name' => $i->name,
                'food_id' => $i->food_id,
                'qty' => $i->qty,
                'unit' => $i->unit,
                'grams' => $i->grams,
                ...self::itemFigures($i),
                'basis' => $i->basis?->value,
                'confidence' => $i->confidence?->value,
            ])->values()->all();
        }

        return $out;
    }

    /** @return array<string, float|null> */
    private static function itemFigures(RecipeItem $i): array
    {
        return [
            'kcal' => $i->kcal, 'protein_g' => $i->protein_g, 'carb_g' => $i->carb_g, 'fat_g' => $i->fat_g,
            'fiber_g' => $i->fiber_g, 'sugar_g' => $i->sugar_g, 'ethanol_g' => $i->ethanol_g,
        ];
    }

    /**
     * The current per-serving figures of some recipes (archived ones included), for a logged
     * serving's `stale` / `gone` and the plan's costing.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> id => view (without items)
     */
    public static function many(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Recipe::query()->whereIn('id', $ids)->with('items')->get() as $recipe) {
            $out[(int) $recipe->getKey()] = self::build($recipe, [], false);
        }

        return $out;
    }
}
