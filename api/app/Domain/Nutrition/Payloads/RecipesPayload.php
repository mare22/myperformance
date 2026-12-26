<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\RecipeView;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Payloads\Context;
use App\Models\Meal;
use App\Models\MealPlanWish;
use App\Models\Recipe;

/**
 * Recipes: the recipe book (RecipeView per recipe) - every recipe with its per-serving figures,
 * whether a serving can be logged without inventing anything (`loggable`), and whether it is on
 * the wish list for next week (`wished`, the heart).
 */
final class RecipesPayload
{
    /**
     * @param  array<string, mixed>  $query  q (folded), archived (1 = the retired ones)
     * @return array<string, mixed>
     */
    public static function list(Context $ctx, array $query): array
    {
        $archived = filter_var($query['archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $recipes = Recipe::query()->with('items')->orderBy('name');
        $archived ? $recipes->whereNotNull('archived_at') : $recipes->whereNull('archived_at');
        $q = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if ($q !== '') {
            $recipes->whereRaw(sprintf(Text::FOLD_SQL, 'recipes.name').' like ?', ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], Text::fold($q)).'%']);
        }
        $wished = self::wished();
        $used = Meal::query()->whereNotNull('recipe_id')->groupBy('recipe_id')
            ->selectRaw('recipe_id, count(*) as uses, max(local_date) as last_date')->get()->keyBy('recipe_id');
        $views = $recipes->get()->map(function (Recipe $r) use ($wished, $used) {
            $view = RecipeView::build($r, $wished, false);
            $u = $used->get($r->getKey());
            $view['uses'] = $u === null ? 0 : (int) $u->uses;
            $view['last_logged'] = $u === null ? null : substr((string) $u->last_date, 0, 10);

            return $view;
        })->values()->all();

        return [
            'count' => count($views),
            'loggable' => count(array_filter($views, fn ($v) => $v['loggable'])),
            'archived' => $archived,
            'q' => $q,
            'recipes' => $views,
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Context $ctx, Recipe $recipe): array
    {
        $recipe->loadMissing('items');
        $view = RecipeView::build($recipe, self::wished());
        $u = Meal::query()->where('recipe_id', $recipe->getKey())->selectRaw('count(*) as uses, max(local_date) as last_date')->first();
        $view['uses'] = (int) ($u->uses ?? 0);
        $view['last_logged'] = $u?->last_date === null ? null : substr((string) $u->last_date, 0, 10);
        $view['client_id'] = $recipe->client_id;

        return $view;
    }

    /** @return list<int> recipe ids with an open wish (not yet used by a plan) */
    public static function wished(): array
    {
        return MealPlanWish::query()->whereNull('used_in_week')->whereNotNull('recipe_id')
            ->pluck('recipe_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
