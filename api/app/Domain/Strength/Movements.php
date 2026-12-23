<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;

/**
 * Which book entry a write names (a session line, a max, a book edit): a book entry by id, a
 * catalogue movement by its catalogue id (its book entry, made on first use: source athlete,
 * key = the catalogue id, the catalogue's English name), or a typed name resolved exactly (book,
 * then catalogue; two candidates is a 422 `ambiguous` with both). A name nothing knows becomes a
 * movement of the user's own, English only: a Serbian letter is a 422 `name_not_english` (the
 * Serbian word belongs in the aliases, where it still resolves).
 */
final class Movements
{
    public function __construct(private readonly User $user, private ExerciseIndex $index) {}

    public function index(): ExerciseIndex
    {
        return $this->index;
    }

    /**
     * @param  array<string, mixed>  $in  user_exercise_id | exercise | name (+ metric for a new one)
     * @return array{user_exercise_id: int, name: string, metric: string, created: bool}
     */
    public function forWrite(array $in, bool $allowNew = true): array
    {
        if (($in['user_exercise_id'] ?? null) !== null) {
            $m = $this->index->forBook((int) $in['user_exercise_id']);
            if ($m === null) {
                throw StrengthError::field('user_exercise_id', 'not_found', 'No such exercise in the book.');
            }

            return ['user_exercise_id' => (int) $in['user_exercise_id'], 'name' => $m['name'], 'metric' => $m['metric'], 'created' => false];
        }
        if (($in['exercise'] ?? null) !== null) {
            $m = $this->index->forCatalogueSlug((string) $in['exercise']);
            if ($m === null) {
                throw StrengthError::field('exercise', 'not_found', 'No such catalogue exercise.');
            }

            return $this->bookEntryFor($m);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw StrengthError::field('exercise', 'required', 'Name the exercise (user_exercise_id, exercise or name).');
        }
        $found = $this->index->resolve($name);
        if ($found['state'] === 'resolved') {
            return $this->bookEntryFor($found['movement']);
        }
        if ($found['state'] === 'ambiguous') {
            throw StrengthError::field('name', 'ambiguous', 'That name means more than one exercise; pick one.', [
                'candidates' => array_map([ExerciseIndex::class, 'shape'], $found['candidates']),
            ]);
        }
        if (! $allowNew) {
            throw StrengthError::field('name', 'not_found', 'No exercise has that name.');
        }

        return $this->createOwn($name, (string) ($in['metric'] ?? 'weight_reps'), [], null, null);
    }

    /**
     * A new movement of the user's own (not in the catalogue).
     *
     * @param  list<string>  $aliases
     * @param  list<string>|null  $primary
     * @param  list<string>|null  $secondary
     * @return array{user_exercise_id: int, name: string, metric: string, created: bool}
     */
    public function createOwn(string $name, string $metric, array $aliases, ?array $primary, ?array $secondary,
        ?string $note = null, ?string $clientId = null): array
    {
        if (Fold::hasSerbianLetter($name)) {
            throw StrengthError::field('name', 'name_not_english', 'Exercise names are English; a Serbian word goes in the aliases.');
        }
        $key = Fold::key($name);
        if ($key === '') {
            throw StrengthError::field('name', 'invalid', 'That name has no letters.');
        }
        if (UserExercise::query()->where('key', $key)->exists()) {
            throw StrengthError::field('name', 'exists', 'That exercise is in the book already.');
        }
        /** @var UserExercise $entry */
        $entry = $this->user->userExercises()->create([
            'client_id' => $clientId,
            'exercise_id' => null,
            'key' => $key,
            'name' => $name,
            'aliases' => $aliases,
            'metric' => $metric,
            'primary_muscles' => $primary ?? [],
            'secondary_muscles' => $secondary ?? [],
            'source' => 'athlete',
            'note' => $note,
            'version' => 1,
        ]);
        $this->index = ExerciseIndex::load($this->today());

        return ['user_exercise_id' => (int) $entry->getKey(), 'name' => $name, 'metric' => $metric, 'created' => true];
    }

    /**
     * @param  array<string, mixed>  $m  a movement of the index
     * @return array{user_exercise_id: int, name: string, metric: string, created: bool}
     */
    public function bookEntryFor(array $m, ?string $clientId = null): array
    {
        if ($m['user_exercise_id'] !== null) {
            return ['user_exercise_id' => (int) $m['user_exercise_id'], 'name' => $m['name'], 'metric' => $m['metric'], 'created' => false];
        }
        $key = (string) $m['slug'];
        /** @var UserExercise|null $entry */
        $entry = UserExercise::query()->where('key', $key)->first();
        $created = false;
        if ($entry === null) {
            $entry = $this->user->userExercises()->create([
                'client_id' => $clientId,
                'exercise_id' => $m['exercise_id'],
                'key' => $key,
                'name' => $m['name'],
                'aliases' => [],
                'metric' => $m['metric'],
                'pattern' => $m['pattern'],
                'equipment' => $m['equipment'],
                'source' => 'athlete',
                'version' => 1,
            ]);
            $created = true;
            $this->index = ExerciseIndex::load($this->today());
        }

        return ['user_exercise_id' => (int) $entry->getKey(), 'name' => $m['name'], 'metric' => $m['metric'], 'created' => $created];
    }

    private function today(): string
    {
        return CarbonImmutable::now($this->user->timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m-d');
    }
}
