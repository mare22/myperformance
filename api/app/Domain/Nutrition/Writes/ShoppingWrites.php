<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Writes;

use App\Domain\Nutrition\Payloads\ShoppingPayload;
use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Training\Payloads\Context;
use App\Models\Food;
use App\Models\MealPlan;
use App\Models\ShoppingListItem;

/**
 * The shopping list's writes: follow the plan again (regenerate: checks on lines that stay and
 * every manual line are kept), check and uncheck a line, add, edit and delete one's own lines.
 * A line from the plan changes only by its check (and comes back on regenerate if deleted, so it
 * cannot be deleted: check it instead).
 */
final class ShoppingWrites
{
    /** @param array<string, mixed> $body */
    public static function regenerate(Context $ctx, array $body): WriteResult
    {
        $data = Input::validate($body, ['week' => ['nullable', 'date_format:Y-m-d']]);
        $day = $data['week'] ?? $ctx->today;
        $plan = MealPlan::query()->where('week_start', $ctx->weekStartOf($day))->first();
        if ($plan !== null) {
            ShoppingPayload::store($plan, ShoppingPayload::lines($plan));
        }

        return new WriteResult(200, ['list' => ShoppingPayload::build($ctx, $day, false)]);
    }

    /** @param array<string, mixed> $body */
    public static function add(Context $ctx, array $body): WriteResult
    {
        $body = Input::decimals($body, ['quantity']);
        $data = Input::validate($body, [
            'client_id' => ClientId::RULE,
            'week' => ['nullable', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'unit' => ['nullable', 'string', 'max:32'],
            'food_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $cid = $data['client_id'] ?? null;
        $mine = fn (string $key) => ShoppingListItem::query()->where('client_id', $key)->first();
        if ($cid !== null && ($existing = $mine($cid)) !== null) {
            return new WriteResult(200, ['item' => ShoppingPayload::row($existing, Pantry::only([])), 'replayed' => true]);
        }
        if (isset($data['food_id']) && ! Food::query()->whereKey($data['food_id'])->exists()) {
            Input::fail('food_id', 'not_found');
        }
        $day = $data['week'] ?? null;
        $plan = $day === null ? null : MealPlan::query()->where('week_start', $ctx->weekStartOf($day))->first();
        $position = (int) ShoppingListItem::query()->max('position') + 1;
        [$item, $replayed] = ClientId::once($cid, fn () => ShoppingListItem::query()->create([
            'client_id' => $cid,
            'meal_plan_id' => $plan?->getKey(),
            'name' => trim((string) $data['name']),
            'quantity' => $data['quantity'] ?? null,
            'unit' => isset($data['unit']) ? trim((string) $data['unit']) : null,
            'food_id' => $data['food_id'] ?? null,
            'note' => $data['note'] ?? null,
            'source' => 'manual',
            'position' => $position,
        ]), $mine);

        return new WriteResult($replayed ? 200 : 201, ['item' => ShoppingPayload::row($item, Pantry::only([])), 'replayed' => $replayed]);
    }

    /** @param array<string, mixed> $body */
    public static function update(Context $ctx, ShoppingListItem $item, array $body): WriteResult
    {
        Stale::check($item, $body, fn () => ShoppingPayload::row($item, Pantry::only([])));
        $body = Input::decimals($body, ['quantity']);
        $data = Input::validate($body, [
            'checked' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
            'unit' => ['nullable', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $plan = $item->source?->value === 'plan';
        foreach (['name', 'quantity', 'unit', 'note'] as $key) {
            if (Input::present($body, $key)) {
                if ($plan) {
                    Input::fail($key, 'plan_line');
                }
                $item->setAttribute($key, $data[$key] ?? null);
            }
        }
        if (Input::present($body, 'checked')) {
            $item->checked_at = ($data['checked'] ?? false) ? ($item->checked_at ?? now()) : null;
        }
        $item->save();

        return new WriteResult(200, ['item' => ShoppingPayload::row($item->fresh() ?? $item, Pantry::only($item->food_id === null ? [] : [(int) $item->food_id]))]);
    }

    public static function delete(Context $ctx, ShoppingListItem $item): WriteResult
    {
        if ($item->source?->value === 'plan') {
            Input::fail('id', 'plan_line');
        }
        $id = $item->getKey();
        $item->delete();

        return new WriteResult(200, ['deleted' => $id]);
    }
}
