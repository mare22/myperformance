<?php

namespace App\Http\Controllers\Strength;

use Illuminate\Database\Eloquent\Model;

/**
 * A strength row by the id in the path: the server id (digits) or the client_id (a uuid) the
 * device minted when it created the row, so an offline outbox can queue a write on a row whose
 * server id it has not seen yet. Through the user scope: another user's row is a 404.
 */
final class Lookup
{
    /** Route constraint for {id}: 1-18 digits (inside bigint) or a uuid. */
    public const PATTERN = '[0-9]{1,18}|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function find(string $class, string $ref): Model
    {
        $query = $class::query();
        if (ctype_digit($ref)) {
            $query->whereKey((int) $ref);
        } else {
            $query->where('client_id', $ref);
        }

        return $query->firstOrFail();
    }
}
