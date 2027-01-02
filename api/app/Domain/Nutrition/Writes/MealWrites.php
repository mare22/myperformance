<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\Payloads\DiaryPayload;
use App\Domain\Nutrition\RecipeView;
use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Portions;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Photos\PhotoWrites;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\Recipe;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Writes to the food log (the diary). Every create is a meal with a client_id: a food in an amount
 * (`food`), kcal and maybe macros without a food (`quick`), a frozen recipe serving (`recipe`), or
 * a sentence stored verbatim and left waiting to be processed (`sentence`; processing costs it).
 * The slot is the user's choice, never derived from the time.
 *
 * A logged item's numbers are frozen: a later change to the food or the recipe never rewrites
 * them. Editing an amount rescales the item's own numbers; a sentence the user typed is never
 * edited (a structured entry's sentence is a description the server writes and keeps in step).
 *
 * Every answer carries the day as the diary draws it (`day`), so a phone never follows a write with
 * a read.
 *
 * Any create may carry `photos` ([{id, kind?}], uploads of POST /api/v1/photos; PhotoWrites::attach),
 * put on the meal in the same transaction; a sentence may then be empty ("a photo of the plate",
 * or a few words beside a label's photo) and waits for processing like any other.
 */
final class MealWrites
{
    public const KINDS = ['food', 'quick', 'recipe', 'sentence'];

    private const MAX_AMOUNT = 100000;

    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, array $body): WriteResult
    {
        $body = Input::slots(Input::decimals($body, ['amount', 'servings', 'grams', 'kcal', 'protein_g', 'carb_g', 'fat_g']), ['slot']);
        $common = Input::validate($body, [
            'kind' => ['required', Rule::in(self::KINDS)],
            'client_id' => ClientId::RULE,
            'date' => ['nullable', 'date_format:Y-m-d'],
            'slot' => ['nullable', Rule::in(MealShape::SLOTS)],
            'time' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $date = $common['date'] ?? $ctx->today;
        self::checkDate($ctx, $date, 'date');
        $photos = PhotoWrites::read($body);

        if (($cid = $common['client_id'] ?? null) !== null && ($existing = Meal::query()->where('client_id', $cid)->first()) !== null) {
            return new WriteResult(200, ['meal' => self::shape($existing), 'day' => DiaryPayload::build($ctx, $existing->local_date->format('Y-m-d')), 'replayed' => true]);
        }

        $meal = [
            'client_id' => $cid,
            'local_date' => $date,
            'time' => $common['time'] ?? CarbonImmutable::now($ctx->timezone)->format('H:i'),
            'slot' => $common['slot'] ?? null,
            'note' => $common['note'] ?? null,
        ];

        [$created, $replayed] = ClientId::once($cid, function () use ($meal, $body, $photos) {
            // the server's own count wins over any "_photos" a client might send
            $made = self::make($meal, ['_photos' => count($photos)] + $body);
            PhotoWrites::attach($made, $photos);

            return $made;
        }, fn (string $key) => Meal::query()->where('client_id', $key)->first());
        if ($replayed) {
            return new WriteResult(200, ['meal' => self::shape($created), 'day' => DiaryPayload::build($ctx, $created->local_date->format('Y-m-d')), 'replayed' => true]);
        }

        return new WriteResult(201, ['meal' => self::shape($created), 'day' => DiaryPayload::build($ctx, $date), 'replayed' => false]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, Meal $meal, array $body): WriteResult
    {
        Stale::check($meal, $body, fn () => self::shape($meal));
        if (Input::present($body, 'sentence')) {
            Input::fail('sentence', 'immutable');
        }
        $body = Input::slots($body, ['slot']);
        $data = Input::validate($body, [
            'slot' => ['nullable', Rule::in(MealShape::SLOTS)],
            'time' => ['nullable', 'date_format:H:i'],
            'local_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $from = $meal->local_date->format('Y-m-d');
        if (isset($data['local_date'])) {
            self::checkDate($ctx, $data['local_date'], 'local_date');
        }
        foreach (['slot', 'time', 'local_date', 'note'] as $key) {
            if (Input::present($body, $key)) {
                $meal->setAttribute($key, $data[$key] ?? null);
            }
        }
        $meal->save();
        $to = $meal->local_date->format('Y-m-d');

        return new WriteResult(200, ['meal' => self::shape($meal->fresh() ?? $meal), 'day' => DiaryPayload::build($ctx, $to)]
            + ($from !== $to ? ['from_day' => DiaryPayload::build($ctx, $from)] : []));
    }

    public static function delete(Context $ctx, Meal $meal): WriteResult
    {
        $date = $meal->local_date->format('Y-m-d');
        $id = $meal->getKey();
        $meal->delete();

        return new WriteResult(200, ['deleted' => $id, 'day' => DiaryPayload::build($ctx, $date)]);
    }

    /**
     * Copy a slot of one day (or the whole day: from_slot "all", slots kept) into another day,
     * e.g. yesterday's breakfast into today. Each copied meal takes `<client_id>:<n>`, so a replay
     * answers the same copies.
     *
     * `item_ids` copies only those items of the slot (one food from the diary's row, or the ticked
     * part of a meal): every id must be an item of a costed meal on from_date in from_slot, or it is
     * a 422 and nothing is copied. A meal keeps its place and time with just the chosen items; a
     * waiting sentence has no items, so it is never part of such a copy.
     *
     * @param  array<string, mixed>  $body
     */
    public static function copySlot(Context $ctx, array $body): WriteResult
    {
        $body = Input::slots($body, ['from_slot', 'to_slot']);
        $data = Input::validate($body, [
            'client_id' => ClientId::RULE,
            'from_date' => ['required', 'date_format:Y-m-d'],
            'from_slot' => ['nullable', Rule::in([...MealShape::SLOTS, 'all'])],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'to_slot' => ['nullable', Rule::in(MealShape::SLOTS)],
            'item_ids' => ['sometimes', 'array', 'min:1', 'max:200'],
            'item_ids.*' => ['integer', 'distinct'],
        ]);
        $to = $data['to_date'] ?? $ctx->today;
        self::checkDate($ctx, $to, 'to_date');
        $cid = $data['client_id'] ?? null;
        $copiesOf = function (string $key) {
            $rows = Meal::query()->where('client_id', 'like', str_replace(['%', '_'], ['\%', '\_'], mb_substr($key, 0, 58)).':%')->orderBy('id')->get();

            return $rows->isEmpty() ? null : $rows->all();
        };
        if ($cid !== null && ($replayed = $copiesOf($cid)) !== null) {
            return new WriteResult(200, ['meals' => array_map(fn (Meal $m) => self::shape($m), $replayed),
                'day' => DiaryPayload::build($ctx, $to), 'replayed' => true]);
        }
        $fromSlot = $data['from_slot'] ?? null;
        $query = Meal::query()->where('local_date', $data['from_date'])->with('items')->orderByRaw('time nulls last')->orderBy('id');
        if ($fromSlot === null) {
            $query->whereNull('slot');
        } elseif ($fromSlot !== 'all') {
            $query->where('slot', $fromSlot);
        }
        $source = $query->get();
        $itemIds = isset($data['item_ids']) ? array_map('intval', $data['item_ids']) : null;
        if ($itemIds !== null) {
            // the query is the user's own (BelongsToUser): another user's id is simply not among these
            $known = $source->filter(fn (Meal $m) => $m->status?->value === 'parsed')
                ->flatMap(fn (Meal $m) => $m->items->map(fn (MealItem $i) => (int) $i->getKey()))->all();
            if (array_diff($itemIds, $known) !== []) {
                Input::fail('item_ids', 'not_found');
            }
            $source = $source->filter(fn (Meal $m) => $m->items->contains(fn (MealItem $i) => in_array((int) $i->getKey(), $itemIds, true)));
        }
        if ($source->isEmpty()) {
            Input::fail('from_slot', 'nothing_to_copy');
        }
        [$copies, $replayed] = ClientId::once($cid, function () use ($source, $to, $fromSlot, $data, $body, $cid, $itemIds) {
            $out = [];
            foreach ($source->values() as $n => $meal) {
                $slot = $fromSlot === 'all' || ! Input::present($body, 'to_slot') ? $meal->slot?->value : ($data['to_slot'] ?? null);
                $out[] = self::duplicate($meal, $to, $slot, $meal->time, $cid === null ? null : ClientId::child($cid, $n + 1), $itemIds);
            }

            return $out;
        }, $copiesOf);
        if ($replayed) {
            return new WriteResult(200, ['meals' => array_map(fn (Meal $m) => self::shape($m), $copies),
                'day' => DiaryPayload::build($ctx, $to), 'replayed' => true]);
        }

        return new WriteResult(201, ['meals' => array_map(fn (Meal $m) => self::shape($m), $copies),
            'day' => DiaryPayload::build($ctx, $to), 'replayed' => false]);
    }

    /**
     * Change one item: the amount (a food or a costed line: its own numbers rescale), the servings
     * of a recipe serving (rescaled from the frozen per-serving figures), or a quick add's kcal,
     * macros and label.
     *
     * @param  array<string, mixed>  $body
     */
    public static function updateItem(Context $ctx, MealItem $item, array $body): WriteResult
    {
        $meal = $item->meal()->firstOrFail();
        Stale::check($item, $body, fn () => MealShape::item($item, $meal));
        $body = Input::decimals($body, ['amount', 'servings', 'grams', 'kcal', 'protein_g', 'carb_g', 'fat_g']);
        $kind = MealShape::itemKind($item, $meal);
        $data = Input::validate($body, [
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT],
            'unit' => ['nullable', 'string', 'max:64'],
            'portion_id' => ['nullable', 'integer'],
            'servings' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:60'],
            'grams' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT, 'prohibits:servings'],
            'kcal' => ['sometimes', 'required', 'numeric', 'min:0', 'max:20000'],
            'protein_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'carb_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'fat_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($item, $meal, $kind, $data, $body) {
            if ($kind === 'quick') {
                foreach (['kcal', 'protein_g', 'carb_g', 'fat_g'] as $key) {
                    if (Input::present($body, $key)) {
                        $item->setAttribute($key, isset($data[$key]) ? Num::round((float) $data[$key], 1) : null);
                    }
                }
                if (Input::present($body, 'name')) {
                    $item->name = trim((string) ($data['name'] ?? ''));
                    $meal->sentence = $item->name;
                }
            } elseif ($kind === 'recipe') {
                $old = (float) ($item->servings ?: $item->qty ?: 1.0);
                $grams = isset($data['grams']) ? (float) $data['grams'] : null;
                if ($grams !== null) {
                    // by weight: the serving's mass is what this item weighed per serving when logged
                    $servingG = $item->grams !== null && (float) $item->grams > 0 ? (float) $item->grams / $old : null;
                    if ($servingG === null) {
                        Input::fail('grams', 'serving_mass_unknown');
                    }
                    $data['servings'] = $grams / $servingG;
                    if ($data['servings'] > 60) {
                        Input::fail('grams', 'max');
                    }
                }
                if (isset($data['servings']) || isset($data['amount'])) {
                    $servings = (float) ($data['servings'] ?? $data['amount']);
                    $per = is_array($meal->recipe_per_serving) ? $meal->recipe_per_serving : null;
                    self::rescale($item, $servings / $old, $per, $servings);
                    if ($grams !== null) {
                        $item->grams = Num::round($grams, 1);
                    }
                    $item->servings = $servings;
                    $item->qty = $servings;
                    $meal->recipe_servings = $servings;
                    $meal->sentence = self::recipeSentence($item->name, $servings, $grams);
                }
            } else {
                if (isset($data['amount']) || isset($data['portion_id']) || Input::present($body, 'unit')) {
                    $amount = (float) ($data['amount'] ?? $item->qty ?? $item->grams ?? 0);
                    $unit = $item->unit;
                    $portions = [];
                    if ($item->food_id !== null) {
                        $portions = FoodPortion::query()->where('food_id', $item->food_id)->get()->all();
                    }
                    if (isset($data['portion_id'])) {
                        $portion = collect($portions)->first(fn (FoodPortion $p) => (int) $p->getKey() === (int) $data['portion_id']);
                        if ($portion === null) {
                            Input::fail('portion_id', 'not_found');
                        }
                        $unit = $portion->unit;
                    } elseif (Input::present($body, 'unit')) {
                        $unit = Portions::normalUnit($data['unit'] ?? null);
                    }
                    $grams = Portions::grams($amount, $unit, $portions);
                    if ($grams === null) {
                        Input::fail('unit', 'unknown_unit');
                    }
                    if (! $item->grams) {
                        Input::fail('amount', 'not_rescalable');
                    }
                    self::rescale($item, $grams / (float) $item->grams);
                    $item->grams = $grams;
                    $item->qty = $amount;
                    $item->unit = Portions::MASS_UNITS[$unit] ?? $unit;
                    if ($meal->source?->value === 'manual') {
                        $meal->sentence = self::foodSentence($item->name, $amount, (string) $item->unit);
                    }
                }
            }
            $item->save();
            if ($meal->isDirty()) {
                $meal->save();
            } else {
                $meal->touch();
            }
        });

        $fresh = $item->fresh() ?? $item;
        $meal = $meal->fresh() ?? $meal;

        return new WriteResult(200, ['item' => MealShape::item($fresh, $meal), 'meal' => self::shape($meal),
            'day' => DiaryPayload::build($ctx, $meal->local_date->format('Y-m-d'))]);
    }

    /** Delete one item; the meal goes with its last item (a costed meal with nothing in it would read as 0 kcal). */
    public static function deleteItem(Context $ctx, MealItem $item): WriteResult
    {
        $meal = $item->meal()->firstOrFail();
        $date = $meal->local_date->format('Y-m-d');
        $mealGone = DB::transaction(function () use ($item, $meal) {
            $item->delete();
            if (! $meal->items()->exists()) {
                $meal->delete();

                return true;
            }
            $meal->touch();

            return false;
        });

        return new WriteResult(200, ['deleted_item' => $item->getKey(), 'deleted_meal' => $mealGone ? $meal->getKey() : null,
            'day' => DiaryPayload::build($ctx, $date)]);
    }

    // ------------------------------------------------------------------------------ processing

    /** Confidence order, strongest first (a costed item takes the weaker of its two halves). */
    private const CONFIDENCE = ['high' => 3, 'medium' => 2, 'low' => 1];

    /**
     * Cost one waiting meal (a typed sentence, `pending` or `needs_input`): the AI's "Process"
     * (cost_meal), on the same rules as the manual writes. One call, one transaction,
     * because it is one fact: what the pantry learns and the items that use it land together.
     *
     * Body: `foods[]` new foods of one's own (FoodWrites::create; a name the user's own pantry
     * already has exactly updates that food instead, under the source rank), `portions[]` unit ->
     * grams on an existing food (one's own: FoodWrites::update; a shared one: the user's own copy,
     * FoodWrites::copy, and the items of this call that name the shared food use the copy),
     * `items[]` each `{line, food_id | food (a ref from foods[]), amount, unit}` or `{line,
     * recipe_id, servings}` or `{line, name, kcal, macros..., grams?}` (an estimate without a food),
     * with `confidence` and `assumption`; or `question` alone (the meal waits for the user:
     * `needs_input`, no items). Items costed the way POST /meals costs a food or a recipe serving
     * (Portions::grams, Pantry::itemFor, RecipeView per serving); numbers frozen once written.
     *
     * Never `athlete` as a source (that rank is the user's alone). A weaker source never overwrites
     * a stronger one: what was not written is in `learned.refused`, never dropped. A meal already
     * costed is 409 `already_costed`.
     *
     * @param  array<string, mixed>  $body
     */
    public static function applyParse(Context $ctx, Meal $meal, array $body, string $parsedBy = 'ai'): WriteResult
    {
        /** @var Meal $meal */
        $meal = Meal::query()->whereKey($meal->getKey())->lockForUpdate()->firstOrFail();
        if (! in_array($meal->status?->value, ['pending', 'needs_input'], true)) {
            self::conflict('already_costed', 'This meal is costed already; a costed meal is changed by its items, not processed again.');
        }
        $sources = ['label', 'web', 'estimate'];
        $data = Input::validate($body, [
            'question' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array', 'max:40'],
            'items.*.line' => ['required', 'string', 'max:500'],
            'items.*.food_id' => ['nullable', 'integer'],
            'items.*.food' => ['nullable', 'string', 'max:64'],
            'items.*.recipe_id' => ['nullable', 'integer'],
            'items.*.servings' => ['nullable', 'numeric', 'gt:0', 'max:60'],
            'items.*.amount' => ['nullable', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT],
            'items.*.unit' => ['nullable', 'string', 'max:64'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
            'items.*.kcal' => ['nullable', 'numeric', 'min:0', 'max:20000'],
            'items.*.protein_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'items.*.carb_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'items.*.fat_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'items.*.ethanol_g' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'items.*.grams' => ['nullable', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT],
            'items.*.confidence' => ['required', Rule::in(array_keys(self::CONFIDENCE))],
            'items.*.assumption' => ['nullable', 'string', 'max:500'],
            'foods' => ['nullable', 'array', 'max:20'],
            'foods.*.ref' => ['required', 'string', 'max:64'],
            'foods.*.source' => ['required', Rule::in($sources)],
            'foods.*.portions.*.source' => ['nullable', Rule::in($sources)],
            'portions' => ['nullable', 'array', 'max:30'],
            'portions.*.food_id' => ['required', 'integer'],
            'portions.*.unit' => ['required', 'string', 'max:64'],
            'portions.*.grams' => ['required', 'numeric', 'gt:0', 'max:5000'],
            'portions.*.source' => ['required', Rule::in($sources)],
            'portions.*.note' => ['nullable', 'string', 'max:500'],
        ]);
        $items = array_values($data['items'] ?? []);
        $question = isset($data['question']) ? trim((string) $data['question']) : '';
        if ($items === [] && $question === '') {
            Input::fail('items', 'items_or_question');
        }

        $learned = ['foods_created' => [], 'foods_updated' => [], 'portions' => 0, 'copied' => [], 'refused' => []];

        if ($items === []) {
            // parked on a question only the user can answer: no items (a floor, not zeros)
            $meal->items()->delete();
            $meal->fill(['status' => 'needs_input', 'question' => $question, 'parsed_at' => null, 'parsed_by' => null]);
            $meal->save();

            return new WriteResult(200, ['meal' => self::shape($meal->fresh() ?? $meal), 'learned' => $learned,
                'day' => DiaryPayload::build($ctx, $meal->local_date->format('Y-m-d'))]);
        }

        $ownBefore = Food::ownedBy($ctx->user)->pluck('id')->map(fn ($id) => (int) $id)->flip();

        // 1. what the pantry learns: new foods (or an exact own name: an update under the rank)
        $refs = [];
        $pantry = Pantry::load();
        foreach (array_values($body['foods'] ?? []) as $i => $food) {
            $food = is_array($food) ? $food : [];
            $ref = (string) ($food['ref'] ?? '');
            $fields = array_diff_key($food, ['ref' => 1]);
            $existing = $pantry->byName((string) ($food['name'] ?? ''));
            if ($existing !== null && ! $existing->isShared()) {
                $result = FoodWrites::update($ctx, $existing, $fields);
                $refs[$ref] = (int) $existing->getKey();
                $learned['foods_updated'][] = ['ref' => $ref, 'food_id' => (int) $existing->getKey()];
                foreach ($result->body['refused'] ?? [] as $r) {
                    $learned['refused'][] = ['food_id' => (int) $existing->getKey(), 'name' => $existing->name] + $r;
                }

                continue;
            }
            try {
                $result = FoodWrites::create($ctx, $fields);
            } catch (HttpResponseException $e) {
                throw self::nested($e, "foods.{$i}");
            }
            $refs[$ref] = (int) $result->body['food']['id'];
            $learned['foods_created'][] = ['ref' => $ref, 'food_id' => $refs[$ref], 'name' => $result->body['food']['name']];
        }

        // 2. portions on existing foods: one's own merged by unit, a shared one through the user's own copy
        $copies = [];
        foreach (array_values($data['portions'] ?? []) as $i => $portion) {
            $food = Food::query()->whereKey((int) $portion['food_id'])->first();
            if ($food === null) {
                Input::fail("portions.{$i}.food_id", 'not_found');
            }
            $row = ['unit' => $portion['unit'], 'grams' => $portion['grams'], 'source' => $portion['source'], 'note' => $portion['note'] ?? null];
            if ($food->isShared()) {
                $result = FoodWrites::copy($ctx, $food, ['portions' => [$row]]);
                $copies[(int) $food->getKey()] = (int) $result->body['food']['id'];
                $learned['copied'][] = ['shared_food_id' => (int) $food->getKey(), 'own_copy_id' => $copies[(int) $food->getKey()]];
            } else {
                $result = FoodWrites::update($ctx, $food, ['portions' => [$row]]);
            }
            $learned['portions']++;
            foreach ($result->body['refused'] ?? [] as $r) {
                $learned['refused'][] = ['food_id' => (int) $food->getKey(), 'name' => $food->name] + $r;
            }
        }

        // 3. the items, costed as the manual writes cost them
        $rows = [];
        foreach ($items as $i => $item) {
            $rows[] = self::parsedItem($item, $i, $refs, $copies, $ownBefore);
        }

        $meal->items()->delete();
        foreach ($rows as $position => $row) {
            $meal->items()->create(['position' => $position] + array_diff_key($row, ['_recipe_version' => 1, '_per_serving' => 1]));
        }
        $meal->fill([
            'status' => 'parsed',
            'parsed_at' => now(),
            'parsed_by' => $parsedBy,
            'question' => $question === '' ? null : $question,
        ]);
        // a sentence that was one recipe serving ("porcija musake") keeps its provenance frozen,
        // as a one-tap serving does
        if (count($rows) === 1 && ($rows[0]['recipe_id'] ?? null) !== null && $meal->recipe_id === null) {
            $meal->fill([
                'recipe_id' => $rows[0]['recipe_id'],
                'recipe_servings' => $rows[0]['servings'],
                'recipe_version' => $rows[0]['_recipe_version'],
                'recipe_per_serving' => $rows[0]['_per_serving'],
            ]);
        }
        $meal->save();
        $meal = $meal->fresh() ?? $meal;

        return new WriteResult(200, ['meal' => self::shape($meal), 'learned' => $learned,
            'day' => DiaryPayload::build($ctx, $meal->local_date->format('Y-m-d'))]);
    }

    /**
     * One costed item of a parse: a food in an amount, a recipe serving, or an estimate.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $refs  foods[] refs -> ids made in this call
     * @param  array<int, int>  $copies  shared food id -> the user's own copy made in this call
     * @param  Collection<int, int>  $ownBefore  the user's own food ids before this call
     * @return array<string, mixed>
     */
    private static function parsedItem(array $item, int $i, array $refs, array $copies, $ownBefore): array
    {
        $field = "items.{$i}";
        $common = [
            'line' => trim((string) $item['line']),
            'assumption' => isset($item['assumption']) ? trim((string) $item['assumption']) : null,
        ];
        if (isset($item['recipe_id'])) {
            $recipe = Recipe::query()->whereKey((int) $item['recipe_id'])->whereNull('archived_at')->with('items')->first();
            if ($recipe === null) {
                Input::fail("{$field}.recipe_id", 'not_found');
            }
            $view = RecipeView::build($recipe, [], false);
            if (! $view['loggable']) {
                Input::fail("{$field}.recipe_id", 'recipe_not_costed');
            }
            $servings = (float) ($item['servings'] ?? 1.0);
            $per = $view['per_serving'];
            $row = $common + [
                'name' => $recipe->name,
                'recipe_id' => $recipe->getKey(),
                'food_key' => $recipe->key,
                'qty' => $servings,
                'unit' => 'porcija',
                'servings' => $servings,
                'grams' => $view['serving_g'] === null ? null : Num::round($view['serving_g'] * $servings, 1),
                'basis' => 'recipe',
                'confidence' => self::weaker((string) $item['confidence'], (string) ($view['confidence'] ?? 'medium')),
                '_recipe_version' => $recipe->version,
                '_per_serving' => $per,
            ];
            foreach (['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'] as $f) {
                $row[$f] = $per[$f] === null ? null : Num::round($per[$f] * $servings, 1);
            }
            $row['kcal'] ??= 0.0;

            return $row;
        }

        $foodId = isset($item['food']) ? ($refs[(string) $item['food']] ?? null) : (isset($item['food_id']) ? (int) $item['food_id'] : null);
        if (isset($item['food']) && $foodId === null) {
            Input::fail("{$field}.food", 'not_found');
        }
        if ($foodId === null) {
            // an estimate with no food behind it (a restaurant plate): its own numbers, said as such
            if (! isset($item['kcal']) || ! isset($item['name']) || trim((string) ($item['assumption'] ?? '')) === '') {
                Input::fail($field, 'food_recipe_or_estimate');
            }

            return $common + [
                'name' => trim((string) $item['name']),
                'qty' => isset($item['grams']) ? (float) $item['grams'] : null,
                'unit' => isset($item['grams']) ? 'g' : null,
                'grams' => isset($item['grams']) ? Num::round((float) $item['grams'], 1) : null,
                'kcal' => Num::round((float) $item['kcal'], 1),
                'protein_g' => isset($item['protein_g']) ? Num::round((float) $item['protein_g'], 1) : null,
                'carb_g' => isset($item['carb_g']) ? Num::round((float) $item['carb_g'], 1) : null,
                'fat_g' => isset($item['fat_g']) ? Num::round((float) $item['fat_g'], 1) : null,
                'ethanol_g' => isset($item['ethanol_g']) ? Num::round((float) $item['ethanol_g'], 1) : null,
                'basis' => 'estimate',
                'confidence' => self::weaker((string) $item['confidence'], 'medium'),
            ];
        }

        $foodId = $copies[$foodId] ?? $foodId;
        $food = Food::query()->whereKey($foodId)->first();
        if ($food === null) {
            Input::fail("{$field}.food_id", 'not_found');
        }
        if (! isset($item['amount'])) {
            Input::fail("{$field}.amount", 'required');
        }
        $portions = FoodPortion::query()->where('food_id', $food->getKey())->get()->all();
        $unit = Portions::normalUnit($item['unit'] ?? null);
        $amount = (float) $item['amount'];
        $grams = Portions::grams($amount, $unit, $portions);
        if ($grams === null) {
            Input::fail("{$field}.unit", 'unknown_unit', ['units' => array_values(array_unique(array_map(fn (FoodPortion $p) => (string) $p->unit, $portions)))]);
        }
        $source = $food->source?->value;
        $basis = $ownBefore->has((int) $food->getKey()) ? 'pantry' : ($source === 'athlete' ? 'pantry' : ($source ?? 'estimate'));

        return $common + [
            'name' => $food->name,
            'food_id' => $food->getKey(),
            'food_key' => $food->key,
            'qty' => $amount,
            'unit' => Portions::MASS_UNITS[$unit] ?? $unit,
            'basis' => $basis,
            'confidence' => self::weaker((string) $item['confidence'], self::confidence($source)),
        ] + Pantry::itemFor($food, $grams);
    }

    private static function weaker(string $a, string $b): string
    {
        return (self::CONFIDENCE[$a] ?? 1) <= (self::CONFIDENCE[$b] ?? 1) ? $a : $b;
    }

    private static function conflict(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], 409));
    }

    /** A nested write's 422 with its field names under the part of the body they came from. */
    private static function nested(HttpResponseException $e, string $prefix): HttpResponseException
    {
        $body = json_decode((string) $e->getResponse()->getContent(), true);
        if (! is_array($body) || ! isset($body['errors']) || ! is_array($body['errors'])) {
            return $e;
        }
        $errors = [];
        foreach ($body['errors'] as $field => $codes) {
            $errors["{$prefix}.{$field}"] = $codes;
        }

        return new HttpResponseException(response()->json(['errors' => $errors] + $body, $e->getResponse()->getStatusCode()));
    }

    // ------------------------------------------------------------------------------ creates

    /**
     * Make one meal of the body's kind (food, quick, recipe, sentence) with the given meal columns
     * (client_id, local_date, time, slot, note): validated and costed exactly as POST /meals
     * does, without the day around it. The demo data uses it too.
     *
     * @param  array<string, mixed>  $meal
     * @param  array<string, mixed>  $body
     */
    public static function make(array $meal, array $body): Meal
    {
        return match ($body['kind'] ?? null) {
            'food' => self::food($meal, $body),
            'quick' => self::quick($meal, $body),
            'recipe' => self::recipe($meal, $body),
            'sentence' => self::sentence($meal, $body),
            default => Input::fail('kind', 'in'),
        };
    }

    /**
     * @param  array<string, mixed>  $meal
     * @param  array<string, mixed>  $body
     */
    private static function food(array $meal, array $body): Meal
    {
        $data = Input::validate($body, [
            'food_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT],
            'unit' => ['nullable', 'string', 'max:64'],
            'portion_id' => ['nullable', 'integer'],
        ]);
        $food = Food::query()->whereKey($data['food_id'])->first();
        if ($food === null) {
            Input::fail('food_id', 'not_found');
        }
        $portions = FoodPortion::query()->where('food_id', $food->getKey())->get()->all();
        $unit = Portions::normalUnit($data['unit'] ?? null);
        if (isset($data['portion_id'])) {
            $portion = collect($portions)->first(fn (FoodPortion $p) => (int) $p->getKey() === (int) $data['portion_id']);
            if ($portion === null) {
                Input::fail('portion_id', 'not_found');
            }
            $unit = (string) $portion->unit;
        }
        $amount = (float) $data['amount'];
        $grams = Portions::grams($amount, $unit, $portions);
        if ($grams === null) {
            Input::fail('unit', 'unknown_unit');
        }
        $unit = Portions::MASS_UNITS[$unit] ?? $unit;

        $row = Meal::query()->create($meal + [
            'sentence' => self::foodSentence($food->name, $amount, $unit),
            'status' => 'parsed', 'source' => 'manual', 'parsed_at' => now(), 'parsed_by' => 'manual',
        ]);
        $row->items()->create([
            'position' => 0,
            'name' => $food->name,
            'food_id' => $food->getKey(),
            'food_key' => $food->key,
            'qty' => $amount,
            'unit' => $unit,
            'basis' => 'pantry',
            'confidence' => self::confidence($food->source?->value),
        ] + Pantry::itemFor($food, $grams));

        return $row;
    }

    /**
     * @param  array<string, mixed>  $meal
     * @param  array<string, mixed>  $body
     */
    private static function quick(array $meal, array $body): Meal
    {
        $data = Input::validate($body, [
            'kcal' => ['required', 'numeric', 'min:0', 'max:20000'],
            'protein_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'carb_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'fat_g' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'label' => ['nullable', 'string', 'max:255'],
        ]);
        $label = trim((string) ($data['label'] ?? ''));
        $row = Meal::query()->create($meal + [
            'sentence' => $label,
            'status' => 'parsed', 'source' => 'manual', 'parsed_at' => now(), 'parsed_by' => 'manual',
        ]);
        $row->items()->create([
            'position' => 0,
            'name' => $label,
            'kcal' => Num::round((float) $data['kcal'], 1),
            'protein_g' => isset($data['protein_g']) ? Num::round((float) $data['protein_g'], 1) : null,
            'carb_g' => isset($data['carb_g']) ? Num::round((float) $data['carb_g'], 1) : null,
            'fat_g' => isset($data['fat_g']) ? Num::round((float) $data['fat_g'], 1) : null,
            'basis' => 'athlete',
            'confidence' => 'medium',
        ]);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $meal
     * @param  array<string, mixed>  $body
     */
    private static function recipe(array $meal, array $body): Meal
    {
        $data = Input::validate($body, [
            'recipe_id' => ['required', 'integer'],
            'servings' => ['nullable', 'numeric', 'gt:0', 'max:60'],
            'grams' => ['nullable', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT, 'prohibits:servings'],
        ]);
        $recipe = Recipe::query()->whereKey($data['recipe_id'])->whereNull('archived_at')->with('items')->first();
        if ($recipe === null) {
            Input::fail('recipe_id', 'not_found');
        }
        $view = RecipeView::build($recipe, [], false);
        if (! $view['loggable']) {
            Input::fail('recipe_id', 'recipe_not_costed');
        }
        // by weight: a part of a recipe whose cooked mass is known ("100 g of the loaf") is that
        // share of a serving, costed from the same exact per-serving figures
        $grams = isset($data['grams']) ? (float) $data['grams'] : null;
        if ($grams !== null) {
            if ($view['serving_g'] === null || (float) $view['serving_g'] <= 0) {
                Input::fail('grams', 'serving_mass_unknown');
            }
            $servings = $grams / (float) $view['serving_g'];
            if ($servings > 60) {
                Input::fail('grams', 'max');
            }
        } else {
            $servings = (float) ($data['servings'] ?? 1.0);
        }
        $per = $view['per_serving'];

        $row = Meal::query()->create($meal + [
            'sentence' => self::recipeSentence($recipe->name, $servings, $grams),
            'status' => 'parsed', 'source' => 'manual', 'parsed_at' => now(), 'parsed_by' => 'recipe',
            'recipe_id' => $recipe->getKey(),
            'recipe_servings' => $servings,
            'recipe_version' => $recipe->version,
            'recipe_per_serving' => $per,
        ]);
        $item = [
            'position' => 0,
            'name' => $recipe->name,
            'recipe_id' => $recipe->getKey(),
            'food_key' => $recipe->key,
            'qty' => $servings,
            'unit' => 'porcija',
            'servings' => $servings,
            'grams' => $grams !== null ? Num::round($grams, 1) : ($view['serving_g'] === null ? null : Num::round($view['serving_g'] * $servings, 1)),
            'basis' => 'recipe',
            'confidence' => $view['confidence'] ?? 'medium',
        ];
        foreach (['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'] as $f) {
            $item[$f] = $per[$f] === null ? null : Num::round($per[$f] * $servings, 1);
        }
        $item['kcal'] ??= 0.0;
        $row->items()->create($item);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $meal
     * @param  array<string, mixed>  $body
     */
    private static function sentence(array $meal, array $body): Meal
    {
        // with photos the words may be few or none: the picture is what is to be costed
        $withPhotos = ($body['_photos'] ?? 0) > 0;
        $data = Input::validate($body, ['sentence' => [$withPhotos ? 'nullable' : 'required', 'string', 'max:2000']]);
        $text = (string) ($data['sentence'] ?? '');
        if (trim($text) === '' && ! $withPhotos) {
            Input::fail('sentence', 'required');
        }
        $text = trim($text) === '' ? '' : $text;

        return Meal::query()->create($meal + ['sentence' => $text, 'status' => 'pending', 'source' => 'app']);
    }

    /** @param  list<int>|null  $itemIds  only these of its items (null = all of them) */
    private static function duplicate(Meal $meal, string $date, ?string $slot, mixed $time, ?string $clientId, ?array $itemIds = null): Meal
    {
        $pending = $meal->status?->value !== 'parsed';
        $items = $pending ? collect() : $meal->items()->get();
        $chosen = $itemIds === null ? $items : $items->filter(fn (MealItem $i) => in_array((int) $i->getKey(), $itemIds, true))->values();
        // part of a costed meal: the copy's words are those of the items it holds, so the sentence
        // never names a food that is not in it
        $sentence = $chosen->count() < $items->count() ? $chosen->map(fn (MealItem $i) => $i->line ?: $i->name)->implode(', ') : $meal->sentence;
        $copy = Meal::query()->create([
            'client_id' => $clientId,
            'local_date' => $date,
            'time' => $time,
            'slot' => $slot,
            'sentence' => $sentence,
            'status' => $pending ? 'pending' : 'parsed',
            'source' => $pending ? 'app' : 'manual',
            'note' => $meal->note,
            'parsed_at' => $pending ? null : now(),
            'parsed_by' => $pending ? null : 'copy',
            'recipe_id' => $meal->recipe_id,
            'recipe_servings' => $meal->recipe_servings,
            'recipe_version' => $meal->recipe_version,
            'recipe_per_serving' => $meal->recipe_per_serving,
        ]);
        if ($pending) {
            // a waiting meal's photos are part of what is still to be costed
            PhotoWrites::copyTo($meal, $copy);
        } else {
            foreach ($chosen as $item) {
                $copy->items()->create($item->only([
                    'position', 'name', 'food_id', 'food_key', 'recipe_id', 'qty', 'unit', 'grams', 'servings', 'kcal',
                    'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g', 'basis', 'confidence',
                    'assumption', 'energy_check', 'line',
                ]));
            }
        }

        return $copy;
    }

    // ------------------------------------------------------------------------------ helpers

    /** Scale an item's numbers by $factor (or set them from per-serving figures x $servings). */
    private static function rescale(MealItem $item, float $factor, ?array $per = null, ?float $servings = null): void
    {
        foreach (['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'ethanol_g'] as $f) {
            if ($per !== null && $servings !== null && array_key_exists($f, $per)) {
                $value = $per[$f] === null ? null : Num::round((float) $per[$f] * $servings, 1);
            } else {
                $old = $item->getAttribute($f);
                $value = $old === null ? null : Num::round((float) $old * $factor, 1);
            }
            $item->setAttribute($f, $f === 'kcal' ? ($value ?? 0.0) : $value);
        }
        if ($item->grams !== null && $per !== null) {
            $item->grams = Num::round((float) $item->grams * $factor, 1);
        }
    }

    private static function foodSentence(string $name, float $amount, string $unit): string
    {
        return "{$name}, ".Text::sr($amount).' '.$unit;
    }

    private static function recipeSentence(string $name, float $servings, ?float $grams = null): string
    {
        return "{$name}, ".($grams !== null ? Text::sr($grams).' g' : Text::servings($servings));
    }

    public static function confidence(?string $source): string
    {
        return match ($source) {
            'athlete', 'label' => 'high',
            'web' => 'medium',
            default => 'low',
        };
    }

    private static function checkDate(Context $ctx, string $date, string $field): void
    {
        if (! Dates::valid($date) || $date < '2000-01-01' || $date > Dates::shift($ctx->today, 366)) {
            Input::fail($field, 'out_of_range');
        }
    }

    /** @return array<string, mixed> */
    private static function shape(Meal $meal): array
    {
        $meal->loadMissing(['items', 'photos']);

        return MealShape::meal($meal, RecipeView::many($meal->recipe_id === null ? [] : [(int) $meal->recipe_id]));
    }
}
