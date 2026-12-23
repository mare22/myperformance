<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Nutrition\Support\Input;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Optimistic concurrency by an integer `version` (the strength module's convention, used by the
 * plan sessions, check-ins, session ratings, journal entries and life events): the server raises
 * a row's version on every change of a field a client sets, and an edit that names an older
 * version is refused with 409 `{code: "stale", message, version, current}` - the row as it is
 * now - and writes nothing. An edit without `version` merges field by field, unchecked.
 */
final class RowVersion
{
    /**
     * @param  array<string, mixed>  $body
     * @param  callable(): array<string, mixed>  $current  the row as the API shows it
     */
    public static function check(Model $row, array $body, callable $current): void
    {
        if (! array_key_exists('version', $body) || $body['version'] === null) {
            return;
        }
        $sent = $body['version'];
        if (! is_int($sent) && ! (is_string($sent) && ctype_digit($sent))) {
            Input::fail('version', 'integer');
        }
        $now = (int) ($row->getAttribute('version') ?? 1);
        if ((int) $sent !== $now) {
            throw new HttpResponseException(response()->json([
                'code' => 'stale',
                'message' => 'This row changed since that version was read.',
                'version' => $now,
                'current' => $current(),
            ], 409));
        }
    }

    /** Save the row, raising its version when a field changed; true when something was written. */
    public static function save(Model $row): bool
    {
        if (! $row->exists) {
            $row->setAttribute('version', 1);
            $row->save();

            return true;
        }
        if (! $row->isDirty()) {
            return false;
        }
        $row->setAttribute('version', (int) ($row->getAttribute('version') ?? 1) + 1);
        $row->save();

        return true;
    }
}
