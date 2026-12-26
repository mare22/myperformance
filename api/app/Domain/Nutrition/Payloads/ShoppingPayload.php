<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Payloads;

use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Portions;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\MealPlan;
use App\Models\MealPlanCooking;
use App\Models\MealPlanStaple;
use App\Models\Recipe;
use App\Models\ShoppingListItem;
use Illuminate\Support\Facades\DB;

/**
 * The Shopping screen: the list of a week's meal plan. Lines come from the plan - each cooking's
 * recipe items times cooking servings over recipe servings, each recipe entry's items times its
 * servings, and the sentences of staples and dishes in words read against the pantry - summed per
 * food in grams, and counted in the food's portion where the pantry knows one ("≈ 6 kom"). A line
 * the pantry cannot read is kept as words with no quantity (never dropped, never guessed).
 *
 * Lines are grouped by the one dish that needs them, `shared` when several do; staples apart;
 * the user's own lines last (`manual`). The list is stored: the first read of a planned week
 * makes it, checks persist, and regenerate() follows the plan again while keeping every check on
 * a line that stays and every manual line. `stale` says the plan changed since.
 */
final class ShoppingPayload
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx, string $day, bool $generateIfMissing = true): array
    {
        $start = $ctx->weekStartOf($day);
        $plan = MealPlan::query()->where('week_start', $start)->first();
        $lines = $plan === null ? [] : self::lines($plan);
        if ($plan !== null && $generateIfMissing && ! ShoppingListItem::query()->where('meal_plan_id', $plan->getKey())->where('source', 'plan')->exists() && $lines !== []) {
            self::store($plan, $lines);
        }

        $rows = ShoppingListItem::query()
            ->where(fn ($q) => $plan === null ? $q->whereNull('meal_plan_id') : $q->where('meal_plan_id', $plan->getKey())->orWhere(fn ($w) => $w->whereNull('meal_plan_id')->where('source', 'manual')))
            ->orderBy('position')->orderBy('id')->get();
        $pantry = Pantry::only($rows->pluck('food_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all());

        $groups = [];
        foreach ($rows as $row) {
            $key = $row->source?->value === 'plan' ? ($row->category ?: 'other') : 'manual';
            $groups[$key] ??= ['key' => $key, 'kind' => self::kindOf($key), 'label' => self::labelOf($key, $lines), 'items' => []];
            $groups[$key]['items'][] = self::row($row, $pantry);
        }
        $order = ['cook' => 0, 'recipe' => 1, 'shared' => 2, 'staple' => 3, 'free' => 4, 'other' => 5, 'manual' => 6];
        uasort($groups, fn ($a, $b) => [$order[$a['kind']] ?? 9, Text::fold((string) $a['label'])] <=> [$order[$b['kind']] ?? 9, Text::fold((string) $b['label'])]);

        $stored = $rows->filter(fn ($r) => $r->source?->value === 'plan');
        $items = $rows->count();
        $checked = $rows->filter(fn ($r) => $r->checked_at !== null)->count();

        return [
            'week_start' => $start,
            'week_end' => Dates::shift($start, 6),
            'prev_week' => Dates::shift($start, -7),
            'next_week' => Dates::shift($start, 7),
            'has_plan' => $plan !== null,
            'plan_id' => $plan?->getKey(),
            'generated' => $stored->isNotEmpty(),
            'stale' => $plan !== null && $stored->isNotEmpty() && self::signature($lines) !== self::storedSignature($stored->all()),
            'counts' => ['items' => $items, 'checked' => $checked, 'open' => $items - $checked],
            'groups' => array_values($groups),
            'caveats' => array_values(array_filter([
                $plan === null ? 'no_plan' : null,
                array_filter($lines, fn ($l) => $l['grams'] === null) !== [] ? 'lines_without_quantity' : null,
            ])),
        ];
    }

    /**
     * The plan's lines, summed by food (or by folded words): {key, food_id, name, grams, group,
     * for[]}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function lines(MealPlan $plan): array
    {
        $plan->loadMissing(['cookings', 'staples', 'entries']);
        $recipeIds = [...$plan->cookings->pluck('recipe_id')->filter()->all(), ...$plan->entries->pluck('recipe_id')->filter()->all()];
        $recipes = Recipe::query()->whereIn('id', array_values(array_unique($recipeIds)) ?: [0])->with('items')->get()->keyBy('id');
        $pantry = null;
        $lines = [];
        $add = function (?int $foodId, string $name, ?float $grams, string $group, string $for) use (&$lines) {
            $key = $foodId !== null ? "f{$foodId}" : 'n:'.Text::fold($name);
            $lines[$key] ??= ['key' => $key, 'food_id' => $foodId, 'name' => $name, 'grams' => 0.0, 'groups' => [], 'for' => []];
            $lines[$key]['grams'] = $grams === null || $lines[$key]['grams'] === null ? null : $lines[$key]['grams'] + $grams;
            $lines[$key]['groups'][$group] = true;
            $lines[$key]['for'][$for] = true;
        };
        $fromRecipe = function (Recipe $recipe, float $factor, string $group, string $for) use ($add) {
            foreach ($recipe->items as $item) {
                $add($item->food_id === null ? null : (int) $item->food_id, (string) ($item->name ?? $item->line),
                    $item->grams === null ? null : (float) $item->grams * $factor, $group, $for);
            }
        };
        $fromSentence = function (?string $sentence, float $times, string $group, string $for) use (&$pantry, $add) {
            $pantry ??= Pantry::load();
            $read = $pantry->readSentence($sentence);
            foreach ($read['items'] as $item) {
                $add($item['food_id'], $item['name'], $item['grams'] * $times, $group, $for);
            }
            foreach ($read['unresolved'] as $u) {
                $add(null, $u['line'], null, $group, $for);
            }
        };

        foreach ($plan->cookings as $cook) {
            $recipe = $cook->recipe_id !== null ? $recipes->get($cook->recipe_id) : null;
            if ($recipe === null || ! $recipe->servings) {
                $add(null, $cook->name, null, "cook:{$cook->getKey()}", $cook->name);

                continue;
            }
            $fromRecipe($recipe, (float) $cook->servings / (float) $recipe->servings, "cook:{$cook->getKey()}", $cook->name);
        }
        foreach ($plan->entries as $e) {
            $kind = $e->source_kind?->value;
            $n = (float) ($e->servings ?: 1.0);
            if ($kind === 'recipe') {
                $recipe = $e->recipe_id !== null ? $recipes->get($e->recipe_id) : null;
                if ($recipe !== null && $recipe->servings) {
                    $fromRecipe($recipe, $n / (float) $recipe->servings, "recipe:{$recipe->getKey()}", $recipe->name);
                }
            } elseif ($kind === 'staple') {
                $staple = $plan->staples->firstWhere('id', $e->meal_plan_staple_id);
                if ($staple !== null) {
                    $fromSentence($staple->sentence, $n, "staple:{$staple->getKey()}", $staple->name);
                }
            } elseif ($kind === 'free') {
                $fromSentence($e->sentence ?? $e->title, $n, 'free', $e->title);
            }
        }

        foreach ($lines as &$line) {
            $groups = array_keys($line['groups']);
            $line['group'] = count($groups) === 1 ? $groups[0] : 'shared';
            $line['for'] = array_keys($line['for']);
            $line['grams'] = $line['grams'] === null ? null : Num::round($line['grams'], 0);
            unset($line['groups']);
        }
        unset($line);

        return $lines;
    }

    /**
     * Write the plan's lines over the stored ones: a line that stays keeps its row and check, a new
     * one is added, one that left the plan goes; manual lines are never touched.
     *
     * @param  array<string, array<string, mixed>>  $lines
     */
    public static function store(MealPlan $plan, array $lines): void
    {
        DB::transaction(function () use ($plan, $lines) {
            MealPlan::query()->whereKey($plan->getKey())->lockForUpdate()->first();
            $stored = ShoppingListItem::query()->where('meal_plan_id', $plan->getKey())->where('source', 'plan')->get()
                ->keyBy(fn (ShoppingListItem $r) => self::keyOf($r));
            $position = 0;
            foreach ($lines as $key => $line) {
                $row = $stored->pull($key) ?? new ShoppingListItem(['meal_plan_id' => $plan->getKey(), 'source' => 'plan']);
                $row->fill([
                    'name' => mb_substr($line['name'], 0, 255),
                    'quantity' => $line['grams'],
                    'unit' => $line['grams'] === null ? null : 'g',
                    'food_id' => $line['food_id'],
                    'category' => mb_substr($line['group'], 0, 64),
                    'note' => mb_substr(implode(' · ', $line['for']), 0, 1000),
                    'position' => $position++,
                ]);
                $row->save();
            }
            foreach ($stored as $gone) {
                $gone->delete();
            }
        });
    }

    /** @return array<string, mixed> */
    public static function row(ShoppingListItem $row, Pantry $pantry): array
    {
        $count = null;
        if ($row->food_id !== null && $row->quantity !== null && $row->unit === 'g') {
            $portion = Portions::countable($pantry->portionsOf((int) $row->food_id));
            if ($portion !== null && $portion->grams > 0) {
                $count = ['unit' => $portion->unit, 'count' => Num::round($row->quantity / $portion->grams, 1), 'grams_each' => $portion->grams];
            }
        }

        return [
            'id' => $row->getKey(),
            'client_id' => $row->client_id,
            'source' => $row->source?->value,
            'name' => $row->name,
            'food_id' => $row->food_id,
            'quantity' => $row->quantity,
            'unit' => $row->unit,
            'grams' => $row->unit === 'g' ? $row->quantity : null,
            'portions' => $count,
            'for' => $row->source?->value === 'plan' && $row->note ? explode(' · ', $row->note) : [],
            'note' => $row->source?->value === 'plan' ? null : $row->note,
            'checked' => $row->checked_at !== null,
            'checked_at' => $row->checked_at?->toIso8601String(),
            'updated_at' => Stale::stamp($row->updated_at),
        ];
    }

    public static function keyOf(ShoppingListItem $row): string
    {
        return $row->food_id !== null ? "f{$row->food_id}" : 'n:'.Text::fold($row->name);
    }

    /** @param array<string, array<string, mixed>> $lines */
    private static function signature(array $lines): string
    {
        $parts = array_map(fn ($l) => $l['key'].'='.($l['grams'] ?? '-'), $lines);
        sort($parts);

        return implode('|', $parts);
    }

    /** @param list<ShoppingListItem> $rows */
    private static function storedSignature(array $rows): string
    {
        $parts = array_map(fn (ShoppingListItem $r) => self::keyOf($r).'='.($r->quantity === null ? '-' : Num::round((float) $r->quantity, 0)), $rows);
        sort($parts);

        return implode('|', $parts);
    }

    private static function kindOf(string $key): string
    {
        return match (true) {
            $key === 'manual' => 'manual',
            $key === 'shared' => 'shared',
            str_starts_with($key, 'cook:') => 'cook',
            str_starts_with($key, 'recipe:') => 'recipe',
            str_starts_with($key, 'staple:') => 'staple',
            $key === 'free' => 'free',
            default => 'other',
        };
    }

    /** @param array<string, array<string, mixed>> $lines */
    private static function labelOf(string $key, array $lines): ?string
    {
        if (in_array($key, ['manual', 'shared', 'free', 'other'], true)) {
            return null; // the screen words these
        }
        foreach ($lines as $l) {
            if ($l['group'] === $key) {
                return $l['for'][0] ?? null;
            }
        }
        [$kind, $id] = explode(':', $key) + [1 => null];

        return match ($kind) {
            'cook' => MealPlanCooking::query()->whereKey($id)->value('name'),
            'recipe' => Recipe::query()->whereKey($id)->value('name'),
            'staple' => MealPlanStaple::query()->whereKey($id)->value('name'),
            default => null,
        };
    }
}
