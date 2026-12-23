<?php

declare(strict_types=1);

namespace App\Domain\Nutrition;

use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Analytics\Num;
use App\Models\MealPlanCooking;
use App\Models\MealPlanEntry;
use App\Models\MealPlanStaple;
use App\Models\MealPlanWish;
use App\Models\Recipe;

/**
 * What a planned meal or a wish comes to,
 * from the same two sources a logged meal is costed from - a recipe serving
 * times the servings, or a sentence read against the pantry line by line - or null, never a
 * guess. One line the pantry cannot read makes the whole sentence unknown (a half-costed
 * breakfast summed as whole is the missing-is-zero error). Eating out has no sentence and stays
 * the author's kcal or range.
 */
final class PlanCosting
{
    private const FIGURES = ['kcal', 'protein_g', 'carb_g', 'fat_g'];

    /** @var array<string, int> folded recipe name => id (the first id when two share a name) */
    private array $byName = [];

    /** @var array<int, array<string, mixed>|null> RecipeView by id, read when first needed (null: no such recipe) */
    private array $views = [];

    private ?Pantry $pantry = null;

    private function __construct()
    {
        foreach (Recipe::query()->whereNull('archived_at')->orderBy('id')->get(['id', 'name']) as $r) {
            $this->byName[Text::fold($r->name)] ??= (int) $r->getKey();
        }
    }

    /**
     * Costing for a week or a wish list. Recipes are read when an entry or a wish names one (the
     * ids given here in one query), the pantry when a sentence has to be read.
     *
     * @param  list<int>  $recipeIds
     */
    public static function load(array $recipeIds = []): self
    {
        $self = new self;
        $self->preload($recipeIds);

        return $self;
    }

    /** @param list<int> $ids */
    public function preload(array $ids): void
    {
        $ids = array_values(array_diff(array_unique(array_map('intval', array_filter($ids))), array_keys($this->views)));
        if ($ids === []) {
            return;
        }
        foreach ($ids as $id) {
            $this->views[$id] = null;
        }
        foreach (Recipe::query()->whereIn('id', $ids)->with('items')->get() as $r) {
            $this->views[(int) $r->getKey()] = RecipeView::build($r, [], false);
        }
    }

    /** @return array<string, mixed>|null the recipe's view (archived ones included), null when there is none */
    public function recipe(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        if (! array_key_exists($id, $this->views)) {
            $this->preload([$id]);
        }

        return $this->views[$id];
    }

    public function pantry(): Pantry
    {
        return $this->pantry ??= Pantry::load();
    }

    /**
     * @return array{kcal: ?int, kcal_range: ?array{0: int, 1: int}, kcal_estimate: bool, macros: ?array<string, float>, macros_basis: ?string, unresolved: list<array<string, string>>}
     */
    public function entry(MealPlanEntry $e, ?MealPlanCooking $cook, ?MealPlanStaple $staple): array
    {
        $kind = $e->source_kind?->value;
        $n = (float) ($e->servings ?: 1.0);
        $macros = null;
        $basis = null;
        $unresolved = [];
        if ($kind === 'cook' || $kind === 'recipe') {
            $recipeId = $kind === 'cook' ? $cook?->recipe_id : $e->recipe_id;
            [$macros, $basis] = $this->fromRecipe($recipeId, $n);
        } elseif ($kind === 'staple' || $kind === 'free') {
            $sentence = $kind === 'staple' ? $staple?->sentence : ($e->sentence ?? $e->title);
            $read = $this->pantry()->readSentence($sentence);
            $unresolved = $read['unresolved'];
            if ($read['totals'] !== null && ! in_array(null, array_intersect_key($read['totals'], array_flip(self::FIGURES)), true)) {
                $macros = array_map(fn ($f) => $read['totals'][$f] * $n, array_combine(self::FIGURES, self::FIGURES));
                $basis = 'pantry';
            }
        }

        $kcal = $e->kcal;
        $estimate = (bool) $e->kcal_estimate;
        $range = $e->kcal_min !== null && $e->kcal_max !== null ? [$e->kcal_min, $e->kcal_max] : null;
        if ($kcal === null && $range === null && $kind === 'staple' && $staple?->kcal !== null) {
            // a meal row that leaves the column blank means "the staple's", times the servings
            $kcal = Num::roundInt($staple->kcal * $n);
            $estimate = (bool) $staple->kcal_estimate;
        }
        if ($macros !== null) {
            // the warehouse's number beats the author's estimate
            $kcal = Num::roundInt($macros['kcal']);
            $estimate = false;
            $range = null;
        }

        return [
            'kcal' => $kcal,
            'kcal_range' => $range,
            'kcal_estimate' => $estimate,
            'macros' => $macros === null ? null : [
                'protein_g' => Num::round($macros['protein_g'], 1),
                'carb_g' => Num::round($macros['carb_g'], 1),
                'fat_g' => Num::round($macros['fat_g'], 1),
            ],
            'macros_basis' => $basis,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * A wish: a recipe (named, or a text that is exactly a recipe's name, accent-blind) times the
     * servings, else the text read against the pantry; unresolved says why otherwise.
     *
     * @return array<string, mixed>
     */
    public function wish(MealPlanWish $w): array
    {
        $n = (float) ($w->servings ?: 1.0);
        $text = (string) $w->text;
        $recipeId = $w->recipe_id !== null ? (int) $w->recipe_id : ($this->byName[Text::fold($text)] ?? null);
        $view = $this->recipe($recipeId);
        $totals = null;
        $basis = null;
        $unresolved = [];
        if ($recipeId !== null && $view === null) {
            $unresolved[] = ['line' => $text, 'reason' => 'recipe_missing'];
        } elseif ($view !== null) {
            [$totals, $basis] = $this->fromRecipe($recipeId, $n);
            if ($totals === null) {
                $unresolved[] = ['line' => $text, 'reason' => 'recipe_not_costed'];
            }
        } else {
            $read = $this->pantry()->readSentence($text);
            $unresolved = $read['unresolved'];
            if ($read['totals'] !== null && ! in_array(null, array_intersect_key($read['totals'], array_flip(self::FIGURES)), true)) {
                $totals = array_map(fn ($f) => $read['totals'][$f] * $n, array_combine(self::FIGURES, self::FIGURES));
                $basis = 'pantry';
            } elseif ($unresolved === []) {
                $unresolved[] = ['line' => $text, 'reason' => 'no_food'];
            }
        }

        return [
            'id' => $w->getKey(),
            'client_id' => $w->client_id,
            'text' => $text,
            'servings' => $w->servings,
            'recipe' => $view === null ? ($recipeId === null ? null : ['id' => $recipeId, 'name' => null])
                : ['id' => $recipeId, 'name' => $view['name']],
            'kcal' => $totals === null ? null : Num::roundInt($totals['kcal']),
            'macros' => $totals === null ? null : [
                'protein_g' => Num::round($totals['protein_g'], 1),
                'carb_g' => Num::round($totals['carb_g'], 1),
                'fat_g' => Num::round($totals['fat_g'], 1),
            ],
            'basis' => $basis,
            'unresolved' => $unresolved,
            'used_in_week' => $w->used_in_week?->format('Y-m-d'),
            'created_at' => $w->created_at?->toIso8601String(),
        ];
    }

    /** @return array{0: ?array<string, float>, 1: ?string} */
    private function fromRecipe(?int $recipeId, float $n): array
    {
        $view = $this->recipe($recipeId);
        $per = $view['per_serving'] ?? null;
        if ($view === null || ! $view['loggable'] || $per === null) {
            return [null, null];
        }
        foreach (self::FIGURES as $f) {
            if ($per[$f] === null) {
                return [null, null];
            }
        }

        return [array_map(fn ($f) => (float) $per[$f] * $n, array_combine(self::FIGURES, self::FIGURES)), 'recipe'];
    }
}
