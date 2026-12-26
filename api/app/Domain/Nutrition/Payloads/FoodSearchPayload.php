<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\RecipeView;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\MealSlot;
use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\Recipe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The add flow's lookups: one search endpoint (autosuggest) and the per-slot suggestions
 * (recent, frequent, favourites, recent recipes).
 *
 * Search folds diacritics in both directions (`đ` = `dj`, `č`/`ć` = `c`, `š` = `s`, `ž` = `z`,
 * Cyrillic = Latin) on every spelling of a food - its name, the short English name, the dataset's
 * own name, the brand, the aliases and an own food's key (foods.search_folded, trigram-indexed).
 * The text is read as words (punctuation is a separator; a decimal like `2,8%` stays one word and
 * matches `2.8%` too) and a food matches when its spellings contain every word, in any order:
 * `krompir kuvan` finds `Krompir, kuvan (oljušten)`.
 *
 * Ranked: the user's own foods first; then a strong match (the name starts with the text, a
 * spelling - an alias, the brand - is the text, the words of the name start with its words, or
 * a spelling - the English name too - starts with it) before the rest (a name that only contains
 * the words, another spelling that has them); only then the catalogue tier: shared rows with a
 * Serbian name (and the ones with no dataset), the regional products (Open Food Facts), the rest of
 * the catalogue (English-only USDA rows). Favourites, the most used and the shorter name break
 * ties. A shared row the user has an own copy of is left out (the copy stands for it), and Open
 * Food Facts rows that repeat one another exactly (brand, name, energy and macros) are one row.
 * It only proposes: the user picks (writes resolve a food by id, never by a fuzzy match).
 */
final class FoodSearchPayload
{
    /**
     * @param  array<string, mixed>  $query  q, slot, limit (1-50, default 20)
     * @return array<string, mixed>
     */
    public static function search(Context $ctx, array $query): array
    {
        $q = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        $limit = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]) ?: 20;
        $slot = self::slot($query);
        if (mb_strlen($q) < 1) {
            return ['q' => $q, 'folded' => '', 'count' => 0, 'foods' => [], 'recipes' => []];
        }
        $foods = Food::query()->whereNull('foods.archived_at');
        self::match($foods, $q);
        self::withoutCopied($ctx, $foods);
        $foods->leftJoinSub(FoodsPayload::usageSub($ctx, 90), 'u', 'u.food_id', '=', 'foods.id')
            ->leftJoinSub(FoodFavourite::query()->select('food_id')->selectRaw('1 as fav'), 'fv', 'fv.food_id', '=', 'foods.id')
            ->select('foods.*', 'u.uses', 'u.last_date', 'fv.fav');
        self::rank($foods, $q);
        // a few more than asked: repeated products collapse into one row
        $rows = $foods->orderByRaw('coalesce(fv.fav, 0) desc')->orderByRaw('coalesce(u.uses, 0) desc')
            ->orderByRaw('char_length(foods.name)')->orderBy('foods.name')->orderBy('foods.id')->limit(min(2 * $limit + 10, 120))->get();
        $rows = self::collapse($rows)->take($limit)->values();

        $folded = Text::fold($q);
        // a recipe whose name has every word, in any order
        $recipes = Recipe::query()->whereNull('archived_at')
            ->where(function (Builder $w) use ($q) {
                $words = self::words($q);
                if ($words === []) {
                    $w->whereRaw('false');
                }
                foreach ($words as $word) {
                    self::contains($w, sprintf(Text::FOLD_SQL, 'recipes.name'), $word, raw: true);
                }
            })
            ->with('items')->orderBy('name')->limit(10)->get()
            ->map(fn (Recipe $r) => RecipeView::build($r, [], false))->values()->all();

        return [
            'q' => $q,
            'folded' => $folded,
            'slot' => $slot,
            'count' => $rows->count(),
            'foods' => FoodsPayload::rows($ctx, $rows, $slot),
            'recipes' => $recipes,
        ];
    }

    /**
     * What to offer before anything is typed, for one slot: foods logged in the last 30 days
     * (newest first, with the last serving), the most logged in the last 90 days (two or more
     * times), the favourites, and the recipes logged lately.
     *
     * @param  array<string, mixed>  $query  slot, limit (1-30, default 12)
     * @return array<string, mixed>
     */
    public static function suggestions(Context $ctx, array $query): array
    {
        $slot = self::slot($query);
        $limit = filter_var($query['limit'] ?? 12, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]) ?: 12;
        $recentFrom = Dates::shift($ctx->today, -29);
        $frequentFrom = Dates::shift($ctx->today, -89);

        $used = fn (string $from) => MealItem::query()->join('meals', 'meals.id', '=', 'meal_items.meal_id')
            ->whereNotNull('meal_items.food_id')->where('meals.local_date', '>=', $from)
            ->when($slot !== null, fn ($q) => $q->where('meals.slot', $slot))
            ->groupBy('meal_items.food_id');

        $recentIds = $used($recentFrom)->selectRaw('meal_items.food_id, max(meals.local_date) as last_date, max(meal_items.id) as last_id')
            ->orderByDesc('last_date')->orderByDesc('last_id')->limit($limit)->get()->map(fn ($r) => (int) $r->food_id)->all();
        $frequent = $used($frequentFrom)->selectRaw('meal_items.food_id, count(*) as uses')->havingRaw('count(*) >= 2')
            ->orderByDesc('uses')->limit($limit)->get();
        $frequentIds = $frequent->pluck('food_id')->map(fn ($v) => (int) $v)->all();
        $favIds = FoodFavourite::query()->orderByDesc('created_at')->pluck('food_id')->map(fn ($v) => (int) $v)->all();

        $all = Food::query()->whereIn('foods.id', array_values(array_unique([...$recentIds, ...$frequentIds, ...$favIds])) ?: [0])
            ->whereNull('foods.archived_at')
            ->leftJoinSub(FoodsPayload::usageSub($ctx, 90), 'u', 'u.food_id', '=', 'foods.id')
            ->select('foods.*', 'u.uses', 'u.last_date')->get()->keyBy('id');
        $rows = collect(FoodsPayload::rows($ctx, $all->values(), $slot))->keyBy('id');
        $pick = fn (array $ids) => array_values(array_filter(array_map(fn (int $id) => $rows->get($id), $ids)));
        $favRows = $pick($favIds);
        usort($favRows, fn ($a, $b) => strcmp(Text::fold($a['name']), Text::fold($b['name'])));

        $recipeIds = Meal::query()->whereNotNull('recipe_id')->where('local_date', '>=', $frequentFrom)
            ->when($slot !== null, fn ($q) => $q->where('slot', $slot))
            ->groupBy('recipe_id')->selectRaw('recipe_id, max(local_date) as last_date')->orderByDesc('last_date')
            ->limit(6)->get()->map(fn ($r) => (int) $r->recipe_id)->all();
        $views = RecipeView::many($recipeIds);
        $recipes = array_values(array_filter(array_map(fn (int $id) => $views[$id] ?? null, $recipeIds), fn ($v) => $v !== null && ! $v['archived']));

        return [
            'slot' => $slot,
            'recent' => $pick($recentIds),
            'frequent' => $pick($frequentIds),
            'favourites' => $favRows,
            'recipes' => $recipes,
            'window' => ['recent_from' => $recentFrom, 'frequent_from' => $frequentFrom, 'to' => $ctx->today],
        ];
    }

    /**
     * A food by its barcode (EAN-13, EAN-8, UPC-A...): the user's own foods first, then the
     * catalogue (its Serbian rows, then the regional products, then the rest). A code is matched
     * with and without leading zeros (a 12-digit UPC is the 13-digit EAN with a 0 in front).
     * Archived foods are left out. Null when nothing has it.
     *
     * @return array<string, mixed>|null
     */
    public static function barcode(Context $ctx, string $code): ?array
    {
        $digits = (string) preg_replace('/\D+/', '', $code);
        $bare = ltrim($digits, '0');
        if ($bare === '') {
            return null;
        }
        $candidates = array_values(array_unique([$digits, $bare, str_pad($bare, 8, '0', STR_PAD_LEFT), str_pad($bare, 12, '0', STR_PAD_LEFT),
            str_pad($bare, 13, '0', STR_PAD_LEFT), str_pad($bare, 14, '0', STR_PAD_LEFT)]));
        $foods = Food::query()->whereNull('foods.archived_at')->whereIn('foods.barcode', $candidates);
        self::withoutCopied($ctx, $foods);
        $rows = $foods->leftJoinSub(FoodsPayload::usageSub($ctx, 90), 'u', 'u.food_id', '=', 'foods.id')
            ->select('foods.*', 'u.uses', 'u.last_date')
            ->orderByRaw(self::TIER_SQL)->orderByRaw('coalesce(u.uses, 0) desc')->orderByDesc('foods.updated_at')->orderBy('foods.id')
            ->limit(5)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $shaped = FoodsPayload::rows($ctx, $rows);

        return [
            'barcode' => $digits,
            'match' => $shaped[0]['own'] ? 'own' : 'catalogue',
            'food' => $shaped[0],
            'others' => array_slice($shaped, 1),
        ];
    }

    /**
     * The search tiers: own foods (0), shared rows with a Serbian name or with no dataset (1),
     * regional products from Open Food Facts (2), the rest of the catalogue (3).
     */
    public const TIER_SQL = "case when foods.user_id is not null then 0 when foods.dataset is null or foods.language = 'sr' then 1 when foods.dataset = 'off' then 2 else 3 end";

    /**
     * The words of a search text, folded: runs of letters and digits; a decimal number stays one
     * word with its percent sign (`2,8%`); everything else (commas, brackets, dashes) separates.
     *
     * @return list<string>
     */
    public static function words(string $q): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*%?|[\p{L}\p{N}]+/u', Text::fold($q), $m);

        return array_values(array_unique($m[0]));
    }

    /** A word the trigram index can serve: three letters or digits in a row. */
    private static function indexed(string $word): bool
    {
        return preg_match('/[\p{L}\p{N}]{3}/u', $word) === 1;
    }

    /**
     * Narrow a food query to the ones whose spellings contain every word of the text, in any order
     * (folded both ways). Each word of three or more letters is served by the trigram index; a
     * word of one or two letters only narrows what such a word found. A text of short words alone
     * reaches the catalogue only by the start of a name (`j` is not a search through tens of
     * thousands of products); one's own foods by any part.
     */
    public static function match(Builder $foods, string $q): void
    {
        $words = self::words($q);
        if ($words === []) {
            $foods->whereRaw('false');

            return;
        }
        $every = function (Builder $w, array $list): void {
            foreach ($list as $word) {
                self::contains($w, 'foods.search_folded', $word);
            }
        };
        if (array_filter($words, fn (string $w) => self::indexed($w)) !== []) {
            $every($foods, $words);

            return;
        }
        $first = self::escape($words[0]);
        $foods->where(fn (Builder $w) => $w->where(fn (Builder $own) => $own->whereNotNull('foods.user_id')->where(fn (Builder $o) => $every($o, $words)))
            ->orWhere(fn (Builder $shared) => $shared->whereNull('foods.user_id')->where('foods.name_folded', 'like', "{$first}%")
                ->where(fn (Builder $o) => $every($o, array_slice($words, 1)))));
    }

    /** `column` (an SQL expression when $raw) contains the word (a decimal with either separator: `2,8` = `2.8`). */
    private static function contains(Builder $query, string $column, string $word, bool $raw = false): void
    {
        $spellings = array_values(array_unique([$word, strtr($word, ',', '.'), strtr($word, '.', ',')]));
        $query->where(function (Builder $w) use ($column, $spellings, $raw) {
            foreach ($spellings as $s) {
                $raw ? $w->orWhereRaw("{$column} like ?", ['%'.self::escape($s).'%'])
                    : $w->orWhere($column, 'like', '%'.self::escape($s).'%');
            }
        });
    }

    /**
     * Order matches: one's own foods first; then a strong match before a weak one, and only then
     * the catalogue tier (TIER_SQL), so a weak match in the Serbian catalogue never buries a
     * product named exactly so, and an English word finds the Serbian row it names. Strong, best
     * first: the name is the text; the name starts with it, or a spelling (an alias, the brand) is
     * exactly it; the words of the name start with its words; a spelling (the English name, an
     * alias, the brand) starts with it. Weak: the name contains every word; only another spelling
     * has them.
     *
     * One expression (match_rank) carries the match and the tier, so every row is weighed once;
     * each regular expression sits behind a LIKE that rules most rows out first.
     */
    public static function rank(Builder $foods, string $q): void
    {
        $words = self::words($q);
        if ($words === []) {
            return;
        }
        $re = array_map(fn (string $w) => self::wordRegex($w), $words);
        $first = $words[0];
        $phrase = implode('[^[:alnum:]]+', $re);
        // the name is the text, or starts with it (its words in order)
        [$nameLike, $bn] = self::likeSql('foods.name_folded', $first, '{w}%');
        $exact = "({$nameLike} and foods.name_folded ~ ?)";
        $b0 = [...$bn, "^{$phrase}[^[:alnum:]]*\$"];
        $prefix = "({$nameLike} and foods.name_folded ~ ?)";
        $b1 = [...$bn, "^{$phrase}"];
        // a spelling of search_folded ("name | english | alias | brand") is, or starts with, the text
        [$spellLike, $bs] = self::likeSql('foods.search_folded', $first, '{w}%', '%| {w}%');
        $inSpelling = '(^|\| )'.implode('[^[:alnum:]|]+', $re);
        $spellExact = "({$spellLike} and foods.search_folded ~ ?)";
        $b1 = [...$b1, ...$bs, $inSpelling.'[^[:alnum:]|]*( \||$)'];
        $spellStart = "({$spellLike} and foods.search_folded ~ ?)";
        $b3 = [...$bs, $inSpelling];
        // every word starts a word of the name; every word is in the name
        $starts = [];
        $contains = [];
        $b2 = [];
        $b4 = [];
        foreach ($words as $i => $w) {
            [$in, $bw] = self::likeSql('foods.name_folded', $w, '%{w}%');
            $starts[] = "({$in} and foods.name_folded ~ ?)";
            array_push($b2, ...$bw);
            $b2[] = "(^|[^[:alnum:]]){$re[$i]}";
            $contains[] = $in;
            array_push($b4, ...$bw);
        }
        $tier = '('.self::TIER_SQL.') * 10';
        $rank = "case when {$exact} then {$tier} when {$prefix} or {$spellExact} then {$tier} + 1"
            .' when '.implode(' and ', $starts)." then {$tier} + 2 when {$spellStart} then {$tier} + 3"
            .' when '.implode(' and ', $contains)." then 100 + {$tier} + 4 else 100 + {$tier} + 5 end";
        $foods->selectRaw("({$rank}) as match_rank", [...$b0, ...$b1, ...$b2, ...$b3, ...$b4])
            ->orderByRaw('case when foods.user_id is not null then 0 else 1 end')
            ->orderBy('match_rank');
    }

    /**
     * `column like ...` for a word in one or more shapes (`{w}%`, `%{w}%`...), a decimal with
     * either separator; ORed.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function likeSql(string $column, string $word, string ...$shapes): array
    {
        $parts = [];
        $bindings = [];
        foreach (array_values(array_unique([$word, strtr($word, ',', '.'), strtr($word, '.', ',')])) as $spelling) {
            foreach ($shapes as $shape) {
                $parts[] = "{$column} like ?";
                $bindings[] = str_replace('{w}', self::escape($spelling), $shape);
            }
        }

        return ['('.implode(' or ', $parts).')', $bindings];
    }

    /** A folded word as a POSIX regular expression: a decimal's separator is either one; nothing else in a word is special. */
    private static function wordRegex(string $word): string
    {
        return (string) preg_replace('/[.,]/', '[.,]', $word);
    }

    /**
     * Open Food Facts rows that repeat one another exactly - the same brand, name, energy and
     * macros (one product under several barcodes or packages) - become one row in a search, where
     * the first of them stood: the one the user starred or used, else `label` before `web`, else
     * the one with the most portions, else the oldest. The barcode lookup still finds each.
     *
     * @param  Collection<int, Food>  $rows  ranked
     * @return Collection<int, Food>
     */
    public static function collapse(Collection $rows): Collection
    {
        $groups = [];
        foreach ($rows as $f) {
            $key = $f->user_id === null && $f->dataset === 'off'
                ? implode('|', [Text::fold($f->brand), $f->name_folded, $f->kcal, $f->protein_g, $f->carb_g, $f->fat_g])
                : 'id:'.$f->getKey();
            $groups[$key][] = $f;
        }
        $repeated = array_merge(...array_values(array_filter($groups, fn (array $g) => count($g) > 1)) ?: [[]]);
        if ($repeated === []) {
            return $rows->values();
        }
        $portions = FoodPortion::query()->whereIn('food_id', array_map(fn (Food $f) => (int) $f->getKey(), $repeated))
            ->groupBy('food_id')->selectRaw('food_id, count(*) as n')->pluck('n', 'food_id')->map(fn ($n) => (int) $n)->all();
        $score = fn (Food $f) => [
            (int) $f->getAttribute('fav') + min(1, (int) $f->getAttribute('uses')),
            $f->source?->rank() ?? 0,
            $portions[$f->getKey()] ?? 0,
            -(int) $f->getKey(),
        ];

        return collect(array_map(function (array $group) use ($score) {
            usort($group, fn (Food $a, Food $b) => $score($b) <=> $score($a));

            return $group[0];
        }, array_values($groups)));
    }

    /** Leave out the shared rows the user has an own copy of (the copy stands for them). */
    public static function withoutCopied(Context $ctx, Builder $foods): void
    {
        $foods->whereNotExists(fn ($s) => $s->from('foods as copy')->whereColumn('copy.copied_from_id', 'foods.id')
            ->where('copy.user_id', $ctx->user->getKey())->whereNull('copy.archived_at'));
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }

    /** @param array<string, mixed> $query */
    private static function slot(array $query): ?string
    {
        $slot = MealSlot::read($query['slot'] ?? null);

        return in_array($slot, MealShape::SLOTS, true) ? $slot : null;
    }
}
