<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use App\Domain\Nutrition\Payloads\FoodsPayload;
use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Portions;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Payloads\Context;
use App\Models\Enums\FoodSource;
use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The pantry's writes: a food of one's own (composition per 100 g, its portions), its edits,
 * retiring it, and the favourite star.
 *
 * Source rank athlete > label > web > estimate: a write never overwrites numbers that came from a
 * stronger source. A write from the app is `athlete` unless it says otherwise (the user typed it);
 * a weaker one (an AI lookup) keeps the stronger numbers and is answered with what was
 * refused (`refused[] {field, reason: weaker_source, current_source}`), never dropped silently.
 * Names, aliases and new portions are additive and always kept. The shared catalogue is read-only
 * here (403): editing a shared food is copy(), which makes the user's own copy (copy
 * on write) and applies the edit to it.
 */
final class FoodWrites
{
    /** Composition fields, per 100 g, with their bounds. */
    public const COMPOSITION = [
        'kcal' => [0, 950], 'protein_g' => [0, 100], 'carb_g' => [0, 100], 'fat_g' => [0, 100],
        'saturated_fat_g' => [0, 100], 'fiber_g' => [0, 100], 'sugar_g' => [0, 100], 'salt_g' => [0, 100],
        'ethanol_g' => [0, 100],
    ];

    /** @param array<string, mixed> $body */
    public static function create(Context $ctx, array $body): WriteResult
    {
        $data = self::validate($body, true);
        $cid = $data['client_id'] ?? null;
        $mine = fn (string $key) => Food::ownedBy($ctx->user)->where('client_id', $key)->first();
        if ($cid !== null && ($existing = $mine($cid)) !== null) {
            return new WriteResult(200, ['food' => FoodsPayload::detail($ctx, $existing), 'refused' => [], 'replayed' => true]);
        }
        [$food, $replayed] = ClientId::once($cid, function () use ($data, $ctx) {
            $food = new Food;
            $food->fill([
                'client_id' => $data['client_id'] ?? null,
                'key' => self::freshKey($ctx, $data['name']),
                'name' => trim($data['name']),
                'brand' => self::text($data['brand'] ?? null),
                'barcode' => self::text($data['barcode'] ?? null),
                'source' => $data['source'] ?? 'athlete',
                'source_note' => self::text($data['source_note'] ?? null),
                'aliases' => self::aliases($data['aliases'] ?? []),
            ]);
            foreach (array_keys(self::COMPOSITION) as $f) {
                $food->setAttribute($f, isset($data[$f]) ? Num::round((float) $data[$f], 2) : null);
            }
            $food->energy_check = self::energyCheck($food);
            $food->save();
            self::portions($food, $data['portions'] ?? [], $data['source'] ?? 'athlete', []);

            return $food;
        }, $mine);
        if ($replayed) {
            return new WriteResult(200, ['food' => FoodsPayload::detail($ctx, $food), 'refused' => [], 'replayed' => true]);
        }

        return new WriteResult(201, ['food' => FoodsPayload::detail($ctx, $food->fresh()), 'refused' => [], 'replayed' => false]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, Food $food, array $body): WriteResult
    {
        self::ownOnly($food);
        Stale::check($food, $body, fn () => FoodsPayload::detail($ctx, $food));
        $data = self::validate($body, false);
        $source = $data['source'] ?? 'athlete';
        $incoming = FoodSource::from($source);
        $current = $food->source ?? FoodSource::Estimate;
        $refused = [];

        DB::transaction(function () use ($food, $data, $body, $incoming, $current, $source, &$refused) {
            foreach (['name', 'brand', 'barcode', 'source_note'] as $f) {
                if (Input::present($body, $f)) {
                    $value = $f === 'name' ? trim((string) $data[$f]) : self::text($data[$f] ?? null);
                    $food->setAttribute($f, $value);
                }
            }
            if (Input::present($body, 'aliases')) {
                $food->aliases = self::aliases([...((array) $food->aliases), ...($data['aliases'] ?? [])]);
            }
            $composition = array_values(array_filter(array_keys(self::COMPOSITION), fn ($f) => Input::present($body, $f)));
            if ($composition !== []) {
                if ($current->outranks($incoming)) {
                    foreach ($composition as $f) {
                        $refused[] = ['field' => $f, 'reason' => 'weaker_source', 'current_source' => $current->value];
                    }
                } else {
                    foreach ($composition as $f) {
                        $food->setAttribute($f, isset($data[$f]) ? Num::round((float) $data[$f], 2) : null);
                    }
                    if ($food->kcal === null) {
                        Input::fail('kcal', 'required');
                    }
                    $food->source = $incoming;
                    $food->energy_check = self::energyCheck($food);
                }
            }
            $food->save();
            if (Input::present($body, 'portions')) {
                $refused = [...$refused, ...self::portions($food, $data['portions'] ?? [], $source, $refused)];
            }
        });

        return new WriteResult(200, ['food' => FoodsPayload::detail($ctx, $food->fresh()), 'refused' => $refused]);
    }

    /**
     * Copy on write: the user's own copy of a shared food, with its composition, portions and
     * provenance (dataset, id, version, licence, attribution; source_note says it is a copy of
     * what), its own key, and copied_from_id pointing back. The edit in the body (the same fields
     * as a PATCH) is applied to the copy. One copy per user and shared food: asking again answers
     * the copy already made (restored if it was retired, the edit applied). The meals, recipes and
     * stars that used the shared food keep pointing at it.
     *
     * @param  array<string, mixed>  $body
     */
    public static function copy(Context $ctx, Food $food, array $body): WriteResult
    {
        if (! $food->isShared()) {
            Input::fail('food', 'not_shared');
        }
        $data = self::validate($body, false);
        $edits = array_diff_key($body, ['client_id' => 1, 'updated_at' => 1]);
        $find = fn () => Food::query()->whereNotNull('foods.user_id')->where('copied_from_id', $food->getKey())->first();
        $existing = $find();
        $replayed = $existing !== null;
        if ($existing === null) {
            try {
                $existing = DB::transaction(fn () => self::makeCopy($ctx, $food, $data['client_id'] ?? null));
            } catch (QueryException $e) {
                // two copies racing (two tabs): the loser answers the winner's copy
                if (! ClientId::isUniqueViolation($e) || ($existing = $find()) === null) {
                    throw $e;
                }
                $replayed = true;
            }
        }
        if ($existing->archived_at !== null) {
            $existing->archived_at = null;
            $existing->save();
        }
        $refused = [];
        if ($edits !== []) {
            $result = self::update($ctx, $existing, $edits);
            $refused = $result->body['refused'] ?? [];
        }

        return new WriteResult($replayed ? 200 : 201, [
            'food' => FoodsPayload::detail($ctx, $existing->fresh()),
            'refused' => $refused,
            'replayed' => $replayed,
            'copied_from_id' => (int) $food->getKey(),
        ]);
    }

    private static function makeCopy(Context $ctx, Food $shared, ?string $clientId): Food
    {
        $copy = new Food;
        $copy->fill([
            'client_id' => $clientId,
            'key' => self::freshKey($ctx, $shared->name),
            'source' => $shared->source ?? FoodSource::Web,
            // no note of ours: provenance and copied_from_id say where it came from (the screen
            // says it in the reader's language); the note field stays the user's
            'source_note' => null,
            'aliases' => (array) $shared->aliases,
            'energy_check' => $shared->energy_check,
            'copied_from_id' => $shared->getKey(),
        ]);
        foreach (['name', 'name_en', 'name_original', 'language', 'brand', 'barcode', 'dataset', 'external_id', 'dataset_version', 'licence', 'attribution', ...array_keys(self::COMPOSITION)] as $f) {
            $copy->setAttribute($f, $shared->getAttribute($f));
        }
        $copy->save();
        foreach (FoodPortion::query()->where('food_id', $shared->getKey())->whereNull('user_id')->get() as $p) {
            FoodPortion::query()->create([
                'food_id' => $copy->getKey(), 'unit' => $p->unit, 'grams' => $p->grams, 'source' => $p->source?->value ?? 'estimate',
                'note' => $p->note, 'dataset' => $p->dataset, 'external_id' => $p->external_id,
                'dataset_version' => $p->dataset_version, 'licence' => $p->licence,
            ]);
        }

        return $copy;
    }

    /**
     * Retire one's own food (archived_at): it leaves search and the pantry list, the meals and
     * recipes that used it keep their frozen numbers, and it can come back (restore).
     */
    public static function archive(Context $ctx, Food $food, bool $archived = true): WriteResult
    {
        self::ownOnly($food);
        $food->archived_at = $archived ? now() : null;
        $food->save();

        return new WriteResult(200, ['food' => FoodsPayload::detail($ctx, $food->fresh())]);
    }

    /** Star or unstar a food (one's own or a shared one). Idempotent both ways. */
    public static function favourite(Context $ctx, Food $food, bool $on): WriteResult
    {
        if ($on) {
            if (! FoodFavourite::query()->where('food_id', $food->getKey())->exists()) {
                try {
                    // a savepoint: two stars at once meet the (user_id, food_id) key; the second is the first
                    DB::transaction(fn () => FoodFavourite::query()->create(['food_id' => $food->getKey()]));
                } catch (QueryException $e) {
                    if (! ClientId::isUniqueViolation($e)) {
                        throw $e;
                    }
                }
            }
        } else {
            FoodFavourite::query()->where('food_id', $food->getKey())->delete();
        }

        return new WriteResult(200, ['food_id' => $food->getKey(), 'favourite' => $on]);
    }

    // ------------------------------------------------------------------------------ helpers

    /**
     * Merge portions by unit: a new unit is added; an existing one changes only when the write's
     * source is not weaker than the portion's (else it is refused and reported); grams null
     * removes one's own portion.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $refusedSoFar
     * @return list<array<string, mixed>> refused portion writes
     */
    private static function portions(Food $food, array $rows, string $source, array $refusedSoFar): array
    {
        $refused = [];
        $existing = FoodPortion::query()->where('food_id', $food->getKey())->whereNotNull('user_id')->get()
            ->keyBy(fn (FoodPortion $p) => mb_strtolower((string) $p->unit));
        foreach ($rows as $row) {
            $unit = Portions::normalUnit($row['unit'] ?? null);
            if (isset(Portions::MASS_UNITS[$unit]) && $unit !== 'ml') {
                continue; // grams and kilograms need no portion; ml may carry a density
            }
            $rowSource = FoodSource::from($row['source'] ?? $source);
            $have = $existing->get($unit);
            if (! array_key_exists('grams', $row) || $row['grams'] === null) {
                if ($have !== null) {
                    if (($have->source ?? FoodSource::Estimate)->outranks($rowSource)) {
                        $refused[] = ['field' => "portions.{$unit}", 'reason' => 'weaker_source', 'current_source' => $have->source?->value];
                    } else {
                        $have->delete();
                    }
                }

                continue;
            }
            $grams = Num::round((float) $row['grams'], 1);
            if ($have === null) {
                FoodPortion::query()->create(['food_id' => $food->getKey(), 'unit' => $unit, 'grams' => $grams,
                    'source' => $rowSource->value, 'note' => self::text($row['note'] ?? null)]);
            } elseif (($have->source ?? FoodSource::Estimate)->outranks($rowSource)) {
                if ((float) $have->grams !== $grams) {
                    $refused[] = ['field' => "portions.{$unit}", 'reason' => 'weaker_source', 'current_source' => $have->source?->value];
                }
            } else {
                $have->fill(['grams' => $grams, 'source' => $rowSource->value]);
                if (array_key_exists('note', $row)) {
                    $have->note = self::text($row['note']);
                }
                $have->save();
            }
        }

        return $refused;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function validate(array $body, bool $creating): array
    {
        $body = Input::decimals($body, array_keys(self::COMPOSITION));
        if (isset($body['portions']) && is_array($body['portions'])) {
            foreach ($body['portions'] as $i => $p) {
                if (is_array($p) && array_key_exists('grams', $p)) {
                    $body['portions'][$i]['grams'] = Input::decimal($p['grams']);
                }
            }
        }
        $rules = [
            'client_id' => ClientId::RULE,
            'name' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:32'],
            'source' => ['nullable', Rule::in(FoodSource::values())],
            'source_note' => ['nullable', 'string', 'max:2000'],
            'aliases' => ['nullable', 'array', 'max:20'],
            'aliases.*' => ['string', 'max:128'],
            'portions' => ['nullable', 'array', 'max:30'],
            'portions.*.unit' => ['required', 'string', 'max:64'],
            'portions.*.grams' => ['nullable', 'numeric', 'gt:0', 'max:5000'],
            'portions.*.source' => ['nullable', Rule::in(FoodSource::values())],
            'portions.*.note' => ['nullable', 'string', 'max:500'],
        ];
        foreach (self::COMPOSITION as $f => [$lo, $hi]) {
            $rules[$f] = $f === 'kcal' && $creating ? ['required', 'numeric', "between:{$lo},{$hi}"] : ['nullable', 'numeric', "between:{$lo},{$hi}"];
        }
        $data = Input::validate($body, $rules);
        // fibre is left out: carbohydrate "by difference" (food tables, many labels) already holds it,
        // so protein + carbohydrate + fat + fibre of a real food can pass 100 g (almonds: ~105)
        $macros = array_sum(array_map(fn ($f) => (float) ($data[$f] ?? 0), ['protein_g', 'carb_g', 'fat_g', 'ethanol_g']));
        if ($macros > 100.5) {
            Input::fail('protein_g', 'macros_over_100g');
        }

        return $data;
    }

    private static function ownOnly(Food $food): void
    {
        if ($food->isShared()) {
            abort(response()->json(['code' => 'shared_food_readonly', 'message' => 'The shared catalogue is read-only.'], 403));
        }
    }

    /** A key no other food of this user has: the name's slug, then -2, -3... */
    private static function freshKey(Context $ctx, string $name): string
    {
        $base = Text::slug($name);
        $taken = Food::ownedBy($ctx->user)->where('key', 'like', $base.'%')->pluck('key')->all();
        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = "{$base}-{$n}";
        }

        return $key;
    }

    /**
     * @param  list<mixed>  $aliases
     * @return list<string>
     */
    private static function aliases(array $aliases): array
    {
        $out = [];
        foreach ($aliases as $a) {
            if (is_string($a) && trim($a) !== '') {
                $out[] = Text::slug($a);
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : null;

        return $text === '' ? null : $text;
    }

    /**
     * Stated energy against the macros' own (Atwater, alcohol 7 kcal/g); something to say only
     * past 25 %.
     *
     * @return array<string, float>|null
     */
    public static function energyCheck(Food $food): ?array
    {
        if ($food->kcal === null || $food->kcal <= 0 || $food->protein_g === null || $food->carb_g === null || $food->fat_g === null) {
            return null;
        }
        $implied = $food->protein_g * 4 + $food->carb_g * 4 + $food->fat_g * 9 + ($food->ethanol_g ?? 0) * 7;
        $off = abs($food->kcal - $implied) / $food->kcal;

        return $off <= 0.25 ? null : ['stated_kcal' => Num::round($food->kcal, 1), 'implied_kcal' => Num::round($implied, 1), 'off_by_pct' => Num::round($off * 100, 1)];
    }
}
