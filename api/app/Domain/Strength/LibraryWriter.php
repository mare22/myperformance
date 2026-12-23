<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Models\StrengthMax;
use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The writes beside the sessions: tested maxes (the one number a percentage table is read from)
 * and the exercise book (the user's own movements and their aliases). Same contract as
 * SessionWriter: an idempotent create by `client_id`, field-by-field edits, 409 `stale` on an
 * older `version`, 422 with codes.
 *
 * - A max is a tested max (`tested: true`, source athlete) of one movement on one day: weight_kg
 *   above 0, reps 1 by default (only a single is a one-rep max; a tested 3RM is kept and shown as
 *   what it is), never in the future, never an estimate.
 * - A book entry wraps a catalogue movement (its name stays the catalogue's English one) or is a
 *   movement of the user's own (English name; muscles from the 17 the catalogue knows). Aliases
 *   are the user's words, any language; an alias that another movement in the book already
 *   answers to is refused (`alias_taken`), because two candidates would mean neither.
 */
final class LibraryWriter
{
    public function __construct(private readonly User $user) {}

    private function today(): string
    {
        return CarbonImmutable::now($this->user->timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m-d');
    }

    private function movements(): Movements
    {
        return new Movements($this->user, ExerciseIndex::load($this->today()));
    }

    /* ---- maxes ---------------------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: StrengthMax, 1: bool}
     */
    public function createMax(array $input): array
    {
        $in = StrengthError::validate($input, [
            'client_id' => ['nullable', 'uuid'],
            'user_exercise_id' => ['nullable', 'integer', 'min:1'],
            'exercise' => ['nullable', 'string', 'max:128'],
            'name' => ['nullable', 'string', 'max:120'],
            'local_date' => ['required', 'date_format:Y-m-d'],
            'weight_kg' => ['required', 'numeric', 'gt:0', 'max:'.Rules::WEIGHT_KG_MAX],
            'reps' => ['nullable', 'integer', 'min:1', 'max:20'],
            'body_mass_kg' => ['nullable', 'numeric', 'gt:0', 'max:'.Rules::BODY_MASS_MAX],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
        ]);
        if (($in['client_id'] ?? null) !== null && ($found = StrengthMax::query()->where('client_id', $in['client_id'])->first()) !== null) {
            return [$found, false];
        }
        $this->notFuture($in['local_date']);

        try {
            $max = DB::transaction(function () use ($in): StrengthMax {
                $movement = $this->movements()->forWrite($in, false);

                return StrengthMax::query()->create([
                    'client_id' => $in['client_id'] ?? null,
                    'user_exercise_id' => $movement['user_exercise_id'],
                    'local_date' => $in['local_date'],
                    'weight_kg' => (float) $in['weight_kg'],
                    'reps' => (int) ($in['reps'] ?? 1),
                    'tested' => true,
                    'body_mass_kg' => $in['body_mass_kg'] ?? null,
                    'source' => 'athlete',
                    'note' => self::text($in['note'] ?? null),
                    'version' => 1,
                ]);
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505' && ($found = StrengthMax::query()->where('client_id', $in['client_id'] ?? '')->first()) !== null) {
                return [$found, false];
            }
            throw $e;
        }

        return [$max->refresh(), true];
    }

    /** @param  array<string, mixed>  $input */
    public function updateMax(StrengthMax $max, array $input): StrengthMax
    {
        $in = StrengthError::validate($input, [
            'version' => ['nullable', 'integer'],
            'local_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'weight_kg' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:'.Rules::WEIGHT_KG_MAX],
            'reps' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'body_mass_kg' => ['nullable', 'numeric', 'gt:0', 'max:'.Rules::BODY_MASS_MAX],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
        ]);

        return DB::transaction(function () use ($max, $in): StrengthMax {
            $max = StrengthMax::query()->whereKey($max->getKey())->lockForUpdate()->firstOrFail();
            $this->fresh($max, $in, fn (StrengthMax $m) => self::maxShape($m));
            if (array_key_exists('local_date', $in)) {
                $this->notFuture($in['local_date']);
                $max->local_date = $in['local_date'];
            }
            foreach (['weight_kg', 'reps', 'body_mass_kg'] as $field) {
                if (array_key_exists($field, $in)) {
                    $max->{$field} = $in[$field];
                }
            }
            if (array_key_exists('note', $in)) {
                $max->note = self::text($in['note']);
            }
            $this->bump($max);

            return $max->refresh();
        });
    }

    public function deleteMax(StrengthMax $max): void
    {
        $max->delete();
    }

    /** @return array<string, mixed> */
    public static function maxShape(StrengthMax $m): array
    {
        return [
            'id' => (int) $m->getKey(),
            'client_id' => $m->client_id,
            'version' => (int) ($m->version ?? 1),
            'user_exercise_id' => (int) $m->user_exercise_id,
            'local_date' => $m->local_date?->format('Y-m-d'),
            'weight_kg' => $m->weight_kg,
            'reps' => $m->reps,
            'tested' => (bool) $m->tested,
            'body_mass_kg' => $m->body_mass_kg,
            'source' => $m->source?->value,
            'note' => $m->note,
        ];
    }

    /* ---- the exercise book ---------------------------------------------------------------- */

    /**
     * A book entry: wrap a catalogue movement (`exercise`) or add one of the user's own
     * (`name`, English, with its `metric` and muscles).
     *
     * @param  array<string, mixed>  $input
     * @return array{0: UserExercise, 1: bool}
     */
    public function createEntry(array $input): array
    {
        $in = StrengthError::validate($input, self::entryRules() + [
            'client_id' => ['nullable', 'uuid'],
            'exercise' => ['nullable', 'string', 'max:128'],
        ]);
        if (($in['client_id'] ?? null) !== null && ($found = UserExercise::query()->where('client_id', $in['client_id'])->first()) !== null) {
            return [$found, false];
        }
        $aliases = $this->aliases($in['aliases'] ?? [], null);

        try {
            [$id, $created] = DB::transaction(function () use ($in, $aliases): array {
                $movements = $this->movements();
                if (($in['exercise'] ?? null) !== null) {
                    $m = $movements->index()->forCatalogueSlug((string) $in['exercise']);
                    if ($m === null) {
                        throw StrengthError::field('exercise', 'not_found', 'No such catalogue exercise.');
                    }
                    $entry = $movements->bookEntryFor($m, $in['client_id'] ?? null);
                } else {
                    $name = trim((string) ($in['name'] ?? ''));
                    if ($name === '') {
                        throw StrengthError::field('name', 'required', 'Name the exercise or pick a catalogue one.');
                    }
                    $found = $movements->index()->resolve($name);
                    if ($found['state'] !== 'none') {
                        throw StrengthError::field('name', 'exists', 'An exercise of that name exists already.', [
                            'candidates' => array_map([ExerciseIndex::class, 'shape'],
                                $found['movement'] !== null ? [$found['movement']] : $found['candidates']),
                        ]);
                    }
                    $entry = $movements->createOwn($name, (string) ($in['metric'] ?? 'weight_reps'), [],
                        $in['primary_muscles'] ?? [], $in['secondary_muscles'] ?? [], self::text($in['note'] ?? null), $in['client_id'] ?? null);
                }
                if ($aliases !== []) {
                    $row = UserExercise::query()->findOrFail($entry['user_exercise_id']);
                    $this->aliases($aliases, (int) $row->getKey());
                    $row->aliases = array_values(array_unique([...($row->aliases ?? []), ...$aliases]));
                    $row->save();
                }

                return [$entry['user_exercise_id'], $entry['created']];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505' && ($found = UserExercise::query()->where('client_id', $in['client_id'] ?? '')->first()) !== null) {
                return [$found, false];
            }
            throw $e;
        }

        return [UserExercise::query()->findOrFail($id), $created];
    }

    /** @param  array<string, mixed>  $input */
    public function updateEntry(UserExercise $entry, array $input): UserExercise
    {
        $in = StrengthError::validate($input, ['version' => ['nullable', 'integer']] + self::entryRules());

        return DB::transaction(function () use ($entry, $in): UserExercise {
            $entry = UserExercise::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->fresh($entry, $in, fn (UserExercise $e) => ['id' => (int) $e->getKey(), 'version' => (int) ($e->version ?? 1),
                'name' => $e->name, 'aliases' => $e->aliases, 'metric' => $e->metric?->value, 'note' => $e->note]);
            $own = $entry->exercise_id === null;
            if (array_key_exists('name', $in) && $in['name'] !== null && trim((string) $in['name']) !== $entry->name) {
                if (! $own) {
                    throw StrengthError::field('name', 'name_is_catalogue', 'A catalogue movement keeps its English name; add your word as an alias.');
                }
                $name = trim((string) $in['name']);
                if (Fold::hasSerbianLetter($name)) {
                    throw StrengthError::field('name', 'name_not_english', 'Exercise names are English; a Serbian word goes in the aliases.');
                }
                $entry->name = $name;
            }
            if (array_key_exists('aliases', $in)) {
                $entry->aliases = $this->aliases($in['aliases'] ?? [], (int) $entry->getKey());
            }
            if (array_key_exists('metric', $in) && $in['metric'] !== null) {
                $entry->metric = $in['metric'];
            }
            if (array_key_exists('note', $in)) {
                $entry->note = self::text($in['note']);
            }
            foreach (['primary_muscles', 'secondary_muscles'] as $field) {
                if (array_key_exists($field, $in)) {
                    if (! $own && $in[$field] !== null) {
                        throw StrengthError::field($field, 'muscles_are_catalogue', "A catalogue movement's muscles are the catalogue's.");
                    }
                    $entry->{$field} = $in[$field] ?? ($own ? [] : null);
                }
            }
            $this->bump($entry);

            return $entry->refresh();
        });
    }

    /** @return array<string, mixed> */
    private static function entryRules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:120'],
            'metric' => ['nullable', 'in:'.implode(',', SetMath::METRICS)],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
            'aliases' => ['nullable', 'array', 'max:30'],
            'aliases.*' => ['required', 'string', 'max:80'],
            'primary_muscles' => ['nullable', 'array', 'max:17'],
            'primary_muscles.*' => ['required', 'in:'.implode(',', Rules::MUSCLES)],
            'secondary_muscles' => ['nullable', 'array', 'max:17'],
            'secondary_muscles.*' => ['required', 'in:'.implode(',', Rules::MUSCLES)],
        ];
    }

    /**
     * Clean aliases (trimmed, one per folded spelling) and refuse one another movement in the book
     * answers to already.
     *
     * @param  list<string>  $aliases
     * @return list<string>
     */
    private function aliases(array $aliases, ?int $ownId): array
    {
        $out = [];
        $seen = [];
        foreach ($aliases as $alias) {
            $alias = trim((string) $alias);
            $folded = Fold::text($alias);
            if ($folded === '' || isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $out[] = $alias;
        }
        if ($ownId === null || $out === []) {
            return $out;
        }
        foreach (UserExercise::query()->where('id', '!=', $ownId)->get(['id', 'key', 'name', 'aliases']) as $other) {
            foreach ([$other->key, $other->name, ...($other->aliases ?? [])] as $word) {
                if (isset($seen[Fold::text((string) $word)])) {
                    throw StrengthError::field('aliases', 'alias_taken', 'Another exercise in the book answers to that word already.', [
                        'alias' => $word, 'user_exercise_id' => (int) $other->getKey(),
                    ]);
                }
            }
        }

        return $out;
    }

    /* ---- shared --------------------------------------------------------------------------- */

    private function notFuture(string $date): void
    {
        if ($date > $this->today()) {
            throw StrengthError::field('local_date', 'future', 'A max cannot be in the future.');
        }
    }

    /** @param  array<string, mixed>  $in */
    private function fresh(Model $row, array $in, callable $shape): void
    {
        $sent = $in['version'] ?? null;
        $current = (int) ($row->getAttribute('version') ?? 1);
        if ($sent !== null && (int) $sent !== $current) {
            throw StrengthError::conflict('stale', 'This row changed since that version was read.', ['version' => $current, 'current' => $shape($row)]);
        }
    }

    private function bump(Model $row): void
    {
        if ($row->isDirty()) {
            $row->setAttribute('version', (int) ($row->getAttribute('version') ?? 1) + 1);
            $row->save();
        }
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
