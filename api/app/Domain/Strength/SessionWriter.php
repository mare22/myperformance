<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Models\Activity;
use App\Models\Enums\EntrySource;
use App\Models\Enums\ParseStatus;
use App\Models\StrengthSession;
use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;
use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every write of the manual set logger, for the signed-in user.
 *
 * - **Creates are idempotent.** A create names a client-made `client_id` (uuid); the same id again
 *   returns the row it made the first time (`created: false`, HTTP 200), so an offline outbox may
 *   repeat it safely. A race on the same id ends the same way (the unique key decides).
 * - **Edits merge field by field**: a key that is absent is left alone, `null` clears it.
 * - **Stale edits are refused.** A row carries `version`, raised on every change of a field a
 *   client sets; an edit naming an older version is a 409 `stale` with the row as it is now.
 *   Server-made fields (a manual session's sentence, a line's text, positions) never raise it.
 * - **Manual sessions** (source manual, status parsed) are written set by set: their exercises
 *   and sets are the record, and the sentence is recomposed from them on every change
 *   (Sentence). A typed sentence is stored verbatim as a pending session (source app) and waits
 *   for Obradi; its exercises cannot be written by hand (409 `not_parsed`). A parsed
 *   session that is not manual (a parsed sentence) takes set corrections: the sentence stays as
 *   written and the session is marked `corrected_by_athlete`, the line's basis "athlete".
 * - **One activity is one session**: linking a second session to an activity is a 409
 *   `activity_taken`. A standalone session links itself to the day's gym activity when exactly
 *   one fits (StrengthLinker).
 */
final class SessionWriter
{
    private ?Movements $movements = null;

    public function __construct(private readonly User $user) {}

    private function locale(): string
    {
        $locale = $this->user->locale;

        return $locale instanceof \BackedEnum ? (string) $locale->value : (string) ($locale ?: 'sr');
    }

    private function today(): string
    {
        return CarbonImmutable::now($this->user->timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m-d');
    }

    private function movements(): Movements
    {
        return $this->movements ??= new Movements($this->user, ExerciseIndex::load($this->today()));
    }

    /* ---- rules ---------------------------------------------------------------------------- */

    /** @return array<string, mixed> */
    private static function setRules(string $prefix = ''): array
    {
        return [
            $prefix.'client_id' => ['nullable', 'uuid'],
            $prefix.'reps' => ['nullable', 'integer', 'min:0', 'max:'.Rules::REPS_MAX],
            $prefix.'weight_kg' => ['nullable', 'numeric', 'gt:0', 'max:'.Rules::WEIGHT_KG_MAX],
            $prefix.'seconds' => ['nullable', 'numeric', 'min:0', 'max:'.Rules::SECONDS_MAX],
            $prefix.'distance_m' => ['nullable', 'numeric', 'min:0', 'max:'.Rules::DISTANCE_M_MAX],
            $prefix.'per_side' => ['nullable', 'boolean'],
            $prefix.'kind' => ['nullable', 'in:normal,warmup,dropset,failure'],
            $prefix.'rpe' => ['nullable', 'numeric', 'min:0', 'max:10'],
            $prefix.'position' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, mixed> */
    private static function exerciseRules(string $prefix = ''): array
    {
        return [
            $prefix.'client_id' => ['nullable', 'uuid'],
            $prefix.'user_exercise_id' => ['nullable', 'integer', 'min:1'],
            $prefix.'exercise' => ['nullable', 'string', 'max:128'],
            $prefix.'name' => ['nullable', 'string', 'max:120'],
            $prefix.'metric' => ['nullable', 'in:'.implode(',', SetMath::METRICS)],
            $prefix.'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
            $prefix.'position' => ['nullable', 'integer', 'min:0'],
            $prefix.'sets' => ['nullable', 'array', 'max:'.Rules::MAX_SETS],
        ];
    }

    /* ---- sessions ------------------------------------------------------------------------- */

    /**
     * POST /strength/sessions.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: StrengthSession, 1: bool}
     */
    public function createSession(array $input): array
    {
        $rules = [
            'client_id' => ['nullable', 'uuid'],
            'activity_id' => ['nullable', 'integer', 'min:1'],
            'local_date' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
            'sentence' => ['nullable', 'string', 'max:'.Rules::SENTENCE_MAX],
            'exercises' => ['nullable', 'array', 'max:'.Rules::MAX_EXERCISES],
        ];
        foreach (self::exerciseRules('exercises.*.') as $k => $r) {
            $rules[$k] = $r;
        }
        foreach (self::setRules('exercises.*.sets.*.') as $k => $r) {
            $rules[$k] = $r;
        }
        $in = StrengthError::validate($input, $rules);

        if (($in['client_id'] ?? null) !== null && ($found = $this->byClientId(StrengthSession::class, $in['client_id'])) !== null) {
            return [$found, false];
        }
        $sentence = isset($in['sentence']) ? trim((string) $in['sentence']) : null;
        $exercises = $in['exercises'] ?? [];
        if ($sentence !== null && $sentence !== '' && $exercises !== []) {
            throw StrengthError::field('sentence', 'sentence_or_exercises', 'A session is a sentence (pending) or exercises (manual), not both.');
        }
        if ($sentence === '' && array_key_exists('sentence', $in)) {
            throw StrengthError::field('sentence', 'required', 'An empty sentence.');
        }

        $activity = null;
        if (($in['activity_id'] ?? null) !== null) {
            $activity = $this->gymActivity((int) $in['activity_id']);
        } elseif (($in['local_date'] ?? null) === null) {
            throw StrengthError::field('local_date', 'required', 'A standalone session needs its date.');
        }
        $date = $activity !== null ? $activity->local_date->format('Y-m-d') : (string) $in['local_date'];
        $time = isset($in['time']) ? substr((string) $in['time'], 0, 5)
            : ($activity?->start_local !== null ? $activity->start_local->format('H:i') : null);
        $pending = $sentence !== null;

        try {
            $session = DB::transaction(function () use ($in, $activity, $date, $time, $pending, $sentence, $exercises): StrengthSession {
                /** @var StrengthSession $session */
                $session = $this->user->strengthSessions()->create([
                    'client_id' => $in['client_id'] ?? null,
                    'activity_id' => $activity?->getKey(),
                    'local_date' => $date,
                    'time' => $time,
                    'note' => self::text($in['note'] ?? null),
                    'sentence' => $pending ? $sentence : '',
                    'status' => $pending ? ParseStatus::Pending->value : ParseStatus::Parsed->value,
                    'source' => $pending ? EntrySource::App->value : EntrySource::Manual->value,
                    'parsed_at' => $pending ? null : now(),
                    'parsed_by' => $pending ? null : 'manual',
                    'version' => 1,
                ]);
                foreach (array_values($exercises) as $i => $exercise) {
                    $this->insertExercise($session, $exercise, $i);
                }
                if (! $pending) {
                    $this->recompose($session);
                }
                if ($activity === null) {
                    StrengthLinker::linkSession($session);
                }

                return $session;
            });
        } catch (QueryException $e) {
            if ($this->isUnique($e) && ($found = $this->byClientId(StrengthSession::class, $in['client_id'] ?? null)) !== null) {
                return [$found, false];
            }
            if ($this->isUnique($e) && $activity !== null) {
                throw $this->taken($activity);
            }
            throw $e;
        }

        return [$session->refresh(), true];
    }

    /** @param  array<string, mixed>  $input */
    public function updateSession(StrengthSession $session, array $input): StrengthSession
    {
        $in = StrengthError::validate($input, [
            'version' => ['nullable', 'integer'],
            'local_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
            'activity_id' => ['nullable', 'integer', 'min:1'],
            'sentence' => ['sometimes', 'required', 'string', 'max:'.Rules::SENTENCE_MAX],
        ]);

        return DB::transaction(function () use ($session, $in): StrengthSession {
            $session = $this->lock($session);
            $this->fresh($session, $in, fn (StrengthSession $s) => self::sessionVersion($s));

            if (array_key_exists('activity_id', $in)) {
                if ($in['activity_id'] === null) {
                    $session->activity_id = null;
                } elseif ((int) $in['activity_id'] !== (int) $session->activity_id) {
                    $activity = $this->gymActivity((int) $in['activity_id']);
                    $session->activity_id = $activity->getKey();
                    $session->local_date = $activity->local_date->format('Y-m-d');
                }
            }
            if (array_key_exists('local_date', $in) && $in['local_date'] !== $session->local_date?->format('Y-m-d')) {
                if ($session->activity_id !== null) {
                    throw StrengthError::field('local_date', 'linked_date', "A session linked to an activity has the activity's date.");
                }
                $session->local_date = $in['local_date'];
            }
            if (array_key_exists('time', $in)) {
                $session->time = $in['time'] === null ? null : substr((string) $in['time'], 0, 5);
            }
            if (array_key_exists('note', $in)) {
                $session->note = self::text($in['note']);
            }
            if (array_key_exists('sentence', $in)) {
                if ($session->status === ParseStatus::Parsed) {
                    throw StrengthError::conflict('sentence_locked', 'A parsed or manual session keeps its sentence; edit its sets.');
                }
                $session->sentence = trim((string) $in['sentence']);
            }
            try {
                $this->bump($session);
            } catch (QueryException $e) {
                if ($this->isUnique($e) && $session->activity_id !== null) {
                    throw $this->taken(Activity::query()->findOrFail($session->activity_id));
                }
                throw $e;
            }

            return $session->refresh();
        });
    }

    public function deleteSession(StrengthSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = $this->lock($session);
            if ($session->photos()->exists()) {
                throw StrengthError::conflict('has_photos', 'A session with photos cannot be deleted while it has them.');
            }
            $session->delete();
        });
    }

    /* ---- exercises (lines) ---------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: StrengthSessionExercise, 1: bool}
     */
    public function addExercise(StrengthSession $session, array $input): array
    {
        $rules = self::exerciseRules();
        foreach (self::setRules('sets.*.') as $k => $r) {
            $rules[$k] = $r;
        }
        $in = StrengthError::validate($input, $rules);
        if (($in['client_id'] ?? null) !== null && ($found = $this->byClientId(StrengthSessionExercise::class, $in['client_id'])) !== null) {
            return [$found, false];
        }

        try {
            $line = DB::transaction(function () use ($session, $in): StrengthSessionExercise {
                $session = $this->lock($session);
                $this->manualOnly($session);
                $count = $session->exercises()->count();
                if ($count >= Rules::MAX_EXERCISES) {
                    throw StrengthError::field('exercise', 'too_many_exercises', 'A session holds at most '.Rules::MAX_EXERCISES.' exercises.');
                }
                $at = min((int) ($in['position'] ?? $count), $count);
                $session->exercises()->where('position', '>=', $at)->increment('position');
                $line = $this->insertExercise($session, $in, $at);
                $this->recompose($session);

                return $line;
            });
        } catch (QueryException $e) {
            if ($this->isUnique($e) && ($found = $this->byClientId(StrengthSessionExercise::class, $in['client_id'] ?? null)) !== null) {
                return [$found, false];
            }
            throw $e;
        }

        return [$line->refresh(), true];
    }

    /** @param  array<string, mixed>  $input */
    public function updateExercise(StrengthSessionExercise $line, array $input): StrengthSessionExercise
    {
        $in = StrengthError::validate($input, [
            'version' => ['nullable', 'integer'],
            'user_exercise_id' => ['nullable', 'integer', 'min:1'],
            'exercise' => ['nullable', 'string', 'max:128'],
            'name' => ['nullable', 'string', 'max:120'],
            'metric' => ['nullable', 'in:'.implode(',', SetMath::METRICS)],
            'note' => ['nullable', 'string', 'max:'.Rules::NOTE_MAX],
        ]);

        return DB::transaction(function () use ($line, $in): StrengthSessionExercise {
            $session = $this->lock($line->session()->firstOrFail());
            $this->parsedOnly($session);
            $line = StrengthSessionExercise::query()->whereKey($line->getKey())->lockForUpdate()->firstOrFail();
            $this->fresh($line, $in, fn (StrengthSessionExercise $l) => $this->exerciseShape($l));

            if (($in['user_exercise_id'] ?? null) !== null || ($in['exercise'] ?? null) !== null || ($in['name'] ?? null) !== null) {
                $movement = $this->movement($in);
                $line->user_exercise_id = $movement['user_exercise_id'];
                $line->name = $movement['name'];
                if (! array_key_exists('metric', $in)) {
                    $line->metric = $movement['metric'];
                }
            }
            if (array_key_exists('metric', $in)) {
                $line->metric = $in['metric'];
            }
            if (array_key_exists('note', $in)) {
                $line->note = self::text($in['note']);
            }
            $changed = $line->isDirty();
            if ($changed && ! $this->isManual($session)) {
                $line->basis = 'athlete';
            }
            $this->bump($line);
            if ($line->wasChanged('user_exercise_id')) {
                $line->sets()->update(['user_exercise_id' => $line->user_exercise_id]);
            }
            if ($changed) {
                $this->afterChange($session);
            }

            return $line->refresh();
        });
    }

    public function deleteExercise(StrengthSessionExercise $line): StrengthSession
    {
        return DB::transaction(function () use ($line): StrengthSession {
            $session = $this->lock($line->session()->firstOrFail());
            $this->manualOnly($session);
            $line->delete();
            $this->recompose($session);

            return $session;
        });
    }

    /**
     * POST /strength/sessions/{id}/order: the session's exercises in their new order (ids or
     * client ids, every one exactly once).
     *
     * @param  array<string, mixed>  $input
     */
    public function reorderExercises(StrengthSession $session, array $input): StrengthSession
    {
        $in = StrengthError::validate($input, ['exercises' => ['required', 'array'], 'exercises.*' => ['required']]);

        return DB::transaction(function () use ($session, $in): StrengthSession {
            $session = $this->lock($session);
            $this->manualOnly($session);
            $rows = $session->exercises()->get();
            $order = $this->permutation($rows->all(), $in['exercises'], 'exercises');
            foreach ($order as $position => $row) {
                if ((int) $row->position !== $position) {
                    $row->position = $position;
                    $row->save();
                }
            }
            $this->recompose($session);

            return $session;
        });
    }

    /* ---- sets ----------------------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: StrengthSet, 1: bool}
     */
    public function addSet(StrengthSessionExercise $line, array $input): array
    {
        $in = StrengthError::validate($input, self::setRules());
        if (($in['client_id'] ?? null) !== null && ($found = $this->byClientId(StrengthSet::class, $in['client_id'])) !== null) {
            return [$found, false];
        }
        self::notEmpty($in);

        try {
            $set = DB::transaction(function () use ($line, $in): StrengthSet {
                $session = $this->lock($line->session()->firstOrFail());
                $this->parsedOnly($session);
                $count = $line->sets()->count();
                if ($count >= Rules::MAX_SETS) {
                    throw StrengthError::field('sets', 'too_many_sets', 'An exercise holds at most '.Rules::MAX_SETS.' sets.');
                }
                $at = min((int) ($in['position'] ?? $count), $count);
                $line->sets()->where('set_index', '>=', $at)->increment('set_index');
                $set = $this->insertSet($session, $line, $in, $at);
                if (! $this->isManual($session) && $line->basis?->value !== 'athlete') {
                    $line->basis = 'athlete';
                    $line->save();
                }
                $this->afterChange($session);

                return $set;
            });
        } catch (QueryException $e) {
            if ($this->isUnique($e) && ($found = $this->byClientId(StrengthSet::class, $in['client_id'] ?? null)) !== null) {
                return [$found, false];
            }
            throw $e;
        }

        return [$set->refresh(), true];
    }

    /** @param  array<string, mixed>  $input */
    public function updateSet(StrengthSet $set, array $input): StrengthSet
    {
        $rules = self::setRules();
        unset($rules['client_id'], $rules['position']);
        $in = StrengthError::validate($input, ['version' => ['nullable', 'integer']] + $rules);

        return DB::transaction(function () use ($set, $in): StrengthSet {
            $session = $this->lock($set->session()->firstOrFail());
            $this->parsedOnly($session);
            $set = StrengthSet::query()->whereKey($set->getKey())->lockForUpdate()->firstOrFail();
            $this->fresh($set, $in, fn (StrengthSet $s) => self::setShape($s));
            foreach (['reps', 'weight_kg', 'seconds', 'distance_m', 'rpe'] as $field) {
                if (array_key_exists($field, $in)) {
                    $set->{$field} = $in[$field];
                }
            }
            if (array_key_exists('per_side', $in)) {
                $set->per_side = (bool) $in['per_side'];
            }
            if (array_key_exists('kind', $in)) {
                $set->kind = $in['kind'] ?? 'normal';
            }
            self::notEmpty($set->only(['reps', 'weight_kg', 'seconds', 'distance_m']));
            $changed = $set->isDirty();
            $this->bump($set);
            if ($changed) {
                if (! $this->isManual($session)) {
                    StrengthSessionExercise::query()->whereKey($set->strength_session_exercise_id)->update(['basis' => 'athlete']);
                }
                $this->afterChange($session);
            }

            return $set->refresh();
        });
    }

    public function deleteSet(StrengthSet $set): StrengthSession
    {
        return DB::transaction(function () use ($set): StrengthSession {
            $session = $this->lock($set->session()->firstOrFail());
            $this->parsedOnly($session);
            $lineId = $set->strength_session_exercise_id;
            $set->delete();
            if (! $this->isManual($session)) {
                StrengthSessionExercise::query()->whereKey($lineId)->update(['basis' => 'athlete']);
            }
            $this->afterChange($session);

            return $session;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function reorderSets(StrengthSessionExercise $line, array $input): StrengthSession
    {
        $in = StrengthError::validate($input, ['sets' => ['required', 'array'], 'sets.*' => ['required']]);

        return DB::transaction(function () use ($line, $in): StrengthSession {
            $session = $this->lock($line->session()->firstOrFail());
            $this->parsedOnly($session);
            $order = $this->permutation($line->sets()->get()->all(), $in['sets'], 'sets');
            foreach ($order as $index => $row) {
                if ((int) $row->set_index !== $index) {
                    $row->set_index = $index;
                    $row->save();
                }
            }
            $this->afterChange($session);

            return $session;
        });
    }

    /* ---- processing a typed sentence ----------------------------------------------------- */

    /** At most this many lines of a sentence are answered. */
    public const MAX_LINES = 60;

    /**
     * The lines of a sentence a parse answers: split on line breaks, trimmed, empty ones dropped.
     *
     * @return list<string>
     */
    public static function sentenceLines(string $sentence): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $sentence) ?: []), fn ($l) => $l !== ''));

        return array_slice($lines, 0, self::MAX_LINES);
    }

    /**
     * Answer the lines of a typed sentence (`pending` or `needs_input`): the AI's "Obradi"
     * (parse_strength_session). One call, one
     * transaction: the exercise book learns first (aliases, then the movements the items name),
     * so a word taught here already resolves the items of this call.
     *
     * Input: `items[] {line (verbatim, one of the sentence's lines), user_exercise_id | exercise
     * (catalogue id) | name (English; a movement nothing knows becomes one of the user's own),
     * metric (the line's own: a banded or bodyweight line is reps), basis text|photo|estimate,
     * note, sets[] {reps, weight_kg (null = bodyweight or band, never 0), seconds, distance_m,
     * per_side ("2 x" on a one-leg movement: one set, reps per side, weight the total), kind,
     * rpe}}`, `context[]` (header lines applied to the lines below them), `aliases[] {exercise |
     * user_exercise_id, alias}`, `question`.
     *
     * Merges by line: a line sent again replaces what answered it before; a line not sent keeps
     * its answer. The session is `parsed` only when every line is answered (an exercise or
     * context) and at least one exercise exists; otherwise `needs_input` with the question, or
     * still `pending`. Never `athlete` as a basis or a book source (that rank is the user's).
     *
     * @param  array<string, mixed>  $input
     * @return array{session: StrengthSession, learned: array<string, mixed>}
     */
    public function applyParse(StrengthSession $session, array $input, string $parsedBy = 'ai'): array
    {
        $rules = [
            'items' => ['nullable', 'array', 'max:'.Rules::MAX_EXERCISES],
            'items.*.line' => ['required', 'string', 'max:'.Rules::SENTENCE_MAX],
            'items.*.basis' => ['required', 'in:text,photo,estimate'],
            'items.*.sets' => ['required', 'array', 'min:1', 'max:'.Rules::MAX_SETS],
            'context' => ['nullable', 'array', 'max:'.self::MAX_LINES],
            'context.*' => ['required', 'string', 'max:'.Rules::SENTENCE_MAX],
            'aliases' => ['nullable', 'array', 'max:30'],
            'aliases.*.alias' => ['required', 'string', 'max:80'],
            'aliases.*.exercise' => ['nullable', 'string', 'max:128'],
            'aliases.*.user_exercise_id' => ['nullable', 'integer', 'min:1'],
            'question' => ['nullable', 'string', 'max:500'],
        ];
        foreach (self::exerciseRules('items.*.') as $k => $r) {
            if ($k !== 'items.*.sets' && $k !== 'items.*.client_id' && $k !== 'items.*.position') {
                $rules[$k] = $r;
            }
        }
        $rules['items.*.metric'] = ['required', 'in:'.implode(',', SetMath::METRICS)];
        foreach (self::setRules('items.*.sets.*.') as $k => $r) {
            if (! str_ends_with($k, 'client_id') && ! str_ends_with($k, 'position')) {
                $rules[$k] = $r;
            }
        }
        $in = StrengthError::validate($input, $rules);
        $items = array_values($in['items'] ?? []);
        $context = array_values(array_map(fn ($c) => trim((string) $c), $in['context'] ?? []));
        $question = trim((string) ($in['question'] ?? ''));
        if ($items === [] && $context === [] && $question === '') {
            throw StrengthError::field('items', 'required', 'Send items, context lines, or a question.');
        }

        return DB::transaction(function () use ($session, $items, $context, $question, $in, $parsedBy): array {
            $session = $this->lock($session);
            if ($this->isManual($session)) {
                throw StrengthError::conflict('not_manual', 'A session logged set by set has no sentence to parse.');
            }
            if (! in_array($session->status, [ParseStatus::Pending, ParseStatus::NeedsInput], true)) {
                throw StrengthError::conflict('already_parsed', 'This session is parsed already; its sets are corrected one by one.');
            }
            $lines = self::sentenceLines((string) $session->sentence);
            $index = array_flip($lines);
            foreach ($items as $i => $item) {
                if (! isset($index[trim((string) $item['line'])])) {
                    throw StrengthError::field("items.{$i}.line", 'line_not_in_sentence', 'An item answers one line of the sentence, copied verbatim.', ['lines' => $lines]);
                }
                foreach (array_values($item['sets']) as $j => $set) {
                    self::notEmpty($set, "items.{$i}.sets.{$j}");
                }
            }
            foreach ($context as $i => $line) {
                if (! isset($index[$line])) {
                    throw StrengthError::field("context.{$i}", 'line_not_in_sentence', 'A context line is one line of the sentence, copied verbatim.', ['lines' => $lines]);
                }
            }

            $learned = ['exercises_created' => [], 'aliases' => [], 'refused' => []];

            // 1. the book learns first: aliases (a catalogue movement gets its book entry)
            foreach (array_values($in['aliases'] ?? []) as $i => $alias) {
                try {
                    $m = $this->movements()->forWrite(array_intersect_key($alias, ['user_exercise_id' => 1, 'exercise' => 1]) + ['name' => null], false);
                    $this->learnedBook($m, $learned);
                    $entry = UserExercise::query()->findOrFail($m['user_exercise_id']);
                    $words = [...($entry->aliases ?? []), trim((string) $alias['alias'])];
                    (new LibraryWriter($this->user))->updateEntry($entry, ['aliases' => $words]);
                    $learned['aliases'][] = ['user_exercise_id' => $m['user_exercise_id'], 'alias' => trim((string) $alias['alias'])];
                    $this->movements = null; // the index re-reads the book with the new word
                } catch (StrengthError $e) {
                    $codes = $e->extra['errors'] ?? [];
                    $code = is_array($codes) && $codes !== [] ? (string) (array_values($codes)[0][0] ?? $e->errorCode) : $e->errorCode;
                    $learned['refused'][] = ['field' => "aliases.{$i}", 'alias' => $alias['alias'], 'code' => $code, 'message' => $e->getMessage()];
                }
            }

            // 2. the items, merged by line: a line sent again is answered anew
            $sent = array_values(array_unique(array_map(fn ($it) => trim((string) $it['line']), $items)));
            if ($sent !== []) {
                $old = $session->exercises()->whereIn('line', $sent)->get();
                foreach ($old as $line) {
                    $line->sets()->delete();
                    $line->delete();
                }
            }
            $perLine = [];
            foreach ($items as $i => $item) {
                $text = trim((string) $item['line']);
                $movement = $this->movements()->forWrite($item);
                $this->learnedBook($movement, $learned);
                $n = $perLine[$text] = ($perLine[$text] ?? -1) + 1;
                /** @var StrengthSessionExercise $row */
                $row = $session->exercises()->create([
                    'user_exercise_id' => $movement['user_exercise_id'],
                    'position' => $index[$text] * 20 + $n,
                    'line' => $text,
                    'name' => $movement['name'],
                    'metric' => $item['metric'],
                    'basis' => $item['basis'],
                    'note' => self::text($item['note'] ?? null),
                    'version' => 1,
                ]);
                foreach (array_values($item['sets']) as $j => $set) {
                    $this->insertSet($session, $row, $set, $j);
                }
            }
            // exercises in the order of their lines in the sentence (then as written)
            $ordered = $session->exercises()->orderBy('id')->get()
                ->sortBy(fn (StrengthSessionExercise $e) => [$index[trim((string) $e->line)] ?? self::MAX_LINES, $e->getKey()])->values();
            foreach ($ordered as $position => $row) {
                if ((int) $row->position !== $position) {
                    $row->position = $position;
                    $row->save();
                }
            }
            $this->renumber($session);

            // 3. settle: parsed only when every line is answered (an exercise, or context)
            $answered = $session->exercises()->pluck('line')->map(fn ($l) => trim((string) $l))->flip();
            $contextLines = array_unique([...$context, ...array_map(fn ($c) => trim((string) $c), (array) ($session->context ?? []))]);
            $keptContext = array_values(array_filter($lines, fn ($l) => in_array($l, $contextLines, true) && ! $answered->has($l)));
            $complete = $answered->isNotEmpty() && collect($lines)->every(fn ($l) => $answered->has($l) || in_array($l, $keptContext, true));
            $session->context = $keptContext === [] ? null : $keptContext;
            $session->unresolved = null;
            if ($complete) {
                $session->fill(['status' => ParseStatus::Parsed->value, 'parsed_at' => now(), 'parsed_by' => $parsedBy, 'question' => null]);
            } elseif ($question !== '') {
                $session->fill(['status' => ParseStatus::NeedsInput->value, 'question' => $question, 'parsed_at' => null, 'parsed_by' => null]);
            } else {
                $session->fill(['status' => ParseStatus::Pending->value, 'question' => null, 'parsed_at' => null, 'parsed_by' => null]);
            }
            $session->save();
            $learned['open_lines'] = array_values(array_filter($lines, fn ($l) => ! $answered->has($l) && ! in_array($l, $keptContext, true)));

            return ['session' => $session->refresh(), 'learned' => $learned];
        });
    }

    /**
     * A book entry the parse made is the AI's reading, not the user's word: its source is `text`.
     *
     * @param  array{user_exercise_id: int, name: string, metric: string, created: bool}  $m
     * @param  array<string, mixed>  $learned
     */
    private function learnedBook(array $m, array &$learned): void
    {
        if ($m['created']) {
            UserExercise::query()->whereKey($m['user_exercise_id'])->update(['source' => 'text']);
            $learned['exercises_created'][] = ['user_exercise_id' => $m['user_exercise_id'], 'name' => $m['name']];
        }
    }

    /* ---- internals ------------------------------------------------------------------------ */

    /** @param  array<string, mixed>  $in */
    private function insertExercise(StrengthSession $session, array $in, int $position): StrengthSessionExercise
    {
        if (($in['client_id'] ?? null) !== null && $this->byClientId(StrengthSessionExercise::class, $in['client_id']) !== null) {
            throw StrengthError::field('client_id', 'duplicate', 'That client_id names another exercise already.');
        }
        $movement = $this->movement($in);
        /** @var StrengthSessionExercise $line */
        $line = $session->exercises()->create([
            'client_id' => $in['client_id'] ?? null,
            'user_exercise_id' => $movement['user_exercise_id'],
            'position' => $position,
            'line' => '',
            'name' => $movement['name'],
            'metric' => $in['metric'] ?? $movement['metric'],
            'basis' => 'athlete',
            'note' => self::text($in['note'] ?? null),
            'version' => 1,
        ]);
        foreach (array_values($in['sets'] ?? []) as $i => $set) {
            self::notEmpty($set, "sets.{$i}");
            $this->insertSet($session, $line, $set, $i);
        }

        return $line;
    }

    /** @param  array<string, mixed>  $in */
    private function insertSet(StrengthSession $session, StrengthSessionExercise $line, array $in, int $index): StrengthSet
    {
        if (($in['client_id'] ?? null) !== null && $this->byClientId(StrengthSet::class, $in['client_id']) !== null) {
            throw StrengthError::field('client_id', 'duplicate', 'That client_id names another set already.');
        }

        /** @var StrengthSet $set */
        $set = $line->sets()->create([
            'client_id' => $in['client_id'] ?? null,
            'strength_session_id' => $session->getKey(),
            'user_exercise_id' => $line->user_exercise_id,
            'position' => 0,
            'set_index' => $index,
            'kind' => $in['kind'] ?? 'normal',
            'reps' => $in['reps'] ?? null,
            'weight_kg' => $in['weight_kg'] ?? null,
            'seconds' => $in['seconds'] ?? null,
            'distance_m' => $in['distance_m'] ?? null,
            'per_side' => (bool) ($in['per_side'] ?? false),
            'rpe' => $in['rpe'] ?? null,
            'version' => 1,
        ]);

        return $set;
    }

    /**
     * The book entry a line names (Movements::forWrite).
     *
     * @param  array<string, mixed>  $in
     * @return array{user_exercise_id: int, name: string, metric: string, created: bool}
     */
    private function movement(array $in): array
    {
        return $this->movements()->forWrite($in);
    }

    /** After a change of exercises or sets: recompose a manual session, mark a corrected one. */
    private function afterChange(StrengthSession $session): void
    {
        if ($this->isManual($session)) {
            $this->recompose($session);

            return;
        }
        $this->renumber($session);
        if (! $session->corrected_by_athlete) {
            $session->corrected_by_athlete = true;
            $session->save();
        }
    }

    /** Positions in order and, for a manual session, the lines and the sentence from the sets. */
    private function recompose(StrengthSession $session): void
    {
        $lines = $this->renumber($session);
        if (! $this->isManual($session)) {
            return;
        }
        $parts = [];
        foreach ($lines as $line) {
            $sets = $line->sets->map(fn (StrengthSet $s) => self::setShape($s))->all();
            $text = Sentence::line((string) $line->name, $line->note, $sets, $this->locale());
            if ($line->line !== $text) {
                $line->line = $text;
                $line->save();
            }
            $parts[] = $text;
        }
        $sentence = implode("\n", $parts);
        if ($session->sentence !== $sentence) {
            $session->sentence = $sentence;
            $session->save();
        }
    }

    /**
     * Exercise positions 0..n-1, set indexes 0..k-1 per exercise and set positions in session
     * order (server-made: no version is raised).
     *
     * @return list<StrengthSessionExercise> the lines, sets loaded, in order
     */
    private function renumber(StrengthSession $session): array
    {
        $lines = $session->exercises()->orderBy('position')->orderBy('id')
            ->with(['sets' => fn ($q) => $q->orderBy('set_index')->orderBy('id')])->get()->all();
        $position = 0;
        foreach ($lines as $i => $line) {
            if ((int) $line->position !== $i) {
                $line->position = $i;
                $line->save();
            }
            foreach ($line->sets as $j => $set) {
                if ((int) $set->set_index !== $j || (int) $set->position !== $position) {
                    $set->set_index = $j;
                    $set->position = $position;
                    $set->save();
                }
                $position++;
            }
        }

        return $lines;
    }

    private function isManual(StrengthSession $session): bool
    {
        return $session->source === EntrySource::Manual;
    }

    private function parsedOnly(StrengthSession $session): void
    {
        if ($session->status !== ParseStatus::Parsed) {
            throw StrengthError::conflict('not_parsed', 'A sentence waiting to be processed has no sets to edit yet.');
        }
    }

    private function manualOnly(StrengthSession $session): void
    {
        $this->parsedOnly($session);
        if (! $this->isManual($session)) {
            throw StrengthError::conflict('not_manual', 'Exercises are added or removed only in a manual session; a parsed sentence takes set corrections.');
        }
    }

    private function lock(StrengthSession $session): StrengthSession
    {
        return StrengthSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * 409 when the input names a version older than the row's.
     *
     * @param  array<string, mixed>  $in
     */
    private function fresh(Model $row, array $in, callable $shape): void
    {
        $sent = $in['version'] ?? null;
        $current = (int) ($row->getAttribute('version') ?? 1);
        if ($sent !== null && (int) $sent !== $current) {
            throw StrengthError::conflict('stale', 'This row changed since that version was read.', [
                'version' => $current,
                'current' => $shape($row),
            ]);
        }
    }

    /** Save a row and raise its version when a field changed. */
    private function bump(Model $row): void
    {
        if ($row->isDirty()) {
            $row->setAttribute('version', (int) ($row->getAttribute('version') ?? 1) + 1);
            $row->save();
        }
    }

    private function gymActivity(int $id): Activity
    {
        /** @var Activity|null $activity */
        $activity = Activity::query()->find($id);
        if ($activity === null) {
            throw StrengthError::field('activity_id', 'not_found', 'No such activity.');
        }
        if (! in_array($activity->sport_type, Activity::GYM, true)) {
            throw StrengthError::field('activity_id', 'activity_not_gym', 'Only a gym activity carries sets.');
        }
        $taken = StrengthSession::query()->where('activity_id', $id)->first();
        if ($taken !== null) {
            throw $this->taken($activity, $taken);
        }

        return $activity;
    }

    private function taken(Activity $activity, ?StrengthSession $by = null): StrengthError
    {
        $by ??= StrengthSession::query()->where('activity_id', $activity->getKey())->first();

        return StrengthError::conflict('activity_taken', 'That activity has its session already: one activity is one session.', [
            'activity_id' => (int) $activity->getKey(),
            'session_id' => $by?->getKey(),
        ]);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function byClientId(string $class, ?string $clientId): ?Model
    {
        return $clientId === null ? null : $class::query()->where('client_id', $clientId)->first();
    }

    private function isUnique(QueryException $e): bool
    {
        return (string) $e->getCode() === '23505';
    }

    /**
     * @param  list<Model>  $rows
     * @param  list<mixed>  $refs
     * @return list<Model>
     */
    private function permutation(array $rows, array $refs, string $field): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            $byKey['id:'.$row->getKey()] = $row;
            if ($row->getAttribute('client_id') !== null) {
                $byKey['c:'.$row->getAttribute('client_id')] = $row;
            }
        }
        $order = [];
        $seen = [];
        foreach ($refs as $ref) {
            $row = is_int($ref) || ctype_digit((string) $ref) ? ($byKey['id:'.$ref] ?? null) : ($byKey['c:'.$ref] ?? null);
            if ($row === null || isset($seen[$row->getKey()])) {
                throw StrengthError::field($field, 'order_mismatch', 'The order must name every row exactly once.');
            }
            $seen[$row->getKey()] = true;
            $order[] = $row;
        }
        if (count($order) !== count($rows)) {
            throw StrengthError::field($field, 'order_mismatch', 'The order must name every row exactly once.');
        }

        return $order;
    }

    /** @param  array<string, mixed>  $set */
    private static function notEmpty(array $set, string $field = 'reps'): void
    {
        foreach (['reps', 'weight_kg', 'seconds', 'distance_m'] as $k) {
            if (($set[$k] ?? null) !== null) {
                return;
            }
        }
        throw StrengthError::field($field, 'set_empty', 'A set needs reps, a weight, a time or a distance.');
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /* ---- shapes used in a 409 ------------------------------------------------------------- */

    /** @return array<string, mixed> */
    public static function setShape(StrengthSet $s): array
    {
        return [
            'id' => (int) $s->getKey(),
            'client_id' => $s->client_id,
            'version' => (int) ($s->version ?? 1),
            'set_index' => (int) $s->set_index,
            'kind' => $s->kind?->value ?? 'normal',
            'reps' => $s->reps,
            'weight_kg' => $s->weight_kg,
            'seconds' => $s->seconds,
            'distance_m' => $s->distance_m,
            'per_side' => (bool) $s->per_side,
            'rpe' => $s->rpe,
        ];
    }

    /** @return array<string, mixed> */
    private function exerciseShape(StrengthSessionExercise $l): array
    {
        return [
            'id' => (int) $l->getKey(),
            'client_id' => $l->client_id,
            'version' => (int) ($l->version ?? 1),
            'user_exercise_id' => $l->user_exercise_id,
            'name' => $l->name,
            'metric' => $l->metric?->value,
            'note' => $l->note,
        ];
    }

    /** @return array<string, mixed> */
    private static function sessionVersion(StrengthSession $s): array
    {
        return [
            'id' => (int) $s->getKey(),
            'client_id' => $s->client_id,
            'version' => (int) ($s->version ?? 1),
            'local_date' => $s->local_date?->format('Y-m-d'),
            'time' => $s->time === null ? null : substr((string) $s->time, 0, 5),
            'note' => $s->note,
            'activity_id' => $s->activity_id,
            'sentence' => $s->sentence,
            'status' => $s->status->value,
        ];
    }
}
