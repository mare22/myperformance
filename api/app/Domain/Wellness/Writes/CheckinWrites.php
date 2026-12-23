<?php

declare(strict_types=1);

namespace App\Domain\Wellness\Writes;

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Domain\Wellness\Fields;
use App\Domain\Wellness\Payloads\CheckinPayload;
use App\Models\WellnessCheckin;
use App\Support\RowVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The morning check-in's writes: one record per day, addressed by its
 * date (so a repeated PUT is the same write, no client_id needed). A PUT merges field by field:
 * a key present is written, null clears it, a key absent is left alone - a check-in is rarely
 * filled in one sitting. Sent and unreadable is a 422 naming the field, never a silent drop (a
 * weight typed "79,7" is read with a decimal comma). `version` older than the row's is a 409.
 * A field the athlete types is theirs, no longer a device's (`measured`). DELETE removes the day.
 */
final class CheckinWrites
{
    /** @param array<string, mixed> $body */
    public static function put(Context $ctx, string $date, array $body): WriteResult
    {
        if ($date > $ctx->today) {
            Input::fail('date', 'future_date');
        }
        $data = self::validated($body);

        $write = function () use ($ctx, $date, $body, $data): WriteResult {
            return DB::transaction(function () use ($ctx, $date, $body, $data): WriteResult {
                $row = WellnessCheckin::query()->where('local_date', $date)->lockForUpdate()->first();
                $created = $row === null;
                if ($row === null) {
                    $row = new WellnessCheckin;
                    $row->local_date = $date;
                } else {
                    RowVersion::check($row, $body, fn () => Fields::view($row));
                }
                self::fill($row, $data);
                RowVersion::save($row);

                return new WriteResult($created ? 201 : 200, CheckinPayload::day($ctx, $date) + [
                    'written' => ['date' => $date, 'version' => (int) $row->version, 'created' => $created],
                ]);
            });
        };
        try {
            return $write();
        } catch (QueryException $e) {
            // two devices creating the same day at once: the loser merges into the winner's row
            if (! ClientId::isUniqueViolation($e)) {
                throw $e;
            }

            return $write();
        }
    }

    public static function delete(Context $ctx, string $date): WriteResult
    {
        $deleted = WellnessCheckin::query()->where('local_date', $date)->delete() > 0;

        return new WriteResult(200, CheckinPayload::day($ctx, $date) + ['deleted' => $deleted]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function validated(array $body): array
    {
        $rules = ['version' => ['nullable', 'integer', 'min:1'], 'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'flags' => ['sometimes', 'nullable', 'array'], 'soreness_sites' => ['sometimes', 'nullable', 'array', 'max:22'],
            'soreness_sites.*' => ['string', 'max:32'], 'sleep' => ['sometimes', 'nullable']];
        $numeric = [];
        foreach (Fields::all() as $f) {
            $type = $f['type'] === 'float' ? 'numeric' : 'integer';
            $rules[$f['key']] = ['sometimes', 'nullable', $type, "between:{$f['min']},{$f['max']}"];
            $numeric[] = $f['key'];
        }
        $body = Input::decimals($body, $numeric);
        if (array_key_exists('sleep', $body) && ! array_key_exists('sleep_s', $body)) {
            if ($body['sleep'] === null || $body['sleep'] === '') {
                $body['sleep_s'] = null;
            } else {
                $seconds = Fields::parseSleep($body['sleep']);
                if ($seconds === null) {
                    Input::fail('sleep', 'sleep_format');
                }
                $body['sleep_s'] = $seconds;
            }
        }
        $data = Input::validate($body, $rules);
        unset($data['sleep'], $data['version']);
        if (array_key_exists('flags', $data) && $data['flags'] !== null) {
            foreach ($data['flags'] as $key => $value) {
                if (! in_array($key, WellnessCheckin::FLAGS, true)) {
                    Input::fail("flags.{$key}", 'unknown_flag');
                }
                if ($value !== null && ! is_bool($value)) {
                    Input::fail("flags.{$key}", 'boolean');
                }
            }
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private static function fill(WellnessCheckin $row, array $data): void
    {
        $measured = array_values((array) ($row->measured_keys ?? []));
        foreach (Fields::all() as $f) {
            $key = $f['key'];
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            $row->setAttribute($key, $value === null ? null : ($f['type'] === 'float' ? round((float) $value, 2) : (int) $value));
            $measured = array_values(array_diff($measured, [$key]));
        }
        $row->measured_keys = $measured === [] ? null : $measured;
        if (array_key_exists('flags', $data)) {
            if ($data['flags'] === null) {
                $row->flags = null;
            } else {
                // per flag: true / false written, null cleared, absent left alone
                $flags = (array) ($row->flags ?? []);
                foreach ($data['flags'] as $key => $value) {
                    if ($value === null) {
                        unset($flags[$key]);
                    } else {
                        $flags[$key] = (bool) $value;
                    }
                }
                $row->flags = $flags === [] ? null : $flags;
            }
        }
        if (array_key_exists('soreness_sites', $data)) {
            $sites = array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), (array) ($data['soreness_sites'] ?? [])))));
            $row->soreness_sites = $sites === [] ? null : $sites;
        }
        if (array_key_exists('note', $data)) {
            $note = $data['note'] === null ? null : trim((string) $data['note']);
            $row->note = $note === '' ? null : $note;
        }
    }
}
