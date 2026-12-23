<?php

declare(strict_types=1);

namespace App\Domain\Nutrition;

use App\Domain\Nutrition\Support\Totals;
use App\Models\Meal;
use Illuminate\Support\Collection;

/**
 * The food log over a window, read once: meals with their items by date, the day's totals and
 * its slots. The one place a slot is summed - the
 * diary's section heads, the meal plan's "eaten" and the stats all read it; no client sums a slot.
 *
 * A day's totals sum its costed meals only; `unparsed` counts the rest, so a day with a meal
 * waiting is a floor (`floor: true`, printed "≥"), never a light day. A day with no meal at all is
 * not logged (`logged: false`, totals null) - missing, not zero.
 */
final class DayLog
{
    /** @var array<string, list<Meal>> */
    private array $byDay = [];

    /** @var array<int, array<string, mixed>>|null current recipe views of the logged servings (read when a meal is shaped) */
    private ?array $recipes = null;

    /** @var array<int, list<array<string, mixed>>> meal id => its items' figures (raw, read once) */
    private array $figures = [];

    /** @var list<int> */
    private array $recipeIds;

    private function __construct(Collection $meals)
    {
        foreach ($meals as $meal) {
            $this->byDay[$meal->local_date->format('Y-m-d')][] = $meal;
            $rows = [];
            foreach ($meal->items as $item) {
                $raw = $item->getAttributes();
                $rows[] = array_intersect_key($raw, array_flip(Totals::FIGURES)) + array_fill_keys(Totals::FIGURES, null);
            }
            $this->figures[(int) $meal->getKey()] = $rows;
        }
        $this->recipeIds = $meals->pluck('recipe_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * The window's meals. `$light` reads only what totals need (the stats): its meals cannot be
     * shaped.
     */
    public static function load(string $start, string $end, bool $light = false): self
    {
        $query = Meal::query()->whereBetween('local_date', [$start, $end])
            ->orderBy('local_date')->orderByRaw('time nulls last')->orderBy('id');
        if ($light) {
            $query->select(['id', 'user_id', 'local_date', 'time', 'slot', 'status', 'recipe_id'])
                ->with(['items' => fn ($q) => $q->select(['id', 'user_id', 'meal_id', 'position', ...Totals::FIGURES])]);
        } else {
            $query->with(['items', 'photos']);
        }
        $log = new self($query->get());
        $log->light = $light;

        return $log;
    }

    private bool $light = false;

    /** @return list<Meal> */
    public function meals(string $day): array
    {
        return $this->byDay[$day] ?? [];
    }

    /** @return array<string, mixed> */
    public function shape(Meal $meal): array
    {
        if ($this->light) {
            throw new \LogicException('A light day log reads totals only; load it in full to shape meals.');
        }
        $this->recipes ??= RecipeView::many($this->recipeIds);

        return MealShape::meal($meal, $this->recipes);
    }

    /** @return list<array<string, mixed>> the figures of a costed meal's items (none while it waits) */
    private function itemsOf(Meal $meal): array
    {
        return $meal->status?->value === 'parsed' ? ($this->figures[(int) $meal->getKey()] ?? []) : [];
    }

    /**
     * What a day comes to: {logged, totals, unparsed, pending_ids, needs_input_ids, floor}.
     *
     * @return array<string, mixed>
     */
    public function day(string $day): array
    {
        $meals = $this->meals($day);
        $parsed = array_values(array_filter($meals, fn (Meal $m) => $m->status?->value === 'parsed'));
        $waiting = array_values(array_filter($meals, fn (Meal $m) => $m->status?->value !== 'parsed'));
        $items = [];
        foreach ($parsed as $m) {
            array_push($items, ...$this->itemsOf($m));
        }

        return [
            'logged' => $meals !== [],
            'meals' => count($meals),
            'totals' => Totals::of($items),
            'unparsed' => count($waiting),
            'floor' => $waiting !== [],
            'pending_ids' => array_map(fn (Meal $m) => $m->getKey(), $waiting),
            'needs_input_ids' => array_values(array_map(fn (Meal $m) => $m->getKey(),
                array_filter($waiting, fn (Meal $m) => $m->status?->value === 'needs_input'))),
        ];
    }

    /**
     * The day in its four slots, in the day's order, plus `slot: null` ("Bez obroka") when a meal
     * has none. Each: {slot, logged, totals (costed meals only), unparsed, floor, meals[]}.
     *
     * @return list<array<string, mixed>>
     */
    public function slots(string $day, bool $withMeals = true): array
    {
        $buckets = array_fill_keys(MealShape::SLOTS, []);
        $loose = [];
        foreach ($this->meals($day) as $meal) {
            $slot = $meal->slot?->value;
            if ($slot !== null && isset($buckets[$slot])) {
                $buckets[$slot][] = $meal;
            } else {
                $loose[] = $meal;
            }
        }
        $out = [];
        foreach ($buckets + ($loose === [] ? [] : ['' => $loose]) as $slot => $meals) {
            $parsed = array_filter($meals, fn (Meal $m) => $m->status?->value === 'parsed');
            $items = [];
            foreach ($parsed as $m) {
                array_push($items, ...$this->itemsOf($m));
            }
            $unparsed = count($meals) - count($parsed);
            $row = [
                'slot' => $slot === '' ? null : $slot,
                'logged' => $meals !== [],
                'totals' => Totals::of($items),
                'unparsed' => $unparsed,
                'floor' => $unparsed > 0,
                'meal_ids' => array_map(fn (Meal $m) => $m->getKey(), $meals),
            ];
            if ($withMeals) {
                $row['meals'] = array_map(fn (Meal $m) => $this->shape($m), $meals);
            }
            $out[] = $row;
        }

        return $out;
    }
}
