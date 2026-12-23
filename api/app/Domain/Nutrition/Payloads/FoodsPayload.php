<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\Support\Portions;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\FoodSource;
use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use App\Models\MealItem;
use App\Models\RecipeItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Namirnice (the pantry): the foods a user can log - their own and the shared catalogue - with
 * composition per 100 g, portions (unit -> grams, a separate table: the error in a portion and
 * in a composition behave differently), source, favourite star and how often they were used.
 * Search here and in FoodSearchPayload folds diacritics both ways (`đ` = `dj`).
 */
final class FoodsPayload
{
    public const SORTS = ['name', 'recent', 'uses', 'kcal'];

    /** pantry: one's own foods and the catalogue rows one logged, cooked with or starred; all: the whole catalogue too. */
    public const SCOPES = ['pantry', 'all'];

    /**
     * GET foods: filters q, source, has_portions, used_days (used in the last N days), favourite,
     * own, archived; sort; limit/offset. An unreadable value is dropped and named.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function list(Context $ctx, array $query): array
    {
        $unreadable = [];
        $active = [];
        $q = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        $foods = Food::query();
        // the pantry is the user's own foods plus the catalogue rows they use; a search reaches the
        // whole catalogue
        $scope = $query['scope'] ?? null;
        if ($scope !== null && ! in_array($scope, self::SCOPES, true)) {
            $unreadable[] = 'scope';
            $scope = null;
        } elseif ($scope !== null) {
            $active[] = ['key' => 'scope', 'value' => $scope];
        }
        $scope ??= $q !== '' ? 'all' : 'pantry';
        $pantryIds = self::pantryIds();
        if ($scope === 'pantry') {
            self::inPantry($foods, $pantryIds);
        }
        $archived = self::flag($query, 'archived', $unreadable);
        $archived === true ? $foods->whereNotNull('foods.archived_at') : $foods->whereNull('foods.archived_at');
        if ($archived !== null) {
            $active[] = ['key' => 'archived', 'value' => $archived];
        }
        if ($q !== '') {
            // every word, in any order; a shared row the user copied is left out (the copy stands for it)
            FoodSearchPayload::match($foods, $q);
            FoodSearchPayload::withoutCopied($ctx, $foods);
            $active[] = ['key' => 'q', 'value' => $q];
        }
        if (isset($query['source'])) {
            $sources = array_values(array_intersect(explode(',', (string) $query['source']), FoodSource::values()));
            if ($sources === []) {
                $unreadable[] = 'source';
            } else {
                $foods->whereIn('foods.source', $sources);
                $active[] = ['key' => 'source', 'value' => implode(',', $sources)];
            }
        }
        if (($has = self::flag($query, 'has_portions', $unreadable)) !== null) {
            $method = $has ? 'whereExists' : 'whereNotExists';
            $foods->{$method}(fn ($s) => $s->from('food_portions')->whereColumn('food_portions.food_id', 'foods.id')
                ->where(fn ($w) => $w->whereNull('food_portions.user_id')->orWhere('food_portions.user_id', $ctx->user->getKey())));
            $active[] = ['key' => 'has_portions', 'value' => $has];
        }
        if (($fav = self::flag($query, 'favourite', $unreadable)) !== null) {
            $ids = FoodFavourite::query()->pluck('food_id')->all();
            $fav ? $foods->whereIn('foods.id', $ids ?: [0]) : $foods->whereNotIn('foods.id', $ids);
            $active[] = ['key' => 'favourite', 'value' => $fav];
        }
        if (($own = self::flag($query, 'own', $unreadable)) !== null) {
            $own ? $foods->whereNotNull('foods.user_id') : $foods->whereNull('foods.user_id');
            $active[] = ['key' => 'own', 'value' => $own];
        }
        if (isset($query['used_days'])) {
            $days = filter_var($query['used_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3660]]);
            if ($days === false) {
                $unreadable[] = 'used_days';
            } else {
                $since = Dates::shift($ctx->today, -($days - 1));
                $foods->whereIn('foods.id', MealItem::query()->join('meals', 'meals.id', '=', 'meal_items.meal_id')
                    ->where('meals.local_date', '>=', $since)->whereNotNull('meal_items.food_id')->select('meal_items.food_id'));
                $active[] = ['key' => 'used_days', 'value' => $days];
            }
        }
        $sort = in_array($query['sort'] ?? 'name', self::SORTS, true) ? (string) ($query['sort'] ?? 'name') : 'name';
        if (isset($query['sort']) && $sort !== $query['sort']) {
            $unreadable[] = 'sort';
        }
        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false) {
            $unreadable[] = 'limit';
            $limit = 50;
        }
        if ($offset === false) {
            $unreadable[] = 'offset';
            $offset = 0;
        }

        $total = (clone $foods)->count();
        $usage = self::usageSub($ctx, 90);
        $foods->leftJoinSub($usage, 'u', 'u.food_id', '=', 'foods.id')->select('foods.*', 'u.uses', 'u.last_date');
        match ($sort) {
            'recent' => $foods->orderByRaw('u.last_date desc nulls last'),
            'uses' => $foods->orderByRaw('coalesce(u.uses, 0) desc'),
            'kcal' => $foods->orderBy('foods.kcal'),
            default => null,
        };
        if ($q !== '') {
            // a search ranks as the add flow does: own foods, then the match, then the catalogue tier
            FoodSearchPayload::rank($foods, $q);
        }
        $rows = $foods->orderBy('foods.name')->orderBy('foods.id')->offset($offset)->limit($limit)->get();

        return [
            'count' => $rows->count(),
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $offset + $rows->count() < $total,
            'sort' => $sort,
            'sorts' => self::SORTS,
            'scope' => $scope,
            'filters' => ['active' => $active, 'unreadable' => array_values(array_unique($unreadable))],
            'pantry' => [
                'foods' => tap(Food::query()->whereNull('foods.archived_at'), fn ($b) => self::inPantry($b, $pantryIds))->count(),
                'own' => Food::query()->whereNull('archived_at')->whereNotNull('user_id')->count(),
                'catalogue' => self::catalogueCount(),
            ],
            'foods' => self::rows($ctx, $rows),
        ];
    }

    /** How many of the latest servings the food detail lists ("where it was used recently"). */
    public const RECENT_USES = 5;

    /**
     * One food: its row plus the recipes that use it, how often it was logged and its latest
     * servings (`recent_uses`, newest first: the meal, its day and slot, the amount as logged and
     * the kcal frozen then).
     *
     * @return array<string, mixed>
     */
    public static function detail(Context $ctx, Food $food): array
    {
        $usage = self::usageSub($ctx, 3660);
        $row = Food::query()->whereKey($food->getKey())->leftJoinSub($usage, 'u', 'u.food_id', '=', 'foods.id')
            ->select('foods.*', 'u.uses', 'u.last_date')->first() ?? $food;
        $out = self::rows($ctx, collect([$row]))[0];
        $out['recipes'] = RecipeItem::query()->where('food_id', $food->getKey())->join('recipes', 'recipes.id', '=', 'recipe_items.recipe_id')
            ->whereNull('recipes.archived_at')->distinct()->orderBy('recipes.name')
            ->get(['recipes.id', 'recipes.name'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values()->all();
        $out['client_id'] = $food->client_id;
        // a shared food: the user's own copy of it, when they made one (editing it makes one)
        $out['own_copy_id'] = $food->isShared()
            ? (($id = Food::query()->whereNotNull('foods.user_id')->where('copied_from_id', $food->getKey())->value('id')) === null ? null : (int) $id)
            : null;
        $out['recent_uses'] = MealItem::query()->join('meals', 'meals.id', '=', 'meal_items.meal_id')
            ->where('meal_items.food_id', $food->getKey())
            ->orderByDesc('meals.local_date')->orderByRaw('meals.time desc nulls last')->orderByDesc('meal_items.id')
            ->limit(self::RECENT_USES)
            ->get(['meal_items.meal_id', 'meal_items.qty', 'meal_items.unit', 'meal_items.grams', 'meal_items.kcal', 'meals.local_date', 'meals.slot'])
            ->map(fn ($r) => [
                'meal_id' => (int) $r->meal_id,
                'date' => substr((string) $r->local_date, 0, 10),
                'slot' => $r->slot instanceof \BackedEnum ? $r->slot->value : $r->slot,
                'amount' => $r->qty === null ? null : (float) $r->qty,
                'unit' => $r->unit,
                'grams' => $r->grams === null ? null : (float) $r->grams,
                'kcal' => $r->kcal === null ? null : (float) $r->kcal,
            ])->values()->all();

        return $out;
    }

    /**
     * Food rows as every pantry payload prints them, with portions, favourite and the last serving
     * logged (two queries for the page, never one per row).
     *
     * @param  Collection<int, Food>  $foods
     * @return list<array<string, mixed>>
     */
    public static function rows(Context $ctx, Collection $foods, ?string $slot = null): array
    {
        if ($foods->isEmpty()) {
            return [];
        }
        $ids = $foods->map(fn (Food $f) => (int) $f->getKey())->values()->all();
        $portions = FoodPortion::query()->whereIn('food_id', $ids)->orderBy('unit')->get()->groupBy('food_id');
        $favs = array_flip(FoodFavourite::query()->whereIn('food_id', $ids)->pluck('food_id')->all());
        $last = self::lastServings($ids, $slot);

        return $foods->map(function (Food $f) use ($portions, $favs, $last) {
            $list = $portions->get($f->getKey(), collect())->all();

            return [
                'id' => $f->getKey(),
                'key' => $f->key,
                'name' => $f->name,
                'name_en' => $f->name_en,
                'name_original' => $f->name_original,
                'language' => $f->language,
                'brand' => $f->brand,
                'barcode' => $f->barcode,
                'own' => $f->user_id !== null,
                'provenance' => self::provenance($f),
                'copied_from_id' => $f->copied_from_id === null ? null : (int) $f->copied_from_id,
                'source' => $f->source?->value,
                'source_rank' => $f->source?->rank(),
                'source_note' => $f->source_note,
                'per_100g' => Portions::per100($f),
                'portions' => array_map(fn (FoodPortion $p) => Portions::shape($p), $list),
                'countable' => ($c = Portions::countable($list)) === null ? null : Portions::shape($c),
                'aliases' => array_values((array) $f->aliases),
                'favourite' => isset($favs[$f->getKey()]),
                'energy_check' => $f->energy_check,
                'archived' => $f->archived_at !== null,
                'uses_90d' => $f->getAttribute('uses') === null ? 0 : (int) $f->getAttribute('uses'),
                'last_used' => $last[$f->getKey()] ?? null,
                'created_at' => Stale::stamp($f->created_at),
                'updated_at' => Stale::stamp($f->updated_at),
            ];
        })->values()->all();
    }

    /** Narrow to the pantry: own foods plus the shared ones the user logged, put in a recipe or starred. */
    public static function inPantry(Builder $foods, ?array $ids = null): void
    {
        $foods->whereIn('foods.id', ($ids ?? self::pantryIds()) ?: [0]);
    }

    /**
     * The ids of the pantry, read first (a union of the user's own scoped queries: a few hundred
     * ids), so the query on foods is a lookup by key and never a pass over the whole catalogue.
     *
     * @return list<int>
     */
    public static function pantryIds(): array
    {
        return Food::query()->whereNotNull('foods.user_id')->select('foods.id')
            ->union(MealItem::query()->whereNotNull('food_id')->select('food_id'))
            ->union(RecipeItem::query()->whereNotNull('food_id')->select('food_id'))
            ->union(FoodFavourite::query()->select('food_id'))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** Shared rows in the catalogue (not retired); it changes only when an import runs. */
    public static function catalogueCount(): int
    {
        return (int) Cache::remember(self::CATALOGUE_COUNT, 600, fn () => Food::shared()->whereNull('archived_at')->count());
    }

    public const CATALOGUE_COUNT = 'nutrition:catalogue-count';

    /**
     * Where a food came from, when it came from an open dataset (a shared row, or a user's copy of
     * one), with the page of the record in that dataset.
     *
     * @return array<string, mixed>|null
     */
    public static function provenance(Food $f): ?array
    {
        if ($f->dataset === null) {
            return null;
        }
        $id = rawurlencode((string) $f->external_id);

        return [
            'dataset' => $f->dataset,
            'external_id' => $f->external_id,
            'version' => $f->dataset_version,
            'licence' => $f->licence,
            'attribution' => $f->attribution,
            'url' => match ($f->dataset) {
                'usda_fdc' => "https://fdc.nal.usda.gov/food-details/{$id}/nutrients",
                'off' => "https://world.openfoodfacts.org/product/{$id}",
                default => null,
            },
            'withdrawn' => $f->withdrawn_at !== null,
        ];
    }

    /**
     * How often each food was logged in the last $days days, and when last (a subquery).
     *
     * @return Builder<MealItem>
     */
    public static function usageSub(Context $ctx, int $days): Builder
    {
        return MealItem::query()->join('meals', 'meals.id', '=', 'meal_items.meal_id')
            ->whereNotNull('meal_items.food_id')
            ->where('meals.local_date', '>=', Dates::shift($ctx->today, -($days - 1)))
            ->groupBy('meal_items.food_id')
            ->selectRaw('meal_items.food_id, count(*) as uses, max(meals.local_date) as last_date');
    }

    /**
     * The last serving of each food (amount, unit, grams, kcal, date, slot), in $slot when given:
     * "the last serving remembered" for the add flow.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public static function lastServings(array $ids, ?string $slot = null): array
    {
        if ($ids === []) {
            return [];
        }
        $q = MealItem::query()->join('meals', 'meals.id', '=', 'meal_items.meal_id')
            ->whereIn('meal_items.food_id', $ids)
            ->selectRaw('distinct on (meal_items.food_id) meal_items.food_id, meal_items.qty, meal_items.unit, meal_items.grams, meal_items.kcal, meals.local_date, meals.slot')
            ->orderBy('meal_items.food_id')->orderByDesc('meals.local_date')->orderByDesc('meal_items.id');
        if ($slot !== null) {
            $q->where('meals.slot', $slot);
        }
        $out = [];
        foreach ($q->get() as $r) {
            $out[(int) $r->food_id] = [
                'date' => substr((string) $r->local_date, 0, 10),
                'slot' => $r->slot instanceof \BackedEnum ? $r->slot->value : $r->slot,
                'amount' => $r->qty === null ? null : (float) $r->qty,
                'unit' => $r->unit,
                'grams' => $r->grams === null ? null : (float) $r->grams,
                'kcal' => $r->kcal === null ? null : (float) $r->kcal,
            ];
        }
        if ($slot !== null) {
            $missing = array_values(array_diff($ids, array_keys($out)));
            $out += $missing === [] ? [] : self::lastServings($missing);
        }

        return $out;
    }

    /** @param array<string, mixed> $query */
    private static function flag(array $query, string $key, array &$unreadable): ?bool
    {
        if (! array_key_exists($key, $query) || $query[$key] === '' || $query[$key] === null) {
            return null;
        }
        $v = filter_var($query[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($v === null) {
            $unreadable[] = $key;
        }

        return $v;
    }
}
