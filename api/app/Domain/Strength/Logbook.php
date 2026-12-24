<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Context;
use App\Models\StrengthMax;
use App\Models\StrengthSet;

/**
 * Every set the signed-in user has logged and every max on file, read once and grouped by
 * movement (ExerciseIndex: two book entries wrapping one catalogue row are one movement), for the
 * Strength page. Two queries whatever the size of the history: the sets with their session's
 * date, time and ids, and the maxes. Raw rows, not models.
 *
 * Only sets that name a book entry are read (a line nobody resolved belongs to no exercise), and
 * nothing dated after the user's today. A session without sets is not here at all: what was done
 * in it is unknown, so it neither counts nor resets anything.
 */
final class Logbook
{
    /** @var array<string, array<int, array<string, mixed>>> sessions by movement ref, then session id, oldest first */
    private array $sessions = [];

    /** @var array<string, list<array{local_date: string, weight_kg: float, reps: int}>> maxes by movement ref */
    private array $maxes = [];

    /** @var array<int, list<string>> the movements of each session, in the order they were done */
    private array $order = [];

    /** @var array<string, mixed>|null the latest session with a set */
    private ?array $latest = null;

    /** @var array<string, Progress> */
    private array $progress = [];

    private function __construct(private readonly ExerciseIndex $index, private readonly string $today) {}

    /**
     * @param  list<int>|null  $only  book entry ids to read (one movement's), null for the whole history
     */
    public static function load(Context $ctx, ExerciseIndex $index, ?array $only = null): self
    {
        $log = new self($index, $ctx->today);
        $sets = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->whereNotNull('strength_sets.user_exercise_id')
            ->where('s.local_date', '<=', $ctx->today)
            ->when($only !== null, fn ($q) => $q->whereIn('strength_sets.user_exercise_id', $only))
            ->orderBy('s.local_date')->orderByRaw('s.time asc nulls first')->orderBy('s.id')
            ->orderBy('strength_sets.position')->orderBy('strength_sets.set_index')->orderBy('strength_sets.id')
            ->select(['strength_sets.user_exercise_id as ue', 'strength_sets.kind', 'strength_sets.reps', 'strength_sets.weight_kg',
                'strength_sets.seconds', 'strength_sets.distance_m', 'strength_sets.per_side', 'strength_sets.rpe',
                's.id as session_id', 's.client_id', 's.activity_id', 's.local_date', 's.time'])
            ->toBase()->get();
        foreach ($sets as $row) {
            $ref = $index->forBook((int) $row->ue)['ref'] ?? null;
            if ($ref === null) {
                continue;
            }
            $id = (int) $row->session_id;
            if (! isset($log->sessions[$ref][$id])) {
                // rows come oldest session first, so the last header made is the latest session's
                $log->sessions[$ref][$id] = $log->latest = [
                    'session_id' => $id,
                    'client_id' => $row->client_id,
                    'activity_id' => $row->activity_id === null ? null : (int) $row->activity_id,
                    'local_date' => substr((string) $row->local_date, 0, 10),
                    'time' => $row->time === null ? null : substr((string) $row->time, 0, 5),
                    'sets' => [],
                ];
                $log->order[$id][] = $ref;
            }
            $log->sessions[$ref][$id]['sets'][] = [
                'reps' => $row->reps === null ? null : (int) $row->reps,
                'weight_kg' => $row->weight_kg === null ? null : (float) $row->weight_kg,
                'seconds' => $row->seconds === null ? null : (float) $row->seconds,
                'distance_m' => $row->distance_m === null ? null : (float) $row->distance_m,
                'per_side' => (bool) $row->per_side,
                'kind' => (string) ($row->kind ?? 'normal'),
                'rpe' => $row->rpe === null ? null : (float) $row->rpe,
            ];
        }

        $maxes = StrengthMax::query()->where('local_date', '<=', $ctx->today)
            ->when($only !== null, fn ($q) => $q->whereIn('user_exercise_id', $only))
            ->orderBy('local_date')->orderBy('id')
            ->toBase()->get(['user_exercise_id', 'local_date', 'weight_kg', 'reps']);
        foreach ($maxes as $row) {
            $ref = $index->forBook((int) $row->user_exercise_id)['ref'] ?? null;
            if ($ref !== null) {
                $log->maxes[$ref][] = ['local_date' => substr((string) $row->local_date, 0, 10),
                    'weight_kg' => (float) $row->weight_kg, 'reps' => (int) $row->reps];
            }
        }

        return $log;
    }

    /** @return list<string> the movements with at least one session, in no particular order */
    public function refs(): array
    {
        return array_keys($this->sessions);
    }

    /** One movement read by the page's rules (Progress); one without a set is an empty history. */
    public function progress(string $ref): Progress
    {
        if (isset($this->progress[$ref])) {
            return $this->progress[$ref];
        }
        $movement = $this->index->get($ref) ?? [];
        $equipment = $movement['equipment'] ?? null;

        return $this->progress[$ref] = new Progress(
            array_values($this->sessions[$ref] ?? []),
            $this->maxes[$ref] ?? [],
            (string) ($movement['metric'] ?? 'weight_reps'),
            Rules::addedLoad($equipment, $movement['slug'] ?? null),
            $equipment === Rules::BAND_EQUIPMENT,
            $this->today,
            Rules::trainsMuscles($movement['pattern'] ?? null, $movement['category'] ?? null),
        );
    }

    /**
     * The latest session with a set: its ids, date and time, and its movements in the order they
     * were done.
     *
     * @return array{session_id: int, client_id: string|null, activity_id: int|null, local_date: string, time: string|null, refs: list<string>}|null
     */
    public function latest(): ?array
    {
        if ($this->latest === null) {
            return null;
        }
        $session = $this->latest;
        unset($session['sets']);

        return $session + ['refs' => $this->order[$session['session_id']] ?? []];
    }

    /** Where a movement stands in a session's own order (for sorting the movements of one session). */
    public function position(int $sessionId, string $ref): int
    {
        $at = array_search($ref, $this->order[$sessionId] ?? [], true);

        return $at === false ? PHP_INT_MAX : (int) $at;
    }
}
