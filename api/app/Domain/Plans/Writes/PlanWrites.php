<?php

declare(strict_types=1);

namespace App\Domain\Plans\Writes;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Activity;
use App\Models\Enums\SkipReason;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\TrainingPlan;
use App\Support\RowVersion;
use Illuminate\Support\Facades\DB;

/**
 * The plan's hand edits: move a session to another day, skip it with
 * a reason (and undo that), edit the dose and words of a session still ahead, link it to an
 * activity explicitly (or unlink). The AI only proposes; an accepted proposal
 * (App\Domain\Ai\ProposalDecisions) goes through apply(), add() and remove() here, under the
 * same rules: adding a session or removing one is only done that way.
 *
 * Rules:
 * - A day that is over is never rewritten: moving, re-dosing or removing needs the session's day
 *   to be today or later, and a move needs a target day that is today or later and inside a week
 *   of the plan (`day_is_over`, `no_week`). A skip, its undo, a link and the athlete's own note
 *   are allowed on any day (a missed session marked "illness" is still the truth told later).
 * - A skip is for a training session (`rest_session` on prescribed rest).
 * - "Moved" is measured from the date first planned: the first hand move keeps it in
 *   planned_date; moving back clears it.
 * - Edits merge field by field (a key present is written, null clears, absent is left alone);
 *   `version` older than the row's is a 409 `stale` with the row as it is now. Every hand change
 *   stamps edited_at.
 */
final class PlanWrites
{
    /** What a PATCH may set, and the rules each field is read with. */
    private const RULES = [
        'version' => ['nullable', 'integer', 'min:1'],
        'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        'sport_type' => ['sometimes', 'required', 'string', 'max:48', 'regex:/^[A-Za-z]+$/'],
        'dose' => ['sometimes', 'nullable', 'string', 'max:32'],
        'load_planned' => ['sometimes', 'nullable', 'numeric', 'between:0,2000'],
        'title' => ['sometimes', 'nullable', 'string', 'max:255'],
        'prescription_md' => ['sometimes', 'nullable', 'string', 'max:5000'],
        'is_key' => ['sometimes', 'boolean'],
        'start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
        'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        'skip_reason' => ['sometimes', 'nullable', 'string'],
        'skip_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        'activity_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
    ];

    /** Fields that rewrite what the plan asks: only on a day that is not over. */
    private const PRESCRIPTION = ['date', 'sport_type', 'dose', 'load_planned', 'title', 'prescription_md', 'is_key', 'start_time'];

    /**
     * PATCH /api/v1/plan/sessions/{session}
     *
     * @param  array<string, mixed>  $body
     */
    public static function update(Context $ctx, PlanSession $session, array $body): WriteResult
    {
        $fields = self::validated($body);

        return DB::transaction(function () use ($ctx, $session, $body, $fields): WriteResult {
            /** @var PlanSession $row */
            $row = PlanSession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
            RowVersion::check($row, $body, fn () => self::rowView($row));
            self::apply($ctx, $row, $fields);

            return new WriteResult(200, self::answer($ctx, $row));
        });
    }

    // ------------------------------------------------------------------ the core (also for proposals)

    /**
     * Read a body's edit fields with the rules (codes, never prose): only the keys present.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function validated(array $body): array
    {
        $body = Input::decimals($body, ['load_planned']);
        $data = Input::validate($body, self::RULES);
        if (array_key_exists('skip_reason', $data) && $data['skip_reason'] !== null
            && ! in_array($data['skip_reason'], SkipReason::values(), true)) {
            Input::fail('skip_reason', 'in');
        }
        if (array_key_exists('dose', $data) && $data['dose'] !== null) {
            [, $problem] = TrainingPlanFile::parseDose((string) $data['dose']);
            if ($problem !== null) {
                Input::fail('dose', 'dose_format');
            }
        }
        unset($data['version']);

        return $data;
    }

    /**
     * Apply validated fields to a session under the rules above; true when something changed.
     *
     * @param  array<string, mixed>  $f
     */
    public static function apply(Context $ctx, PlanSession $s, array $f): bool
    {
        $date = $s->local_date->format('Y-m-d');
        $touches = array_intersect(array_keys($f), self::PRESCRIPTION);
        // a day that is over is never rewritten (a move to the same day is no move)
        if ($touches !== [] && $date < $ctx->today) {
            $changes = array_filter($touches, fn ($k) => ! ($k === 'date' && $f['date'] === $date));
            if ($changes !== []) {
                Input::fail(array_values($changes)[0], 'day_is_over');
            }
        }

        if (array_key_exists('date', $f) && $f['date'] !== $date) {
            $target = (string) $f['date'];
            if ($target < $ctx->today) {
                Input::fail('date', 'day_is_over');
            }
            $week = PlanWeek::query()->where('training_plan_id', $s->training_plan_id)
                ->where('start_date', '<=', $target)->where('end_date', '>=', $target)->first();
            if ($week === null) {
                Input::fail('date', 'no_week');
            }
            $shift = Dates::diff($date, $target);
            $first = $s->planned_date?->format('Y-m-d') ?? $date;
            $s->planned_date = $first === $target ? null : $first;
            if ($s->end_date !== null) {
                $s->end_date = Dates::shift($s->end_date->format('Y-m-d'), $shift);
            }
            $s->plan_week_id = $week->getKey();
            $s->seq = self::nextSeq((int) $week->getKey(), $target, (int) $s->getKey());
            $s->local_date = $target;
        }
        if (array_key_exists('sport_type', $f)) {
            $s->sport_type = (string) $f['sport_type'];
            $s->is_rest = in_array(strtolower((string) $f['sport_type']), ['rest', 'odmor'], true);
            if ($s->is_rest) {
                $s->sport_type = PlanSession::REST;
            }
        }
        foreach (['title', 'prescription_md', 'note'] as $text) {
            if (array_key_exists($text, $f)) {
                $value = $f[$text] === null ? null : trim((string) $f[$text]);
                $s->setAttribute($text, $value === '' ? null : $value);
            }
        }
        if (array_key_exists('is_key', $f)) {
            $s->is_key = (bool) $f['is_key'];
        }
        if (array_key_exists('start_time', $f)) {
            $s->start_time = $f['start_time'];
        }
        if (array_key_exists('load_planned', $f)) {
            // null is "not costed" (a dash), never 0
            $s->load_planned = $f['load_planned'] === null ? null : round((float) $f['load_planned'], 1);
            $s->load_estimated = false;
        }
        if (array_key_exists('dose', $f)) {
            [$dose] = TrainingPlanFile::parseDose((string) ($f['dose'] ?? ''));
            $s->fill($dose);
        }
        if (array_key_exists('skip_reason', $f)) {
            if ($f['skip_reason'] !== null && $s->is_rest) {
                Input::fail('skip_reason', 'rest_session');
            }
            $s->skip_reason = $f['skip_reason'];
            if ($f['skip_reason'] === null) {
                $s->skip_note = null;
            }
        }
        if (array_key_exists('skip_note', $f)) {
            if ($f['skip_note'] !== null && $s->skip_reason === null) {
                Input::fail('skip_note', 'not_skipped');
            }
            $note = $f['skip_note'] === null ? null : trim((string) $f['skip_note']);
            $s->skip_note = $note === '' ? null : $note;
        }
        if (array_key_exists('activity_id', $f)) {
            if ($f['activity_id'] === null) {
                $s->activity_id = null;
                $s->strava_activity_id = null;
            } else {
                if ($s->is_rest) {
                    Input::fail('activity_id', 'rest_session');
                }
                $activity = Activity::query()->find((int) $f['activity_id']);
                if ($activity === null) {
                    Input::fail('activity_id', 'not_found');
                }
                $taken = PlanSession::query()->where('training_plan_id', $s->training_plan_id)
                    ->where('activity_id', $activity->getKey())->whereKeyNot($s->getKey())->exists();
                if ($taken) {
                    Input::fail('activity_id', 'linked_elsewhere');
                }
                $s->activity_id = $activity->getKey();
                $s->strava_activity_id = $activity->strava_id;
            }
        }
        if ($s->isDirty()) {
            $s->edited_at = now();
        }

        return RowVersion::save($s);
    }

    /**
     * A new session on a day of the plan that is not over.
     *
     * @param  array<string, mixed>  $f  validated fields (date and sport_type required)
     */
    public static function add(Context $ctx, TrainingPlan $plan, array $f, ?string $clientId = null): PlanSession
    {
        $date = (string) ($f['date'] ?? '');
        if ($date < $ctx->today) {
            Input::fail('date', 'day_is_over');
        }
        $week = PlanWeek::query()->where('training_plan_id', $plan->getKey())
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
        if ($week === null) {
            Input::fail('date', 'no_week');
        }
        $s = new PlanSession([
            'training_plan_id' => $plan->getKey(),
            'plan_week_id' => $week->getKey(),
            'local_date' => $date,
            'seq' => self::nextSeq((int) $week->getKey(), $date),
            'sport_type' => (string) ($f['sport_type'] ?? 'Run'),
        ]);
        $s->client_id = $clientId;
        unset($f['date']);
        // through apply(), so a new session follows the same rules as an edit
        self::apply($ctx, $s, $f + ['sport_type' => $s->sport_type]);

        return $s;
    }

    /** Remove a session that is not over. */
    public static function remove(Context $ctx, PlanSession $s): void
    {
        if ($s->local_date->format('Y-m-d') < $ctx->today) {
            Input::fail('session', 'day_is_over');
        }
        $s->delete();
    }

    // ------------------------------------------------------------------ answers

    private static function nextSeq(int $weekId, string $date, ?int $except = null): int
    {
        return (int) PlanSession::query()->where('plan_week_id', $weekId)->where('local_date', $date)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->max('seq') + 1;
    }

    /** @return array<string, mixed> */
    private static function answer(Context $ctx, PlanSession $row): array
    {
        $plan = PlanPayload::build($ctx, ['plan' => (int) $row->training_plan_id, 'date' => $row->local_date->format('Y-m-d')]);
        $view = collect($plan['week']['sessions'] ?? [])->firstWhere('id', (int) $row->getKey()) ?? self::rowView($row);

        return [
            'session' => $view,
            'plan' => $plan,
            'written' => ['id' => (int) $row->getKey(), 'client_id' => $row->client_id, 'version' => (int) ($row->version ?? 1)],
            'replayed' => false,
        ];
    }

    /**
     * The row as stored (for a 409's `current`, and when the matched view is not at hand).
     *
     * @return array<string, mixed>
     */
    public static function rowView(PlanSession $s): array
    {
        return [
            'id' => (int) $s->getKey(),
            'client_id' => $s->client_id,
            'version' => (int) ($s->version ?? 1),
            'plan_id' => (int) $s->training_plan_id,
            'date' => $s->local_date->format('Y-m-d'),
            'date_end' => $s->end_date?->format('Y-m-d'),
            'seq' => (int) $s->seq,
            'sport_type' => $s->sport_type,
            'is_rest' => (bool) $s->is_rest,
            'title' => $s->title,
            'prescription_md' => $s->prescription_md,
            'dose_text' => $s->dose_text,
            'distance_min_m' => $s->distance_min_m,
            'distance_max_m' => $s->distance_max_m,
            'duration_min_s' => $s->duration_min_s,
            'duration_max_s' => $s->duration_max_s,
            'is_ceiling' => (bool) $s->is_ceiling,
            'load_planned' => $s->load_planned,
            'is_key' => (bool) $s->is_key,
            'start_time' => $s->start_time === null ? null : substr((string) $s->start_time, 0, 5),
            'note' => $s->note,
            'skip_reason' => $s->skip_reason?->value,
            'skip_note' => $s->skip_note,
            'planned_date' => $s->planned_date?->format('Y-m-d'),
            'linked_activity_id' => $s->activity_id === null ? null : (int) $s->activity_id,
            'edited_at' => $s->edited_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }
}
