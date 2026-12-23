<?php

namespace Database\Factories\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * A factory attribute read from a parent row created earlier in the same definition (its user,
 * its date). An object rather than a closure, so OwnedChild::parentFor() can tell "derive the user
 * from the parent" apart from a user that was given (->for($user) passes a resolver closure).
 */
final class ParentColumn
{
    /** @param  class-string<Model>  $model */
    public function __construct(
        private readonly string $model,
        private readonly string $key,
        private readonly string $column,
    ) {}

    /** @param  array<string, mixed>  $attributes */
    public function __invoke(array $attributes): mixed
    {
        $id = $attributes[$this->key] ?? null;

        return $id === null ? null : $this->model::query()->withoutGlobalScopes()->whereKey($id)->value($this->column);
    }
}
