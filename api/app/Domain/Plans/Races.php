<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Nutrition\Support\ClientId;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Support\Stale;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Models\Enums\RaceFormat;
use App\Models\Enums\RacePriority;
use App\Models\Enums\RaceStatus;
use App\Models\Race;
use App\Models\TrainingPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The athlete's races, added and edited on Season: every race on file with all its fields (the
 * season payload shows only the ones in its window that are not cancelled), created, edited field
 * by field and deleted.
 *
 * - SI in and out: metres, seconds, a local date (never converted), a start time as HH:MM.
 *   Missing is not zero: every field but the name, the date and the status may be null.
 * - A race is identified by its slug (`RaceImporter` and a plan file's goal race name it). It is
 *   made once, from the name and the date as the importer makes it, and never changes: a rename
 *   or a new date keeps the links.
 * - A create is idempotent without a key: the same race again (every field equal) answers the
 *   row it made the first time; another race with the same name on the same day gets the next
 *   free slug.
 * - An edit that names the `updated_at` it was made against answers 409 when the row changed
 *   since (`Stale`); without it the fields sent win.
 * - Lap distance and goal laps belong to the backyard format: a write that makes the race a
 *   normal one clears them, and setting them on a normal race is refused. A goal time belongs
 *   to a race with a predictable finish: a write that makes the race a backyard clears it, and
 *   setting it on a backyard is refused.
 * - The result (`activity_id`) is not written here: no field of a request reaches it.
 */
final class Races
{
    /** Races that may share one name and day before a create is refused. */
    public const MAX_SAME_NAME = 20;

    private const MAX_DISTANCE_M = 10_000_000;

    private const MAX_CLIMB_M = 100_000;

    private const MAX_LAP_M = 1_000_000;

    private const MAX_LAPS = 1000;

    /** Thirty days: longer than any multi-day race, far inside the integer column. */
    private const MAX_GOAL_S = 2_592_000;

    private const RULES = [
        'name' => ['sometimes', 'required', 'string', 'max:255'],
        // Postgres has no year 0, and a date far from now is a typing mistake
        'date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2199-12-31'],
        'start_time' => ['sometimes', 'nullable', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]\z/'],
        'sport_type' => ['sometimes', 'nullable', 'string', 'max:48', 'regex:/^[A-Za-z]+\z/'],
        'format' => ['sometimes', 'nullable', 'string', 'in:backyard'],
        // at least a metre: nothing given may round to a distance of zero
        'distance_m' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:'.self::MAX_DISTANCE_M],
        'elevation_gain_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.self::MAX_CLIMB_M],
        'lap_distance_m' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:'.self::MAX_LAP_M],
        'goal_laps' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_LAPS],
        'goal_time_s' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_GOAL_S],
        'goal_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        'priority' => ['sometimes', 'nullable', 'string', 'in:A,B,C'],
        'status' => ['sometimes', 'required', 'string', 'in:planned,done,dnf,dns,cancelled'],
        'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
    ];

    /** What a new race holds for a field the request does not name. */
    private const BLANK = [
        'start_time' => null, 'sport_type' => null, 'format' => null, 'distance_m' => null, 'elevation_gain_m' => null,
        'lap_distance_m' => null, 'goal_laps' => null, 'goal_time_s' => null, 'goal_note' => null, 'priority' => null,
        'status' => 'planned', 'notes' => null,
    ];

    /**
     * GET /api/v1/plan/races: every race, oldest first.
     *
     * @return array<string, mixed>
     */
    public static function list(Context $ctx): array
    {
        $rows = Race::query()->orderBy('local_date')->orderBy('id')->get();
        $plans = self::plans($rows->modelKeys());

        return [
            'today' => $ctx->today,
            'count' => $rows->count(),
            'races' => $rows->map(fn (Race $r) => self::view($r, $plans[(int) $r->getKey()] ?? []))->values()->all(),
            'vocab' => [
                'priorities' => RacePriority::values(),
                'statuses' => RaceStatus::values(),
                'formats' => RaceFormat::values(),
            ],
        ];
    }

    /** @param array<string, mixed> $body */
    public static function create(array $body): WriteResult
    {
        $data = Input::validate($body, ['name' => ['required', 'string', 'max:255'],
            'date' => ['required', ...array_slice(self::RULES['date'], 2)]] + self::RULES);
        $columns = self::columns($data, null) + self::BLANK;
        $base = self::slug((string) $columns['name'], (string) $columns['local_date']);

        for ($n = 1; $n <= self::MAX_SAME_NAME; $n++) {
            $slug = $n === 1 ? $base : "{$base}-{$n}";
            $existing = Race::query()->where('slug', $slug)->first();
            if ($existing === null) {
                try {
                    $race = DB::transaction(function () use ($columns, $slug): Race {
                        $race = new Race;
                        $race->fill($columns);
                        $race->slug = $slug;
                        $race->save();

                        return $race;
                    });

                    return new WriteResult(201, ['race' => self::view($race), 'replayed' => false]);
                } catch (QueryException $e) {
                    // two creates raced for the slug: the other one's row decides below
                    $existing = ClientId::isUniqueViolation($e) ? Race::query()->where('slug', $slug)->first() : null;
                    if ($existing === null) {
                        throw $e;
                    }
                }
            }
            if (! $existing->fill($columns)->isDirty()) {
                return new WriteResult(200, ['race' => self::view($existing), 'replayed' => true]);
            }
        }
        Input::fail('name', 'taken');
    }

    /** @param array<string, mixed> $body */
    public static function update(Race $race, array $body): WriteResult
    {
        $data = Input::validate($body, self::RULES);

        return DB::transaction(function () use ($race, $body, $data): WriteResult {
            /** @var Race $row */
            $row = Race::query()->whereKey($race->getKey())->lockForUpdate()->firstOrFail();
            Stale::check($row, $body, fn () => self::view($row));
            $row->fill(self::columns($data, $row));
            $row->save();

            return new WriteResult(200, ['race' => self::view($row), 'replayed' => false]);
        });
    }

    /**
     * Delete a race. A training plan that names it as its goal stays and loses the link (the
     * foreign key sets it null); a linked result stays among the activities.
     */
    public static function delete(Race $race): WriteResult
    {
        return DB::transaction(function () use ($race): WriteResult {
            $id = (int) $race->getKey();
            $plans = TrainingPlan::query()->where('race_id', $id)->count();
            $race->delete();

            return new WriteResult(200, ['deleted' => $id, 'plans_unlinked' => $plans]);
        });
    }

    /**
     * @param  list<array{id: int, title: string}>|null  $plans  the plans that name it as their goal (looked up when null)
     * @return array<string, mixed>
     */
    public static function view(Race $r, ?array $plans = null): array
    {
        $id = (int) $r->getKey();

        return [
            'id' => $id,
            'slug' => $r->slug,
            'name' => $r->name,
            'date' => $r->local_date->format('Y-m-d'),
            'start_time' => $r->start_time === null ? null : substr((string) $r->start_time, 0, 5),
            'sport_type' => $r->sport_type,
            'format' => $r->format?->value,
            'distance_m' => $r->distance_m,
            'elevation_gain_m' => $r->elevation_gain_m,
            'lap_distance_m' => $r->lap_distance_m,
            'goal_laps' => $r->goal_laps,
            'goal_time_s' => $r->goal_time_s,
            'goal_note' => $r->goal_note,
            'priority' => $r->priority?->value,
            'status' => $r->status?->value,
            'notes' => $r->notes,
            'result_activity_id' => $r->activity_id === null ? null : (int) $r->activity_id,
            'plans' => $plans ?? (self::plans([$id])[$id] ?? []),
            'updated_at' => Stale::stamp($r->updated_at),
        ];
    }

    /**
     * The validated fields as columns, cleaned; only the keys the request named.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function columns(array $data, ?Race $row): array
    {
        $out = [];
        if (array_key_exists('name', $data)) {
            $out['name'] = self::text('name', $data['name'], false) ?? Input::fail('name', 'required');
        }
        if (array_key_exists('date', $data)) {
            $out['local_date'] = (string) $data['date'];
        }
        if (array_key_exists('start_time', $data)) {
            // with seconds, the form Postgres gives back: the same time again is not a change
            $out['start_time'] = $data['start_time'] === null ? null : $data['start_time'].':00';
        }
        foreach (['sport_type', 'format', 'priority', 'status'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }
        foreach (['distance_m', 'elevation_gain_m', 'lap_distance_m'] as $key) {
            if (array_key_exists($key, $data)) {
                // to the millimetre: kilometres typed on a screen do not arrive as float noise
                $out[$key] = $data[$key] === null ? null : round((float) $data[$key], 3);
            }
        }
        foreach (['goal_laps', 'goal_time_s'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === null ? null : (int) $data[$key];
            }
        }
        foreach (['goal_note', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = self::text($key, $data[$key], true);
            }
        }

        $format = array_key_exists('format', $out) ? $out['format'] : $row?->format?->value;
        $backyard = $format === RaceFormat::Backyard->value;
        foreach (['lap_distance_m' => ! $backyard, 'goal_laps' => ! $backyard, 'goal_time_s' => $backyard] as $key => $foreign) {
            if (! $foreign) {
                continue;
            }
            if (($out[$key] ?? null) !== null) {
                Input::fail($key, $backyard ? 'not_backyard' : 'backyard_only');
            }
            if (array_key_exists('format', $out)) {
                $out[$key] = null;
            }
        }

        return $out;
    }

    /**
     * Typed text as it is stored: valid UTF-8, no control characters (a multi-line field keeps
     * its line feeds and tabs), no space around it; null when nothing is left.
     */
    private static function text(string $field, mixed $value, bool $multiline): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = (string) $value;
        if (! mb_check_encoding($text, 'UTF-8')) {
            Input::fail($field, 'encoding');
        }
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = preg_replace($multiline ? '/[^\P{Cc}\n\t]/u' : '/\p{Cc}+/u', $multiline ? '' : ' ', $text) ?? Input::fail($field, 'encoding');
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * The slug `RaceImporter` gives a race without an id of its own (the name and the date),
     * with the name cut so the date and a counter always fit the column.
     */
    private static function slug(string $name, string $date): string
    {
        $stem = rtrim(substr(Str::slug($name), 0, 80), '-');

        return ($stem === '' ? 'race' : $stem).'-'.$date;
    }

    /**
     * @param  array<int, mixed>  $raceIds
     * @return array<int, list<array{id: int, title: string}>>
     */
    private static function plans(array $raceIds): array
    {
        $out = [];
        if ($raceIds === []) {
            return $out;
        }
        foreach (TrainingPlan::query()->whereIn('race_id', $raceIds)->orderBy('start_date')->orderBy('id')->get(['id', 'title', 'race_id']) as $plan) {
            $out[(int) $plan->race_id][] = ['id' => (int) $plan->getKey(), 'title' => (string) $plan->title];
        }

        return $out;
    }
}
