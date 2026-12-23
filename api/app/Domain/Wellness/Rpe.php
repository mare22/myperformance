<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Activity;
use App\Models\SessionRpe;
use App\Support\RowVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Session RPE: one debrief per activity - the Borg CR10
 * number (0-10) and a sentence. sRPE = RPE x minutes, which is why it is per session and never
 * merged into the day's check-in. "Rated" means a number on file: the debrief's, else Strava's
 * own perceived exertion (the activity detail reads it the same way, `source`).
 *
 * A PUT merges inside the lock: a key present is written (null clears), absent is left alone,
 * so a tap on a digit never erases the note typed that evening. The fields a debrief does not keep
 * (feeling, vs_plan, tags) are ignored, a clear included, and a body with nothing writable answers
 * with what is on file. A debrief left with neither a number nor a note is removed. DELETE removes
 * the whole debrief (an undo of one field is a PUT with that field null).
 */
final class Rpe
{
    /** Sessions shorter than this are not asked for a rating. */
    public const MIN_MOVING_S = 300;

    public const LIST_DAYS = 14;

    public const MAX_LIST_DAYS = 90;

    /** GET /api/v1/wellness/rpe/{activity} @return array<string, mixed> */
    public static function show(Context $ctx, Activity $activity): array
    {
        $own = SessionRpe::query()->where('activity_id', $activity->getKey())->first();

        return [
            'activity' => self::activityView($activity),
            'rating' => self::view($activity, $own),
            'scale' => Fields::RPE,
        ];
    }

    /**
     * GET /api/v1/wellness/rpe?days=14&end= : the sessions over five minutes in the window, newest
     * first, each with its rating (or none) and sRPE.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function list(Context $ctx, array $query): array
    {
        $unreadable = [];
        $days = self::LIST_DAYS;
        if (isset($query['days']) && $query['days'] !== '') {
            if (is_scalar($query['days']) && ctype_digit((string) $query['days']) && (int) $query['days'] >= 1 && (int) $query['days'] <= self::MAX_LIST_DAYS) {
                $days = (int) $query['days'];
            } else {
                $unreadable[] = 'days';
            }
        }
        $end = $ctx->today;
        if (isset($query['end']) && $query['end'] !== '') {
            if (is_string($query['end']) && Dates::valid($query['end'])) {
                $end = min($query['end'], $ctx->today);
            } else {
                $unreadable[] = 'end';
            }
        }
        $start = Dates::shift($end, -($days - 1));
        $acts = Activity::query()->whereBetween('local_date', [$start, $end])->where('moving_time_s', '>', self::MIN_MOVING_S)
            ->orderByDesc('start_utc')->orderByDesc('id')->get();
        $own = SessionRpe::query()->whereIn('activity_id', $acts->pluck('id'))->get()->keyBy('activity_id');
        $rows = $acts->map(fn (Activity $a) => ['activity' => self::activityView($a), 'rating' => self::view($a, $own->get($a->id))])->values()->all();
        $rated = count(array_filter($rows, fn ($r) => $r['rating']['rated']));

        return [
            'start' => $start,
            'end' => $end,
            'days' => $days,
            'sessions' => $rows,
            'counts' => ['sessions' => count($rows), 'rated' => $rated, 'unrated' => count($rows) - $rated],
            'scale' => Fields::RPE,
            'rules' => ['min_moving_s' => self::MIN_MOVING_S],
            'filters' => ['unreadable' => $unreadable],
            'basis' => 'Sessions over '.(self::MIN_MOVING_S / 60).' minutes; rated = a session RPE on file, or Strava\'s perceived exertion. sRPE = RPE x minutes (arbitrary units, comparable only with itself).',
        ];
    }

    /**
     * PUT /api/v1/wellness/rpe/{activity} {rpe?, note?, version?}
     *
     * @param  array<string, mixed>  $body
     */
    public static function put(Context $ctx, Activity $activity, array $body): WriteResult
    {
        $writable = array_intersect_key($body, array_flip(Fields::RPE_FIELDS));
        if ($writable === []) {
            return new WriteResult(200, self::show($ctx, $activity) + ['written' => null]);
        }
        $data = Input::validate(Input::decimals($body, ['rpe']), [
            'rpe' => ['sometimes', 'nullable', 'integer', 'between:0,10'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'version' => ['nullable', 'integer', 'min:1'],
        ]);

        $write = fn () => DB::transaction(function () use ($ctx, $activity, $body, $data): WriteResult {
            $row = SessionRpe::query()->where('activity_id', $activity->getKey())->lockForUpdate()->first();
            $created = $row === null;
            if ($row === null) {
                $row = new SessionRpe;
                $row->activity_id = $activity->getKey();
            } else {
                RowVersion::check($row, $body, fn () => self::view($activity, $row));
            }
            if (array_key_exists('rpe', $data)) {
                $row->rpe = $data['rpe'] === null ? null : (int) $data['rpe'];
            }
            if (array_key_exists('note', $data)) {
                $note = $data['note'] === null ? null : trim((string) $data['note']);
                $row->note = $note === '' ? null : $note;
            }
            $row->local_date = $activity->local_date->format('Y-m-d');
            if ($row->rpe === null && $row->note === null) {
                // nothing left: the debrief goes (a new one that says nothing is not written)
                if ($row->exists) {
                    $row->delete();
                }

                return new WriteResult(200, self::show($ctx, $activity) + ['written' => null, 'deleted' => true]);
            }
            RowVersion::save($row);

            return new WriteResult($created ? 201 : 200, self::show($ctx, $activity) + [
                'written' => ['activity_id' => (int) $activity->getKey(), 'version' => (int) $row->version, 'created' => $created],
            ]);
        });
        try {
            return $write();
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23505') {
                throw $e;
            }

            return $write();
        }
    }

    /** DELETE /api/v1/wellness/rpe/{activity}: the whole debrief. */
    public static function delete(Context $ctx, Activity $activity): WriteResult
    {
        $deleted = SessionRpe::query()->where('activity_id', $activity->getKey())->delete() > 0;

        return new WriteResult(200, self::show($ctx, $activity) + ['deleted' => $deleted]);
    }

    /** @return array<string, mixed> */
    public static function view(Activity $a, ?SessionRpe $own): array
    {
        $value = $own?->rpe;
        $strava = $a->perceived_exertion === null ? null : (int) round((float) $a->perceived_exertion);
        $rpe = $value ?? $strava;

        return [
            'rpe' => $rpe,
            'source' => $value !== null ? 'session' : ($strava !== null ? 'device' : null), // device: the watch's (Strava's or Garmin's) perceived exertion
            'session_rpe' => $value,
            'strava_value' => $strava,
            'note' => $own?->note,
            'rated' => $rpe !== null,
            'srpe_load' => Fields::srpe($rpe, $a->moving_time_s === null ? null : (int) $a->moving_time_s),
            'version' => $own === null ? null : (int) ($own->version ?? 1),
            'updated_at' => $own?->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function activityView(Activity $a): array
    {
        return [
            'id' => (int) $a->getKey(),
            'name' => $a->name,
            'sport_type' => $a->sport_type,
            'local_date' => $a->local_date->format('Y-m-d'),
            'start_local' => $a->start_local === null ? null : substr(str_replace(' ', 'T', (string) $a->start_local), 0, 16),
            'moving_time_s' => $a->moving_time_s === null ? null : (int) $a->moving_time_s,
            'distance_m' => $a->distance_m === null || (float) $a->distance_m == 0.0 ? null : (float) $a->distance_m,
        ];
    }
}
