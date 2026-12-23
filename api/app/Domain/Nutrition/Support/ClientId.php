<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The idempotency key a device mints for a create (a uuid; any 8-64 of [A-Za-z0-9._:-]). A
 * create that repeats a client_id the user already has answers 200 with the row it made the first
 * time instead of making a second one, so an offline outbox may retry a write it is unsure of.
 * Keys are per user: another user's key never collides or answers.
 */
final class ClientId
{
    public const RULE = ['nullable', 'string', 'regex:/^[A-Za-z0-9._:-]{8,64}$/'];

    /** A child key for the n-th row a single create makes (copying a slot makes several). */
    public static function child(string $clientId, int $n): string
    {
        return mb_substr($clientId, 0, 58).':'.$n;
    }

    /**
     * Make a row once per client_id, also when two creates with the same key race (two tabs
     * flushing one outbox both pass the "already made?" check): the loser's insert hits the
     * per-user unique key (Postgres 23505) and answers the winner's row as a replay instead of a
     * 500. The create runs in its own transaction (a savepoint inside another), so the failed
     * insert leaves the connection usable; a unique violation of any other key is rethrown.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @param  callable(string): (T|null)  $existing  the row(s) the key already made: the same lookup as the replay check
     * @return array{0: T, 1: bool} the row(s) and whether they were replayed
     */
    public static function once(?string $clientId, callable $create, callable $existing): array
    {
        try {
            return [DB::transaction(fn () => $create()), false];
        } catch (QueryException $e) {
            if ($clientId === null || ! self::isUniqueViolation($e)) {
                throw $e;
            }
            $found = $existing($clientId);
            if ($found === null) {
                throw $e;
            }

            return [$found, true];
        }
    }

    public static function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23505';
    }
}
