<?php

declare(strict_types=1);

namespace App\Domain\Nutrition;

use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Totals;
use App\Domain\Photos\PhotoView;
use App\Domain\Training\Analytics\Num;
use App\Models\Meal;
use App\Models\MealItem;

/**
 * One meal and its items as every nutrition payload prints them.
 *
 * `kind` says how it was logged: `food` (one pantry food in an amount), `quick` (kcal and maybe
 * macros, no food), `recipe` (a frozen serving), `sentence` (words waiting to be processed: no
 * items, totals all null - never zeros), `parsed` (a sentence that was costed into items).
 * Totals sum only a costed meal; a macro an item does not state makes that total null.
 * A logged recipe serving carries `recipe {stale, gone}`: its numbers are frozen, and the screen is
 * told when the recipe's per-serving kcal has moved since (or the recipe is gone).
 * `photos` are the meal's pictures (PhotoView: the dish or a nutrition label), served to their owner
 * only; a waiting meal may be a photo with few words or none.
 */
final class MealShape
{
    /** The slots of a day, in the day's order (MealSlot). */
    public const SLOTS = ['breakfast', 'lunch', 'snack', 'dinner'];

    /**
     * @param  array<int, array<string, mixed>>  $recipes  current recipe views by id (RecipeView::many)
     * @return array<string, mixed>
     */
    public static function meal(Meal $meal, array $recipes = []): array
    {
        $items = $meal->relationLoaded('items') ? $meal->items : $meal->items()->get();
        $parsed = $meal->status?->value === 'parsed';
        $shapedItems = $parsed ? $items->map(fn (MealItem $i) => self::item($i, $meal))->values()->all() : [];

        return [
            'id' => $meal->getKey(),
            'client_id' => $meal->client_id,
            'local_date' => $meal->local_date->format('Y-m-d'),
            'time' => $meal->time === null ? null : substr((string) $meal->time, 0, 5),
            'slot' => $meal->slot?->value,
            'status' => $meal->status?->value,
            'kind' => self::kind($meal, $shapedItems),
            'sentence' => $meal->sentence,
            'source' => $meal->source?->value,
            'note' => $meal->note,
            'question' => $meal->question,
            'totals' => $parsed && $shapedItems !== [] ? Totals::of($shapedItems) : Totals::empty(),
            'recipe' => self::recipe($meal, $recipes),
            'plan_entry_id' => $meal->meal_plan_entry_id,
            'plan_match' => $meal->plan_match,
            'items' => $shapedItems,
            'photos' => PhotoView::listOf($meal),
            'created_at' => Stale::stamp($meal->created_at),
            'updated_at' => Stale::stamp($meal->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function item(MealItem $item, ?Meal $meal = null): array
    {
        return [
            'id' => $item->getKey(),
            'meal_id' => $item->meal_id,
            'kind' => self::itemKind($item, $meal),
            'name' => $item->name,
            'food_id' => $item->food_id,
            'recipe_id' => $item->recipe_id,
            'amount' => $item->qty,
            'unit' => $item->unit,
            'grams' => $item->grams,
            'servings' => $item->servings,
            'kcal' => $item->kcal,
            'protein_g' => $item->protein_g,
            'carb_g' => $item->carb_g,
            'fat_g' => $item->fat_g,
            'fiber_g' => $item->fiber_g,
            'sugar_g' => $item->sugar_g,
            'ethanol_g' => $item->ethanol_g,
            'basis' => $item->basis?->value,
            'confidence' => $item->confidence?->value,
            // a costed sentence (processing): the words this item answers, and what was assumed
            'line' => $item->line,
            'assumption' => $item->assumption,
            'updated_at' => Stale::stamp($item->updated_at),
        ];
    }

    public static function itemKind(MealItem $item, ?Meal $meal = null): string
    {
        if ($item->recipe_id !== null || ($meal?->recipe_id !== null && $meal?->recipe_per_serving !== null)) {
            return 'recipe';
        }
        if ($item->food_id !== null) {
            return 'food';
        }
        if ($item->basis?->value === 'athlete' && $item->grams === null && $item->qty === null) {
            return 'quick';
        }

        return 'line';
    }

    /** @param list<array<string, mixed>> $items */
    private static function kind(Meal $meal, array $items): string
    {
        if ($meal->status?->value !== 'parsed') {
            return 'sentence';
        }
        if ($meal->recipe_id !== null || $meal->recipe_per_serving !== null) {
            return 'recipe';
        }
        if ($meal->source?->value === 'manual' && count($items) === 1 && in_array($items[0]['kind'], ['food', 'quick'], true)) {
            return $items[0]['kind'];
        }

        return 'parsed';
    }

    /**
     * @param  array<int, array<string, mixed>>  $recipes
     * @return array<string, mixed>|null
     */
    private static function recipe(Meal $meal, array $recipes): ?array
    {
        if ($meal->recipe_per_serving === null && $meal->recipe_id === null) {
            return null;
        }
        $frozen = is_array($meal->recipe_per_serving) ? $meal->recipe_per_serving : null;
        $now = $meal->recipe_id !== null ? ($recipes[(int) $meal->recipe_id] ?? null) : null;
        $gone = $now === null || $now['archived'];
        $was = $frozen['kcal'] ?? null;
        $current = $now['per_serving']['kcal'] ?? null;
        $stale = ! $gone && (
            ($was !== null && $current !== null && Num::round((float) $was, 1) !== Num::round((float) $current, 1))
            || ($was === null && $now['version'] !== $meal->recipe_version)
        );

        return [
            'id' => $meal->recipe_id,
            'name' => $now['name'] ?? null,
            'servings' => $meal->recipe_servings,
            'version' => $meal->recipe_version,
            'per_serving' => $frozen,
            'current_version' => $now['version'] ?? null,
            'stale' => $stale,
            'gone' => $gone,
        ];
    }
}
