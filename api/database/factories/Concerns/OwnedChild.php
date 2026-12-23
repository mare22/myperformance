<?php

namespace Database\Factories\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Helpers for factories of rows that hang off a parent row of the same user (laps of an activity,
 * items of a meal). The database refuses a child whose user differs from its parent's, so:
 *
 *   'activity_id' => $this->parentFor(Activity::class),   // listed BEFORE user_id
 *   'user_id' => $this->userOf(Activity::class, 'activity_id'),
 *
 * - Lap::factory()->create()                 a new activity (and user); the lap takes its user
 * - Lap::factory()->for($activity)->create() the lap takes the activity's user
 * - Lap::factory()->for($user)->create()     a new activity is made for that user
 */
trait OwnedChild
{
    /** @var array<class-string, int> */
    private static array $sequences = [];

    /**
     * The parent's factory, made for the child's user when the user was given.
     *
     * @param  class-string<Model>  $model
     */
    protected function parentFor(string $model): Closure
    {
        return function (array $attributes) use ($model): Factory {
            $user = $attributes['user_id'] ?? null;

            if ($user instanceof ParentColumn || $user instanceof Factory || $user === null) {
                return $model::factory();
            }
            if ($user instanceof Closure) {
                $user = $user($attributes); // ->for($user) hands over a resolver
            }
            if ($user instanceof Model) {
                $user = $user->getKey();
            }

            return $model::factory()->state(['user_id' => (int) $user]);
        };
    }

    /**
     * The user of the parent row named by $key (created earlier in the definition).
     *
     * @param  class-string<Model>  $model
     */
    protected function userOf(string $model, string $key): ParentColumn
    {
        return new ParentColumn($model, $key, 'user_id');
    }

    /**
     * Any column of the parent row named by $key.
     *
     * @param  class-string<Model>  $model
     */
    protected function columnOf(string $model, string $key, string $column): ParentColumn
    {
        return new ParentColumn($model, $key, $column);
    }

    /** A number that never repeats within this process, for per-parent unique indexes. */
    protected function next(): int
    {
        return self::$sequences[static::class] = (self::$sequences[static::class] ?? -1) + 1;
    }
}
