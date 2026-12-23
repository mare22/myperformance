<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use App\Domain\Training\Analytics\Num;
use App\Models\Food;
use App\Models\FoodPortion;
use Illuminate\Support\Collection;

/**
 * The foods a user can log with their portions, and a small strict line reader over them:
 * `3 jaja`, `60 g hleba`, `1 kriška hleba` become an item only when the words name exactly one
 * food (its name, key or an alias, folded) and the unit is one the pantry knows for it. No fuzzy scoring anywhere: a phrase that
 * lands on two foods lands on neither, and whatever cannot be read is returned as unresolved with
 * a reason code.
 *
 * The user's own foods are read once, in memory. The shared catalogue (tens of thousands of rows)
 * is asked only for a phrase none of them names, by an exact folded spelling, and only among its
 * curated rows - the ones with a Serbian name (language sr) and the ones with no
 * dataset - never a branded product's free-text name: own first, then the catalogue, and two
 * candidates in a tier still mean neither. The curated rows' spellings (about a thousand) are
 * read once per Pantry, on the first phrase one's own foods do not name; the food that matched,
 * with its portions, is then read by id.
 */
final class Pantry
{
    /** Number words a line may start with. */
    private const WORD_QTY = [
        'pola' => 0.5, 'cetvrt' => 0.25, 'jedan' => 1.0, 'jedna' => 1.0, 'jedno' => 1.0, 'jednu' => 1.0,
        'dva' => 2.0, 'dve' => 2.0, 'tri' => 3.0, 'cetiri' => 4.0, 'pet' => 5.0, 'sest' => 6.0,
        'sedam' => 7.0, 'osam' => 8.0, 'devet' => 9.0, 'deset' => 10.0, 'dvanaest' => 12.0,
    ];

    /** @var Collection<int, Food> by id */
    public readonly Collection $foods;

    /** @var array<int, list<FoodPortion>> food id => portions */
    private array $portions = [];

    /** @var array<string, list<int>> folded name / key / alias => food ids */
    private array $names = [];

    /** @var array<string, int|null> folded phrase => the one shared food it names (or none) */
    private array $shared = [];

    /** @var array<string, list<int>>|null folded spelling => curated shared food ids (read on first use) */
    private ?array $catalogueNames = null;

    private function __construct(Collection $foods, Collection $portions, private readonly bool $askCatalogue = false)
    {
        $this->foods = $foods->keyBy('id');
        foreach ($portions as $p) {
            $this->portions[(int) $p->food_id][] = $p;
        }
        foreach ($this->foods as $food) {
            $spellings = [Text::fold($food->name), Text::fold(str_replace('-', ' ', (string) $food->key))];
            foreach ((array) $food->aliases as $alias) {
                $spellings[] = Text::fold(str_replace('-', ' ', (string) $alias));
            }
            foreach (array_unique($spellings) as $s) {
                if ($s !== '') {
                    $this->names[$s][] = (int) $food->getKey();
                }
            }
        }
        foreach ($this->names as $s => $ids) {
            $this->names[$s] = array_values(array_unique($ids));
        }
    }

    /**
     * The signed-in user's own foods (archived ones left out), with the shared catalogue asked by
     * exact name for what they do not name.
     */
    public static function load(): self
    {
        $foods = Food::query()->whereNotNull('foods.user_id')->whereNull('archived_at')->get();
        $portions = $foods->isEmpty() ? collect()
            : FoodPortion::query()->whereIn('food_id', $foods->modelKeys())->get();

        return new self($foods, $portions, true);
    }

    /**
     * Only the named foods (and their portions), for a writer that needs a few.
     *
     * @param  list<int>  $ids
     */
    public static function only(array $ids): self
    {
        $foods = $ids === [] ? collect() : Food::query()->whereIn('id', $ids)->get();
        $portions = $foods->isEmpty() ? collect()
            : FoodPortion::query()->whereIn('food_id', $foods->modelKeys())->get();

        return new self($foods, $portions);
    }

    public function food(?int $id): ?Food
    {
        return $id === null ? null : $this->foods->get($id);
    }

    /** @return list<FoodPortion> */
    public function portionsOf(int $foodId): array
    {
        return $this->portions[$foodId] ?? [];
    }

    /** The one food a phrase names exactly, or null (none, or more than one): own first, then the catalogue. */
    public function byName(string $phrase): ?Food
    {
        $folded = Text::fold($phrase);
        $ids = $this->names[$folded] ?? [];
        if ($ids !== []) {
            return count($ids) === 1 ? $this->foods->get($ids[0]) : null;
        }
        if (! $this->askCatalogue || $folded === '') {
            return null;
        }
        if (! array_key_exists($folded, $this->shared)) {
            $this->shared[$folded] = $this->catalogue($folded);
        }

        return $this->shared[$folded] === null ? null : $this->foods->get($this->shared[$folded]);
    }

    /** The one curated shared food whose folded name, alias or other spelling is exactly the phrase. */
    private function catalogue(string $folded): ?int
    {
        if ($this->catalogueNames === null) {
            $this->catalogueNames = [];
            $rows = Food::shared()->whereNull('archived_at')
                ->where(fn ($q) => $q->whereNull('dataset')->orWhere('language', 'sr'))
                ->toBase()->get(['id', 'search_folded']);
            foreach ($rows as $row) {
                // search_folded joins every spelling with " | " (FoodText)
                foreach (array_unique(explode(' | ', (string) $row->search_folded)) as $spelling) {
                    if ($spelling !== '') {
                        $this->catalogueNames[$spelling][] = (int) $row->id;
                    }
                }
            }
        }
        $ids = $this->catalogueNames[$folded] ?? [];
        if (count($ids) !== 1) {
            return null;
        }
        if ($this->foods->has($ids[0])) {
            return $ids[0]; // read already, by another of its spellings
        }
        $food = Food::shared()->whereKey($ids[0])->first();
        if ($food === null) {
            return null;
        }
        $this->foods->put($food->getKey(), $food);
        foreach (FoodPortion::query()->where('food_id', $food->getKey())->get() as $p) {
            $this->portions[(int) $p->food_id][] = $p;
        }

        return (int) $food->getKey();
    }

    /**
     * A food item for $grams of a food: composition per 100 g times the mass, rounded to 0.1
     * (frozen once logged). A macro the food does not state stays null.
     *
     * @return array<string, mixed>
     */
    public static function itemFor(Food $food, float $grams): array
    {
        $factor = $grams / 100.0;
        $out = ['grams' => round($grams, 1)];
        foreach (['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'] as $column) {
            $value = $food->getAttribute($column);
            $out[$column] = $value === null ? null : Num::round((float) $value * $factor, 1);
        }

        return $out;
    }

    /**
     * Read a sentence the way a plan row or a wish is written (`3 jaja, 60g hleba i 50g ajvara`):
     * parts split on commas and " i ", each read by readLine(). `items` holds what was read,
     * `unresolved` what was not ({line, reason}); `totals` only when every part was read.
     *
     * @return array{items: list<array<string, mixed>>, unresolved: list<array{line: string, reason: string}>, totals: array<string, float|null>|null}
     */
    public function readSentence(?string $sentence): array
    {
        $text = trim((string) $sentence);
        if ($text === '') {
            return ['items' => [], 'unresolved' => [], 'totals' => null];
        }
        // "80g hleba" -> "80 g hleba"; a percent stays glued ("0%" is part of a yoghurt's name)
        $text = (string) preg_replace('/(\d)([^\d\s.,\/%])/u', '$1 $2', $text);
        $parts = array_values(array_filter(array_map('trim', preg_split('/,\s*|\s+i\s+/u', $text) ?: []), fn ($p) => $p !== ''));
        $items = [];
        $unresolved = [];
        foreach ($parts as $part) {
            $read = $this->readLine($part);
            if (isset($read['reason'])) {
                $unresolved[] = ['line' => $part, 'reason' => $read['reason']];
            } else {
                $items[] = $read;
            }
        }
        $totals = null;
        if ($items !== [] && $unresolved === []) {
            $totals = Totals::of($items);
        }

        return ['items' => $items, 'unresolved' => $unresolved, 'totals' => $totals];
    }

    /**
     * One line: [quantity] [unit, one or two words] food. Returns an item (food_id, name, qty,
     * unit, grams, kcal, macros) or ['reason' => code]: no_food (no single food has that exact
     * name), no_unit (the food has no such portion), no_quantity.
     *
     * @return array<string, mixed>
     */
    public function readLine(string $line): array
    {
        // a note to oneself after a spaced dash or a bracket is not an ingredient
        $line = trim((string) preg_split('/\s+[-–—]\s+|\s*\(/u', $line)[0]);
        $tokens = preg_split('/\s+/u', $line) ?: [];
        $qty = null;
        if ($tokens !== []) {
            $first = $tokens[0];
            if (preg_match('/^(\d+(?:[.,]\d+)?)(?:\/(\d+))?$/', $first, $m)) {
                $qty = (float) str_replace(',', '.', $m[1]);
                if (isset($m[2]) && (int) $m[2] > 0) {
                    $qty /= (int) $m[2];
                }
                array_shift($tokens);
            } elseif (isset(self::WORD_QTY[Text::fold($first)])) {
                $qty = self::WORD_QTY[Text::fold($first)];
                array_shift($tokens);
            }
        }
        if ($tokens === []) {
            return ['reason' => 'no_food'];
        }

        // the longest unit first (two words, one, none), and the rest must name one food
        for ($u = min(2, count($tokens) - 1); $u >= 0; $u--) {
            $unit = $u === 0 ? null : Text::fold(implode(' ', array_slice($tokens, 0, $u)));
            $food = $this->byName(implode(' ', array_slice($tokens, $u)));
            if ($food === null) {
                continue;
            }
            $portions = $this->portionsOf((int) $food->getKey());
            if ($unit === null) {
                // no unit: a count of the food's one countable portion ("3 jaja" with a "kom")
                $countable = Portions::countable($portions);
                if ($countable === null || $qty === null) {
                    return ['reason' => $qty === null ? 'no_quantity' : 'no_unit', 'food_id' => $food->getKey()];
                }
                $unit = (string) $countable->unit;
            }
            $amount = $qty ?? 1.0;
            $grams = Portions::grams($amount, $unit, $portions);
            if ($grams === null) {
                return ['reason' => 'no_unit', 'food_id' => $food->getKey()];
            }

            return [
                'food_id' => (int) $food->getKey(),
                'name' => $food->name,
                'qty' => $amount,
                'unit' => Portions::MASS_UNITS[$unit] ?? $unit,
                'line' => $line,
            ] + self::itemFor($food, $grams);
        }

        return ['reason' => 'no_food'];
    }
}
