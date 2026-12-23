<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Optimistic concurrency for edits: a write that says which version of the row it was made
 * against (`updated_at`, as the API sent it) and finds the row changed since gets a 409
 * `{code: "stale", current}` - never a silent overwrite. A write without `updated_at` merges
 * field by field (the fields it sends win). Timestamps are compared to the second (the column's
 * precision); two edits within the same second are not told apart.
 */
final class Stale
{
    /**
     * @param  array<string, mixed>  $body
     * @param  callable(): array<string, mixed>  $current  the row as the API shows it
     */
    public static function check(Model $row, array $body, callable $current): void
    {
        if (! array_key_exists('updated_at', $body) || $body['updated_at'] === null) {
            return;
        }
        $sent = $body['updated_at'];
        try {
            $seen = is_string($sent) ? CarbonImmutable::parse($sent)->getTimestamp() : null;
        } catch (\Throwable) {
            $seen = null;
        }
        if ($seen === null) {
            Input::fail('updated_at', 'date');
        }
        $now = $row->getAttribute('updated_at');
        if ($now === null || $now->getTimestamp() !== $seen) {
            throw new HttpResponseException(response()->json(
                ['code' => 'stale', 'message' => 'The row changed since it was read.', 'current' => $current()], 409,
            ));
        }
    }

    /** A timestamp as every payload prints it: ISO 8601 to the second. */
    public static function stamp(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }
}
