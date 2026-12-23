<?php

declare(strict_types=1);

namespace App\Domain\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Idempotent writes for importers: a row is saved only when a value really changed, and every
 * row is counted (created / updated / unchanged / deleted) in the ImportReport.
 */
final class Upsert
{
    private const JSON_CASTS = ['array', 'json', 'object', 'collection', 'json:unicode'];

    /**
     * Fill $model with $attributes (mass assignment: user_id stays guarded) and save it when it is
     * new or dirty. JSON columns whose content is equal but whose object keys came back in
     * another order (jsonb reorders them) are not a change.
     *
     * @template T of Model
     *
     * @param  T  $model
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    public static function save(ImportReport $report, string $table, Model $model, array $attributes): Model
    {
        $model->fill($attributes);
        self::forgetEquivalentJson($model);

        if ($model->exists && ! $model->isDirty()) {
            $report->unchanged($table);

            return $model;
        }

        $model->save();
        $report->saved($table, $model);

        return $model;
    }

    /**
     * Make a parent's children exactly $rows: rows are keyed by the value of the $key column
     * (lap_index, split_index...). A missing child is created with the parent's user_id, a
     * changed one updated, and a child whose key is no longer in $rows deleted.
     *
     * @param  HasMany<Model, Model>  $relation
     * @param  array<int|string, array<string, mixed>>  $rows
     */
    public static function children(ImportReport $report, string $table, HasMany $relation, string $key, array $rows): void
    {
        $existing = $relation->get()->keyBy($key);
        $userId = $relation->getParent()->getAttribute('user_id');

        foreach ($rows as $index => $attributes) {
            $model = $existing->pull($index);
            if ($model === null) {
                $model = $relation->make();
                $model->forceFill(['user_id' => $userId]);
            }
            self::save($report, $table, $model, [$key => $index] + $attributes);
        }

        foreach ($existing as $stale) {
            $stale->delete();
            $report->deleted($table);
        }
    }

    /** Un-dirty JSON attributes that differ from the stored value only in object key order. */
    private static function forgetEquivalentJson(Model $model): void
    {
        if (! $model->exists) {
            return;
        }
        $casts = $model->getCasts();

        foreach (array_keys($model->getDirty()) as $key) {
            if (! in_array($casts[$key] ?? null, self::JSON_CASTS, true)) {
                continue;
            }
            if (self::canonical($model->getOriginal($key)) === self::canonical($model->getAttribute($key))) {
                $model->syncOriginalAttribute($key);
            }
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
