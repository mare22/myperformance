<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use App\Domain\Nutrition\Payloads\RecipesPayload;
use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Portions;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Payloads\Context;
use App\Models\Food;
use App\Models\Recipe;
use App\Models\RecipeItem;
use Illuminate\Support\Facades\DB;

/**
 * The recipe book's writes. A recipe made here is a list of pantry foods in amounts, costed at
 * once from their composition (items freeze their numbers; a later food edit does not rewrite
 * the recipe until it is saved again). `servings` divides; `cooked_g` (the weighed pot) is what
 * makes a serving's mass and per-100 g known. `version` moves whenever the ingredients, the
 * servings or the cooked mass change, so a logged serving can say it predates the change.
 * Deleting retires the recipe (archived_at): servings already logged keep their frozen numbers.
 */
final class RecipeWrites
{
    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, array $body): WriteResult
    {
        $data = self::validate($body, true);
        $cid = $data['client_id'] ?? null;
        $mine = fn (string $key) => Recipe::query()->where('client_id', $key)->first();
        if ($cid !== null && ($existing = $mine($cid)) !== null) {
            return new WriteResult(200, ['recipe' => RecipesPayload::detail($ctx, $existing), 'replayed' => true]);
        }
        [$recipe, $replayed] = ClientId::once($cid, function () use ($data) {
            $recipe = Recipe::query()->create([
                'client_id' => $data['client_id'] ?? null,
                'key' => self::freshKey($data['name']),
                'name' => trim($data['name']),
                'servings' => (float) $data['servings'],
                'cooked_g' => isset($data['cooked_g']) ? (float) $data['cooked_g'] : null,
                'note' => self::text($data['note'] ?? null),
                'status' => 'pending',
                'version' => 1,
                'parsed_by' => 'manual',
            ]);
            self::items($recipe, $data['items'] ?? []);

            return $recipe;
        }, $mine);
        if ($replayed) {
            return new WriteResult(200, ['recipe' => RecipesPayload::detail($ctx, $recipe), 'replayed' => true]);
        }

        return new WriteResult(201, ['recipe' => RecipesPayload::detail($ctx, $recipe->fresh()), 'replayed' => false]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, Recipe $recipe, array $body): WriteResult
    {
        Stale::check($recipe, $body, fn () => RecipesPayload::detail($ctx, $recipe));
        $data = self::validate($body, false);
        DB::transaction(function () use ($recipe, $data, $body) {
            $bump = false;
            if (Input::present($body, 'name')) {
                $recipe->name = trim((string) $data['name']);
            }
            if (Input::present($body, 'note')) {
                $recipe->note = self::text($data['note'] ?? null);
            }
            if (Input::present($body, 'servings')) {
                $bump = $bump || (float) $data['servings'] !== $recipe->servings;
                $recipe->servings = (float) $data['servings'];
            }
            if (Input::present($body, 'cooked_g')) {
                $new = isset($data['cooked_g']) ? (float) $data['cooked_g'] : null;
                $bump = $bump || $new !== $recipe->cooked_g;
                $recipe->cooked_g = $new;
            }
            if (Input::present($body, 'archived')) {
                $recipe->archived_at = ($data['archived'] ?? false) ? now() : null;
            }
            if (Input::present($body, 'items')) {
                self::items($recipe, $data['items'] ?? []);
                $bump = true;
            }
            if ($bump) {
                $recipe->version = $recipe->version + 1;
            }
            $recipe->save();
        });

        return new WriteResult(200, ['recipe' => RecipesPayload::detail($ctx, $recipe->fresh())]);
    }

    public static function archive(Context $ctx, Recipe $recipe): WriteResult
    {
        $recipe->archived_at = now();
        $recipe->save();

        return new WriteResult(200, ['recipe' => RecipesPayload::detail($ctx, $recipe->fresh())]);
    }

    /**
     * Replace the recipe's ingredient list: each item is a pantry food in grams (or an amount in a
     * unit the pantry knows for it), costed now. An item that names its `id` keeps its row.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private static function items(Recipe $recipe, array $items): void
    {
        $ids = array_values(array_unique(array_map(fn ($i) => (int) $i['food_id'], $items)));
        $pantry = Pantry::only($ids);
        $keep = [];
        $lines = [];
        $existing = $recipe->items()->get()->keyBy('id');
        foreach (array_values($items) as $position => $row) {
            $food = $pantry->food((int) $row['food_id']);
            if (! $food instanceof Food) {
                Input::fail("items.{$position}.food_id", 'not_found');
            }
            $amount = isset($row['amount']) ? (float) $row['amount'] : (isset($row['grams']) ? (float) $row['grams'] : null);
            $unit = isset($row['amount']) ? Portions::normalUnit($row['unit'] ?? null) : 'g';
            if ($amount === null) {
                Input::fail("items.{$position}.grams", 'required');
            }
            $grams = Portions::grams($amount, $unit, $pantry->portionsOf((int) $food->getKey()));
            if ($grams === null) {
                Input::fail("items.{$position}.unit", 'unknown_unit');
            }
            $unit = Portions::MASS_UNITS[$unit] ?? $unit;
            $line = trim((string) ($row['line'] ?? '')) ?: Text::sr($amount).' '.$unit.' '.$food->name;
            $attributes = [
                'position' => $position,
                'line' => $line,
                'name' => $food->name,
                'food_id' => $food->getKey(),
                'food_key' => $food->key,
                'qty' => $amount,
                'unit' => $unit,
                'basis' => 'pantry',
                'confidence' => MealWrites::confidence($food->source?->value),
            ] + Pantry::itemFor($food, $grams);
            $item = isset($row['id']) ? $existing->get((int) $row['id']) : null;
            if ($item instanceof RecipeItem) {
                $item->fill($attributes)->save();
            } else {
                $item = $recipe->items()->create($attributes);
            }
            $keep[] = $item->getKey();
            $lines[] = $line;
        }
        $recipe->items()->whereNotIn('id', $keep ?: [0])->delete();
        $recipe->sentence = implode("\n", $lines);
        $recipe->unresolved = null;
        $recipe->status = $items === [] ? 'pending' : 'parsed';
        $recipe->parsed_at = now();
        $recipe->parsed_by = 'manual';
        $recipe->corrected_by_athlete = true;
        $recipe->save();
        $recipe->unsetRelation('items');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function validate(array $body, bool $creating): array
    {
        $body = Input::decimals($body, ['servings', 'cooked_g']);
        if (isset($body['items']) && is_array($body['items'])) {
            foreach ($body['items'] as $i => $row) {
                if (is_array($row)) {
                    $body['items'][$i] = Input::decimals($row, ['grams', 'amount']);
                }
            }
        }
        $need = $creating ? 'required' : 'sometimes';

        return Input::validate($body, [
            'client_id' => ClientId::RULE,
            'name' => [$need, 'required', 'string', 'max:255'],
            'servings' => [$need, 'required', 'numeric', 'gt:0', 'max:60'],
            'cooked_g' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:5000'],
            'archived' => ['sometimes', 'boolean'],
            'items' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:60'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.food_id' => ['required', 'integer'],
            'items.*.grams' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.amount' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.unit' => ['nullable', 'string', 'max:64'],
            'items.*.line' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private static function freshKey(string $name): string
    {
        $base = Text::slug($name);
        $taken = Recipe::query()->where('key', 'like', $base.'%')->pluck('key')->all();
        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = "{$base}-{$n}";
        }

        return $key;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : null;

        return $text === '' ? null : $text;
    }
}
