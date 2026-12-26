<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\Payloads\MealPlanPayload;
use App\Domain\Nutrition\PlanCosting;
use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\MealPlanWish;
use App\Models\Recipe;
use Illuminate\Validation\Rule;

/**
 * Hand edits of the meal plan and the wish list. An entry added here is a recipe (servings of it)
 * or a dish in words (a sentence) on a day and a slot; the week's plan row is made when the week
 * has none. Entry keys are `<date>:<slot>:<n>` and stay put once written, and a day that is over
 * is never rewritten (`day_is_over`): logged meals point at its entries.
 */
final class PlanWrites
{
    /** @param array<string, mixed> $body */
    public static function addEntry(Context $ctx, array $body): WriteResult
    {
        $body = Input::slots(Input::decimals($body, ['servings']), ['slot']);
        $data = Input::validate($body, [
            'client_id' => ClientId::RULE,
            'date' => ['required', 'date_format:Y-m-d'],
            'slot' => ['required', Rule::in(MealShape::SLOTS)],
            'recipe_id' => ['nullable', 'integer', 'required_without:sentence'],
            'sentence' => ['nullable', 'string', 'max:500', 'required_without:recipe_id'],
            'title' => ['nullable', 'string', 'max:255'],
            'servings' => ['nullable', 'numeric', 'gt:0', 'max:20'],
            'time' => ['nullable', 'date_format:H:i'],
        ]);
        $cid = $data['client_id'] ?? null;
        $mine = fn (string $key) => MealPlanEntry::query()->where('client_id', $key)->first();
        $replay = fn (MealPlanEntry $existing) => new WriteResult(200, ['entry_id' => $existing->getKey(), 'week' => MealPlanPayload::build($ctx, $existing->local_date->format('Y-m-d')), 'replayed' => true]);
        if ($cid !== null && ($existing = $mine($cid)) !== null) {
            return $replay($existing);
        }
        $date = $data['date'];
        if ($date < $ctx->today) {
            Input::fail('date', 'day_is_over');
        }
        if ($date > Dates::shift($ctx->today, 400)) {
            Input::fail('date', 'out_of_range');
        }
        $recipe = null;
        if (isset($data['recipe_id'])) {
            $recipe = Recipe::query()->whereKey($data['recipe_id'])->whereNull('archived_at')->first();
            if ($recipe === null) {
                Input::fail('recipe_id', 'not_found');
            }
        }
        $sentence = isset($data['sentence']) ? trim((string) $data['sentence']) : null;
        if ($recipe === null && ($sentence === null || $sentence === '')) {
            Input::fail('sentence', 'required');
        }

        [$entry, $replayed] = ClientId::once($cid, function () use ($ctx, $date, $data, $recipe, $sentence, $cid) {
            $start = $ctx->weekStartOf($date);
            $plan = MealPlan::query()->where('week_start', $start)->lockForUpdate()->first()
                ?? MealPlan::query()->create(['week_start' => $start, 'week_end' => Dates::shift($start, 6), 'status' => 'active']);
            $n = (int) MealPlanEntry::query()->where('local_date', $date)->where('slot', $data['slot'])->max('n') + 1;

            return MealPlanEntry::query()->create([
                'client_id' => $cid,
                'meal_plan_id' => $plan->getKey(),
                'entry_key' => MealPlanEntry::keyFor($date, $data['slot'], $n),
                'local_date' => $date,
                'slot' => $data['slot'],
                'n' => $n,
                'title' => trim((string) ($data['title'] ?? '')) ?: ($recipe?->name ?? mb_substr((string) $sentence, 0, 255)),
                'source_kind' => $recipe !== null ? 'recipe' : 'free',
                'source_key' => $recipe?->key,
                'recipe_id' => $recipe?->getKey(),
                'sentence' => $recipe === null ? $sentence : null,
                'servings' => (float) ($data['servings'] ?? 1.0),
                'time' => $data['time'] ?? null,
            ]);
        }, $mine);
        if ($replayed) {
            return $replay($entry);
        }

        return new WriteResult(201, ['entry_id' => $entry->getKey(), 'week' => MealPlanPayload::build($ctx, $date), 'replayed' => false]);
    }

    /** @param array<string, mixed> $body */
    public static function updateEntry(Context $ctx, MealPlanEntry $entry, array $body): WriteResult
    {
        Stale::check($entry, $body, fn () => ['id' => $entry->getKey(), 'updated_at' => Stale::stamp($entry->updated_at)]);
        $body = Input::decimals($body, ['servings']);
        $data = Input::validate($body, [
            'servings' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:20'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'time' => ['nullable', 'date_format:H:i'],
            'skipped' => ['sometimes', 'boolean'],
        ]);
        $date = $entry->local_date->format('Y-m-d');
        if ($date < $ctx->today && array_diff(array_keys($data), ['skipped']) !== []) {
            Input::fail('date', 'day_is_over');
        }
        foreach (['servings', 'title', 'time'] as $key) {
            if (Input::present($body, $key)) {
                $entry->setAttribute($key, $data[$key] ?? null);
            }
        }
        if (Input::present($body, 'skipped')) {
            // skipping is the only stored mark: eaten and swapped are meals on file
            $entry->skipped_at = ($data['skipped'] ?? false) ? ($entry->skipped_at ?? now()) : null;
        }
        $entry->save();

        return new WriteResult(200, ['entry_id' => $entry->getKey(), 'week' => MealPlanPayload::build($ctx, $date)]);
    }

    public static function deleteEntry(Context $ctx, MealPlanEntry $entry): WriteResult
    {
        $date = $entry->local_date->format('Y-m-d');
        if ($date < $ctx->today) {
            Input::fail('date', 'day_is_over');
        }
        $id = $entry->getKey();
        $entry->delete();

        return new WriteResult(200, ['deleted' => $id, 'week' => MealPlanPayload::build($ctx, $date)]);
    }

    /** @param array<string, mixed> $body */
    public static function addWish(Context $ctx, array $body): WriteResult
    {
        $body = Input::decimals($body, ['servings']);
        $data = Input::validate($body, [
            'client_id' => ClientId::RULE,
            'text' => ['nullable', 'string', 'max:300', 'required_without:recipe_id'],
            'recipe_id' => ['nullable', 'integer', 'required_without:text'],
            'servings' => ['nullable', 'numeric', 'gt:0', 'max:20'],
        ]);
        $cid = $data['client_id'] ?? null;
        $mine = fn (string $key) => MealPlanWish::query()->where('client_id', $key)->first();
        if ($cid !== null && ($existing = $mine($cid)) !== null) {
            return new WriteResult(200, ['wish' => PlanCosting::load()->wish($existing), 'replayed' => true]);
        }
        $recipe = null;
        if (isset($data['recipe_id'])) {
            $recipe = Recipe::query()->whereKey($data['recipe_id'])->whereNull('archived_at')->first();
            if ($recipe === null) {
                Input::fail('recipe_id', 'not_found');
            }
            // a heart on a recipe that is already wished is the same wish
            $open = MealPlanWish::query()->where('recipe_id', $recipe->getKey())->whereNull('used_in_week')->first();
            if ($open !== null) {
                return new WriteResult(200, ['wish' => PlanCosting::load()->wish($open), 'replayed' => true]);
            }
        }
        $text = trim((string) ($data['text'] ?? '')) ?: (string) $recipe?->name;
        if ($text === '') {
            Input::fail('text', 'required');
        }
        [$wish, $replayed] = ClientId::once($cid, fn () => MealPlanWish::query()->create([
            'client_id' => $cid,
            'text' => $text,
            'recipe_id' => $recipe?->getKey(),
            'servings' => (float) ($data['servings'] ?? 1.0),
        ]), $mine);

        return new WriteResult($replayed ? 200 : 201, ['wish' => PlanCosting::load()->wish($wish), 'replayed' => $replayed]);
    }

    public static function deleteWish(Context $ctx, MealPlanWish $wish): WriteResult
    {
        $id = $wish->getKey();
        $wish->delete();

        return new WriteResult(200, ['deleted' => $id]);
    }

    /** DELETE by recipe: the heart taken off a recipe removes its open wish. */
    public static function deleteWishForRecipe(Context $ctx, Recipe $recipe): WriteResult
    {
        $ids = MealPlanWish::query()->where('recipe_id', $recipe->getKey())->whereNull('used_in_week')->pluck('id')->all();
        MealPlanWish::query()->whereIn('id', $ids ?: [0])->delete();

        return new WriteResult(200, ['deleted' => $ids, 'recipe_id' => $recipe->getKey()]);
    }
}
