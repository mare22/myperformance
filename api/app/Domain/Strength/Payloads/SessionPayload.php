<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Rules;
use App\Domain\Strength\SetMath;
use App\Domain\Strength\StrengthLinker;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\Enums\EntrySource;
use App\Models\Enums\ParseStatus;
use App\Models\StrengthSession;
use App\Models\StrengthSessionExercise;
use App\Models\StrengthSet;

/**
 * One gym session in full: an activity's strength block, the answer of every session write and
 * the coach's `session` view. The screens get the same with `cards` beside it (`withCards`); the
 * coach reads the lines the cards are made of and is spared the repetition.
 *
 * The sentence and its exercises with their sets; per exercise the top set, its working sets and
 * tonnage (never a headline, with tonnage_partial) and the previous session of the same
 * movement; the session's totals; the muscles it worked as two lists (primary,
 * secondary minus primary) with fractional working sets per muscle (primary 1.0, secondary 0.5,
 * warm-ups never); the linked activity's duration, heart rate and load (kilograms never feed a
 * load: strength reaches the load curves through heart rate only) or the day's candidates.
 */
final class SessionPayload
{
    /** @return array<string, mixed> the session for a screen: build() and the exercises card's `cards` */
    public static function withCards(Context $ctx, StrengthSession $session, ?ExerciseIndex $index = null): array
    {
        $index ??= ExerciseIndex::load($ctx->today);
        $payload = self::build($ctx, $session, $index);

        return $payload + ['cards' => ExerciseCards::build($ctx, $session, $payload['exercises'], $index)];
    }

    /** @return array<string, mixed> */
    public static function build(Context $ctx, StrengthSession $session, ?ExerciseIndex $index = null): array
    {
        $index ??= ExerciseIndex::load($ctx->today);
        $lines = self::lines([$session->getKey()], $index)[$session->getKey()] ?? [];
        $previous = self::previous($session, $lines, $index);
        foreach ($lines as &$line) {
            $line['previous'] = $previous[$line['ref'] ?? ''] ?? null;
        }
        unset($line);

        $totals = SetMath::totals(array_map(fn ($l) => ['metric' => $l['metric'], 'sets' => $l['sets']], $lines));
        $activity = self::activity($session);
        $candidates = [];
        if ($session->activity_id === null) {
            $candidates = StrengthLinker::candidates($session)->map(fn (Activity $a) => self::activityRow($a))->values()->all();
        }
        $manual = $session->source === EntrySource::Manual;
        $parsed = $session->status === ParseStatus::Parsed;

        $caveats = [];
        if ($session->status === ParseStatus::Pending) {
            $caveats[] = ['code' => 'pending', 'text' => 'the sentence is stored as written and waits to be processed into sets'];
        } elseif ($session->status === ParseStatus::NeedsInput) {
            $caveats[] = ['code' => 'needs_input', 'question' => $session->question, 'text' => 'processing stopped on a question only the user can answer'];
        }
        if ($totals['tonnage_partial']) {
            $caveats[] = ['code' => 'tonnage_floor', 'text' => 'a set of a weighted movement has no weight (bodyweight or band), so the tonnage is a floor'];
        }
        if ($session->activity_id !== null && $activity === null) {
            $caveats[] = ['code' => 'activity_missing', 'activity_id' => (int) $session->activity_id,
                'text' => 'the linked activity is not on file (deleted or not synced): no duration, heart rate or load'];
        }
        if ($session->activity_id === null && count($candidates) > 1) {
            $caveats[] = ['code' => 'link_choice', 'n' => count($candidates), 'text' => 'more than one gym activity that day: pick the one this session was'];
        }

        return [
            'session' => self::header($session) + [
                'manual' => $manual,
                // the sentence can be rewritten until it is processed into sets, the sets from then on
                'editable' => ['sentence' => ! $parsed, 'exercises' => $parsed],
            ],
            'activity' => $activity,
            'link' => [
                'state' => $session->activity_id === null ? 'unlinked' : ($activity === null ? 'missing' : 'linked'),
                'candidates' => $candidates,
            ],
            'exercises' => $lines,
            'totals' => ['exercises' => count(array_unique(array_map(fn ($l) => $l['ref'] ?? 'line:'.$l['id'], $lines)))] + $totals,
            'muscles' => self::muscles($lines, $parsed),
            'caveats' => $caveats,
            'basis' => [
                'tonnage' => 'weight x reps over the sets of weight-and-reps movements (a per-side set counts both sides); a set without a weight adds nothing and makes it a floor. Never a headline.',
                'muscles' => 'primary muscles 1 set per working set, secondary 0.5 (fractional counting, Pelland et al. 2026); warm-ups never count',
                'previous' => 'the latest earlier session with the same movement',
                'load' => 'the activity\'s own load from heart rate; kilograms never feed a load curve',
            ],
        ];
    }

    /**
     * The session's own fields. `source` is provenance only.
     *
     * @return array<string, mixed>
     */
    public static function header(StrengthSession $s): array
    {
        return [
            'id' => (int) $s->getKey(),
            'client_id' => $s->client_id,
            'version' => (int) ($s->version ?? 1),
            'local_date' => $s->local_date?->format('Y-m-d'),
            'time' => $s->time === null ? null : substr((string) $s->time, 0, 5),
            'status' => $s->status->value,
            'source' => $s->source->value,
            'sentence' => (string) $s->sentence,
            'note' => $s->note,
            'question' => $s->question,
            'activity_id' => $s->activity_id === null ? null : (int) $s->activity_id,
            'corrected_by_athlete' => (bool) $s->corrected_by_athlete,
            'parsed_at' => $s->parsed_at?->toIso8601String(),
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Every line of the given sessions with its sets, in order, shaped (sessions by id). Raw rows,
     * not models: a year of sets is a thousand rows and hydrating them was most of the time.
     *
     * @param  list<int>  $sessionIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function lines(array $sessionIds, ExerciseIndex $index): array
    {
        if ($sessionIds === []) {
            return [];
        }
        $sets = [];
        foreach (StrengthSet::query()->whereIn('strength_session_id', $sessionIds)->orderBy('set_index')->orderBy('id')
            ->toBase()->get(['id', 'client_id', 'version', 'strength_session_exercise_id', 'set_index', 'kind', 'reps',
                'weight_kg', 'seconds', 'distance_m', 'per_side', 'rpe']) as $row) {
            $sets[(int) $row->strength_session_exercise_id][] = self::setRow($row);
        }
        $rows = StrengthSessionExercise::query()->whereIn('strength_session_id', $sessionIds)
            ->orderBy('position')->orderBy('id')
            ->toBase()->get(['id', 'client_id', 'version', 'strength_session_id', 'user_exercise_id', 'position', 'line',
                'name', 'metric', 'basis', 'note']);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->strength_session_id][] = self::line($row, $sets[(int) $row->id] ?? [], $index);
        }

        return $out;
    }

    /** @return array<string, mixed> a set as the API ships it, from a raw row */
    private static function setRow(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'client_id' => $r->client_id,
            'version' => (int) ($r->version ?? 1),
            'set_index' => (int) $r->set_index,
            'kind' => (string) ($r->kind ?? 'normal'),
            'reps' => $r->reps === null ? null : (int) $r->reps,
            'weight_kg' => $r->weight_kg === null ? null : (float) $r->weight_kg,
            'seconds' => $r->seconds === null ? null : (float) $r->seconds,
            'distance_m' => $r->distance_m === null ? null : (float) $r->distance_m,
            'per_side' => (bool) $r->per_side,
            'rpe' => $r->rpe === null ? null : (float) $r->rpe,
        ];
    }

    /**
     * @param  object  $row  a raw strength_session_exercises row
     * @param  list<array<string, mixed>>  $shaped  its sets, shaped
     * @return array<string, mixed>
     */
    public static function line(object $row, array $shaped, ExerciseIndex $index): array
    {
        $movement = $row->user_exercise_id !== null ? $index->forBook((int) $row->user_exercise_id) : null;
        $metric = $row->metric ?? ($movement['metric'] ?? SetMath::inferMetric($shaped));
        $top = SetMath::topSet($shaped, $metric);
        $totals = SetMath::totals([['metric' => $metric, 'sets' => $shaped]]);

        return [
            'id' => (int) $row->id,
            'client_id' => $row->client_id,
            'version' => (int) ($row->version ?? 1),
            'position' => (int) $row->position,
            'ref' => $movement['ref'] ?? null,
            'user_exercise_id' => $row->user_exercise_id === null ? null : (int) $row->user_exercise_id,
            'exercise_id' => $movement['slug'] ?? null,
            'name' => $movement['name'] ?? ($row->name ?: $row->line),
            'name_sr' => $movement['name_sr'] ?? null,
            'metric' => $metric,
            'pattern' => $movement['pattern'] ?? null,
            'equipment' => $movement['equipment'] ?? null,
            'key_lift' => (bool) ($movement['key_lift'] ?? false),
            'primary_muscles' => array_values($movement['primary'] ?? []),
            'secondary_muscles' => array_values($movement['secondary'] ?? []),
            'line' => (string) $row->line,
            'note' => $row->note,
            'basis' => $row->basis,
            'sets' => $shaped,
            'top_set' => $top === null ? null : ['index' => $top['index']] + $top['set'],
            'working_sets' => $totals['working_sets'],
            'tonnage_kg' => $totals['tonnage_kg'],
            'tonnage_partial' => $totals['tonnage_partial'],
        ];
    }

    /**
     * The latest earlier session of each movement in this one (by date, then id), with its sets.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array<string, mixed>> by movement ref
     */
    private static function previous(StrengthSession $session, array $lines, ExerciseIndex $index): array
    {
        $groups = [];
        foreach ($lines as $line) {
            if ($line['ref'] !== null) {
                $groups[$line['ref']] = $index->get($line['ref'])['ids'] ?? [];
            }
        }
        $ids = array_values(array_unique(array_merge(...array_values($groups ?: [[]]))));
        if ($ids === [] || $session->local_date === null) {
            return [];
        }
        $date = $session->local_date->format('Y-m-d');
        $latest = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->whereIn('strength_sets.user_exercise_id', $ids)
            ->where(function ($q) use ($date, $session) {
                $q->where('s.local_date', '<', $date)
                    ->orWhere(fn ($q) => $q->where('s.local_date', $date)->where('s.id', '<', $session->getKey()));
            })
            ->groupBy('strength_sets.user_exercise_id')
            ->selectRaw("strength_sets.user_exercise_id as ue, max(to_char(s.local_date, 'YYYY-MM-DD') || '|' || lpad(s.id::text, 19, '0')) as mark")
            ->toBase()->get();
        $best = [];
        foreach ($groups as $ref => $members) {
            foreach ($latest as $row) {
                if (in_array((int) $row->ue, $members, true) && (! isset($best[$ref]) || $row->mark > $best[$ref])) {
                    $best[$ref] = $row->mark;
                }
            }
        }
        if ($best === []) {
            return [];
        }
        $sessionIds = array_values(array_unique(array_map(fn ($m) => (int) explode('|', $m)[1], $best)));
        $byId = StrengthSession::query()->whereIn('id', $sessionIds)->get()->keyBy('id');
        $prevLines = self::lines($sessionIds, $index);
        $out = [];
        foreach ($best as $ref => $mark) {
            $sid = (int) explode('|', $mark)[1];
            $sets = [];
            $metric = null;
            foreach ($prevLines[$sid] ?? [] as $l) {
                if ($l['ref'] === $ref) {
                    $sets = [...$sets, ...$l['sets']];
                    $metric ??= $l['metric'];
                }
            }
            $top = SetMath::topSet($sets, $metric ?? 'weight_reps');
            $out[$ref] = [
                'session_id' => $sid,
                'local_date' => $byId->get($sid)?->local_date?->format('Y-m-d'),
                'sets' => $sets,
                'top_set' => $top === null ? null : ['index' => $top['index']] + $top['set'],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed>|null the linked activity, or null when unlinked or not on file */
    private static function activity(StrengthSession $session): ?array
    {
        if ($session->activity_id === null) {
            return null;
        }
        /** @var Activity|null $a */
        $a = Activity::query()->with(['metrics', 'sessionRpe'])->find($session->activity_id);

        return $a === null ? null : self::activityRow($a, true);
    }

    /** @return array<string, mixed> */
    public static function activityRow(Activity $a, bool $full = false): array
    {
        $row = [
            'id' => (int) $a->getKey(),
            'name' => $a->name,
            'sport_type' => $a->sport_type,
            'local_date' => $a->local_date?->format('Y-m-d'),
            'start_time' => $a->start_local?->format('H:i'),
            'moving_time_s' => $a->moving_time_s,
            'elapsed_time_s' => $a->elapsed_time_s,
            'avg_hr' => $a->avg_hr,
        ];
        if (! $full) {
            return $row;
        }
        $rpe = $a->sessionRpe?->rpe;

        return $row + [
            'max_hr' => $a->max_hr,
            'calories' => $a->calories,
            'load' => $a->metrics?->load,
            'load_source' => $a->metrics?->load_source instanceof \BackedEnum ? $a->metrics->load_source->value : $a->metrics?->load_source,
            'rpe' => $rpe === null ? null : (int) $rpe,
            'srpe' => $rpe === null || $a->moving_time_s === null ? null : (int) round($rpe * $a->moving_time_s / 60),
        ];
    }

    /**
     * The muscles the session worked: primary = the union of the movements' primary muscles,
     * secondary = the union of their secondary ones minus anything primary; warm-up-only and
     * untagged movements named. Null while no movement is answered (no panel at all).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>|null
     */
    public static function muscles(array $lines, bool $parsed): ?array
    {
        if ($lines === []) {
            return null;
        }
        $primary = $secondary = $counts = [];
        $warmupOnly = $untagged = [];
        foreach ($lines as $line) {
            $working = count(array_filter($line['sets'], [SetMath::class, 'isWorking']));
            if ($working === 0) {
                $warmupOnly[$line['name']] = true;

                continue;
            }
            if ($line['primary_muscles'] === [] && $line['secondary_muscles'] === []) {
                $untagged[$line['name']] = true;

                continue;
            }
            foreach ($line['primary_muscles'] as $m) {
                $primary[$m] = true;
                $counts[$m] = ($counts[$m] ?? 0) + $working * Rules::PRIMARY_SETS;
            }
            foreach ($line['secondary_muscles'] as $m) {
                $secondary[$m] = true;
                $counts[$m] = ($counts[$m] ?? 0) + $working * Rules::SECONDARY_SETS;
            }
        }
        $order = array_flip(Rules::MUSCLES);
        $sort = fn (array $list) => array_values(array_filter(array_keys($order), fn ($m) => isset($list[$m])));
        $sets = [];
        foreach ($counts as $m => $n) {
            $sets[] = ['muscle' => $m, 'sets' => round($n, 1)];
        }
        usort($sets, fn ($a, $b) => [$b['sets'], $order[$a['muscle']] ?? 99] <=> [$a['sets'], $order[$b['muscle']] ?? 99]);

        return [
            'primary' => $sort($primary),
            'secondary' => $sort(array_diff_key($secondary, $primary)),
            'sets' => $sets,
            'partial' => ! $parsed,
            'warmup_only' => array_keys($warmupOnly),
            'untagged' => array_keys($untagged),
        ];
    }
}
