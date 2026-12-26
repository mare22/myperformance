<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Domain\Ai\Runs\RunViews;
use App\Domain\Strength\SessionWriter;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use App\Models\Enums\AiJobKind;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\EntrySource;
use App\Models\Enums\ParseStatus;
use App\Models\Meal;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The "Process" button: the AI turns one waiting meal sentence into costed items, or one waiting
 * gym sentence into sets, without leaving the app.
 *
 * - One run per item, through the same writers and rules as the manual flows (the MCP tools
 *   cost_meal and parse_strength_session); the run's token reaches that one item only.
 * - One processing run at a time per user: the rest wait in a small queue (ai.limits.processing_queue),
 *   oldest first; each run that ends starts the next (next()).
 * - Idempotent per item: while a run of an item is queued or running, asking again returns that
 *   run (a partial unique key on ai_jobs holds it even for two devices at once).
 * - An item ends parsed, needs_input (the question only the athlete can answer) or failed (with
 *   the reason). Answering the question stores the answer on the new run (ai_jobs.input) and
 *   processes the item again with it; the item's own sentence is never edited.
 */
final class Processing
{
    /** ai_jobs.kind of a processing run. */
    public const KINDS = [AiJobKind::MealParse->value, AiJobKind::StrengthParse->value];

    /** pg_advisory_xact_lock class: "one processing run at a time" per user. */
    public const LOCK_CLASS = 7_201;

    public const MAX_ANSWER = 500;

    /**
     * Why an item of this user's cannot be processed (a code), or null when it can.
     */
    public static function notProcessable(?Model $item): ?string
    {
        if ($item instanceof Meal) {
            return in_array($item->status, [ParseStatus::Pending, ParseStatus::NeedsInput], true) ? null : 'already_costed';
        }
        if ($item instanceof StrengthSession) {
            if ($item->source === EntrySource::Manual) {
                return 'not_manual';
            }
            if (trim((string) $item->sentence) === '') {
                return 'no_sentence';
            }

            return in_array($item->status, [ParseStatus::Pending, ParseStatus::NeedsInput], true) ? null : 'already_parsed';
        }

        return 'subject_gone';
    }

    /**
     * Process one item (POST /api/v1/ai/processing/meals/{meal}, .../strength/{session}).
     *
     * @return array{0: AiJob, 1: bool} the run, and whether it was there already
     */
    public static function enqueue(User $user, Meal|StrengthSession $item, ?string $answer = null): array
    {
        $answer = $answer === null ? null : trim($answer);
        if ($answer === '') {
            $answer = null;
        }
        if ($answer !== null && mb_strlen($answer) > self::MAX_ANSWER) {
            throw AiError::field('answer', 'too_big', 'An answer is at most '.self::MAX_ANSWER.' characters.');
        }
        $active = self::activeFor($item);
        if ($active !== null) {
            if ($answer !== null) {
                throw AiError::conflict('run_in_progress', 'This item is being processed right now; answer once the run ends.', ['run' => RunViews::run($active)]);
            }

            return [$active, true];
        }
        $why = self::notProcessable($item);
        if ($why !== null) {
            throw AiError::conflict('not_processable', 'This item cannot be processed: '.$why.'.', ['reason' => $why]);
        }
        if ($answer !== null && $item->status !== ParseStatus::NeedsInput) {
            throw AiError::conflict('no_question', 'There is no open question on this item to answer.');
        }
        if (self::waiting() >= (int) config('ai.limits.processing_queue', 40)) {
            throw AiError::throttled('queue_full', 'Too many items are waiting to be processed; try again when some are done.', 60);
        }
        Access::assertCanStart($user, Access::PROCESSING);

        $job = self::create($user, $item, $answer === null ? null : ['question' => $item->question, 'answer' => $answer]);
        if ($job === null) {
            // a second device asked at the same instant: that run is the run
            $existing = self::activeFor($item);
            if ($existing !== null) {
                return [$existing, true];
            }
            throw AiError::conflict('run_in_progress', 'This item is being processed right now.');
        }
        DB::afterCommit(fn () => self::next($user));

        return [$job, false];
    }

    /**
     * "Process all": every waiting meal and gym sentence of one day, or of all days. Items with a
     * run already queued or running are left as they are; items waiting for an answer are not
     * asked again (they need the athlete first).
     *
     * @param  array<string, mixed>  $body  {date?: Y-m-d, kinds?: [meals, strength]}
     * @return array{runs: list<AiJob>, existing: list<AiJob>, skipped: list<array<string, mixed>>}
     */
    public static function enqueueAll(User $user, array $body): array
    {
        $data = AiError::validate($body, [
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'kinds' => ['sometimes', 'array', 'min:1'],
            'kinds.*' => ['string', 'in:meals,strength'],
        ]);
        $kinds = $data['kinds'] ?? ['meals', 'strength'];
        $date = $data['date'] ?? null;
        $items = [];
        if (in_array('meals', $kinds, true)) {
            $q = Meal::query()->where('status', ParseStatus::Pending->value);
            if ($date !== null) {
                $q->where('local_date', $date);
            }
            foreach ($q->orderBy('local_date')->orderBy('id')->limit(100)->get() as $meal) {
                $items[] = $meal;
            }
        }
        if (in_array('strength', $kinds, true)) {
            $q = StrengthSession::query()->where('status', ParseStatus::Pending->value)
                ->where('source', '<>', EntrySource::Manual->value);
            if ($date !== null) {
                $q->where('local_date', $date);
            }
            foreach ($q->orderBy('local_date')->orderBy('id')->limit(100)->get() as $session) {
                $items[] = $session;
            }
        }

        $runs = [];
        $existing = [];
        $skipped = [];
        $new = [];
        foreach ($items as $item) {
            $active = self::activeFor($item);
            if ($active !== null) {
                $existing[] = $active;

                continue;
            }
            $why = self::notProcessable($item);
            if ($why !== null) {
                $skipped[] = ['type' => self::typeOf($item), 'id' => (int) $item->getKey(), 'reason' => $why];

                continue;
            }
            $new[] = $item;
        }
        if ($new !== []) {
            $room = (int) config('ai.limits.processing_queue', 40) - self::waiting();
            if ($room <= 0) {
                throw AiError::throttled('queue_full', 'Too many items are waiting to be processed; try again when some are done.', 60);
            }
            foreach (array_slice($new, $room) as $item) {
                $skipped[] = ['type' => self::typeOf($item), 'id' => (int) $item->getKey(), 'reason' => 'queue_full'];
            }
            $new = array_slice($new, 0, $room);
            Access::assertCanStart($user, Access::PROCESSING, count($new));
            foreach ($new as $item) {
                $job = self::create($user, $item, null);
                if ($job !== null) {
                    $runs[] = $job;
                } elseif (($other = self::activeFor($item)) !== null) {
                    $existing[] = $other;
                }
            }
            DB::afterCommit(fn () => self::next($user));
        }

        return ['runs' => $runs, 'existing' => $existing, 'skipped' => $skipped];
    }

    /**
     * Start the user's next waiting processing run, unless one is running. Called when one is
     * queued, when one ends, and by mp:ai-sweep (a lost hand-over heals itself).
     */
    public static function next(User|int $user): void
    {
        $next = UserScope::actingAs($user, function (): ?int {
            if (AiJob::query()->whereIn('kind', self::KINDS)->where('status', AiJobStatus::Running->value)->exists()) {
                return null;
            }
            $id = AiJob::query()->whereIn('kind', self::KINDS)->where('status', AiJobStatus::Queued->value)
                ->orderBy('id')->value('id');

            return $id === null ? null : (int) $id;
        });
        if ($next !== null) {
            StartAgentRunJob::dispatch($next)->afterCommit();
        }
    }

    /** The run of an item that is queued or running now, if any. */
    public static function activeFor(Model $item): ?AiJob
    {
        /** @var AiJob|null */
        return AiJob::query()->where('subject_type', $item->getMorphClass())->where('subject_id', $item->getKey())
            ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->first();
    }

    /**
     * What the run made of its item, once it ended: parsed (a question may ride along on a costed
     * meal), needs_input with the question, or failed with the reason.
     *
     * @return array{outcome: string, question: string|null, reason: string|null}
     */
    public static function outcome(AiJob $job, ?string $errorKind): array
    {
        $item = $job->subject;
        if ($item === null) {
            return ['outcome' => 'failed', 'question' => null, 'reason' => 'subject_gone'];
        }
        if ($item instanceof StrengthSession && $item->parsed_by === SessionWriter::BY_HAND) {
            // the athlete wrote the sets while the run waited or worked: they are not its answer,
            // and there is no failure to report either
            return ['outcome' => 'failed', 'question' => null, 'reason' => 'cancelled'];
        }
        $question = trim((string) $item->getAttribute('question')) ?: null;
        $status = $item->getAttribute('status');
        // a run that never started, or an item untouched since it did: this run wrote nothing,
        // whatever the item says now
        $touched = $job->started_at !== null && ($item->updated_at === null || $item->updated_at->gte($job->started_at));
        if (! $touched) {
            return ['outcome' => 'failed', 'question' => null, 'reason' => $errorKind ?? 'not_written'];
        }
        if ($status === ParseStatus::Parsed) {
            return ['outcome' => 'parsed', 'question' => $question, 'reason' => null];
        }
        // a question the run stored stands even when the run failed afterwards
        if ($status === ParseStatus::NeedsInput) {
            return ['outcome' => 'needs_input', 'question' => $question, 'reason' => null];
        }

        return ['outcome' => 'failed', 'question' => null, 'reason' => $errorKind ?? 'not_written'];
    }

    public static function typeOf(Model $item): string
    {
        return $item instanceof Meal ? 'meal' : 'strength_session';
    }

    /** How many processing runs of the user are waiting or running. */
    private static function waiting(): int
    {
        return AiJob::query()->whereIn('kind', self::KINDS)
            ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->count();
    }

    /** @param  array<string, mixed>|null  $input */
    private static function create(User $user, Meal|StrengthSession $item, ?array $input): ?AiJob
    {
        $s = Settings::of($user);
        try {
            return DB::transaction(function () use ($item, $input, $s): AiJob {
                $job = new AiJob([
                    'kind' => $item instanceof Meal ? AiJobKind::MealParse->value : AiJobKind::StrengthParse->value,
                    'status' => AiJobStatus::Queued->value,
                    'input' => $input,
                    'provider' => $s->provider?->value,
                    'model' => (string) $s->model,
                    'effort' => (string) $s->effort,
                ]);
                $job->subject()->associate($item);
                $job->save();

                return $job;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                return null;
            }
            throw $e;
        }
    }
}
