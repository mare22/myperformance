<?php

declare(strict_types=1);

namespace App\Domain\Import\Plans;

use App\Domain\Import\ImportReport;
use App\Domain\Import\Support\Values as V;
use App\Domain\Import\Upsert;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Models\Activity;
use App\Models\Enums\PlanWeekKind;
use App\Models\Enums\SkipReason;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One plan text -> the rows of training_plans, plan_weeks and plan_sessions, for one user, through
 * the fence grammar (TrainingPlanFile). read() only reads (the grammar, plus what is on file: the
 * races by slug, the activities by Strava id, the user's plans); write() makes the rows exactly
 * what was read. The caller owns the transaction and the user scope.
 *
 * The text is kept verbatim (source_md) and so is every prose section (sections) and each week's
 * notes; only the ```plan fences become rows. A load of `-` stays null (declined, not zero). Rows
 * the grammar cannot read are in parse_notes with their line. A plan is never deleted here.
 *
 * Which plan a text is:
 * - with a file stem, the stem without its `_archive` suffix (the archive rename updates the plan
 *   instead of copying it);
 * - without one (a pasted text), its start date and title: `<start>_<title as a slug>`, and when
 *   no plan has that slug, the one plan on file with the same start date and title (a plan first
 *   read from a file keeps its stem). The same text again is the same plan, never a second one.
 *
 * Status: `_archive` in the stem (or status: archived) is archived; otherwise draft when the
 * frontmatter says so, upcoming before its start, archived after its end, active in between.
 * That is the status on the day of writing; readers ask TrainingPlan::statusOn for today's.
 */
final class PlanFileRows
{
    /** @var Collection<string, int> race id by slug */
    private Collection $races;

    /** @var Collection<int, int> activity id by Strava id */
    private Collection $activities;

    /** @var Collection<string, TrainingPlan> the user's plans by slug */
    private Collection $existing;

    /** Today in the user's time zone. */
    private string $today;

    public function __construct(private readonly User $user)
    {
        $this->races = Race::query()->pluck('id', 'slug');
        $this->activities = Activity::withTrashed()->whereNotNull('strava_id')->pluck('id', 'strava_id');
        $this->existing = TrainingPlan::query()->get()->keyBy('slug');
        $this->today = Carbon::now($user->timezone)->format('Y-m-d');
    }

    /**
     * What the text's rows would be, or null when it has no readable start and end (neither in
     * the frontmatter nor from its weeks). Writes nothing.
     *
     * @param  ?string  $stem  the file's stem, or null for a text that has no file name
     * @param  string  $file  the name the parse notes carry
     */
    public function read(string $text, ?string $stem, string $file = ''): ?PlanDraft
    {
        $parsed = TrainingPlanFile::parse($text, $stem ?? 'plan', $file);
        $meta = $parsed['meta'];
        $notes = $parsed['parse_notes'];

        $starts = array_column($parsed['weeks'], 'start_date');
        $ends = array_column($parsed['weeks'], 'end_date');
        $start = V::date($meta['start'] ?? null) ?? ($starts ? min($starts) : null);
        $end = V::date($meta['end'] ?? null) ?? ($ends ? max($ends) : null);
        if ($start === null || $end === null || $end < $start) {
            return null;
        }

        $declared = $meta['status'] ?? null;
        $status = match (true) {
            ($stem !== null && TrainingPlanFile::isArchived($stem)) || $declared === 'archived' => 'archived',
            $declared === 'draft' => 'draft',
            $start > $this->today => 'upcoming',
            $end < $this->today => 'archived',
            default => 'active',
        };

        $goal = $meta['goal_race'] ?? null;
        $raceId = $goal === null ? null : $this->races->get($goal);

        // the frontmatter's plan: name, else the text's first `# ` heading: the whole rest of
        // that line is taken in one step, and V::str takes the space around it off
        $title = V::str($meta['plan'] ?? null);
        if ($title === null && preg_match('/^#[ \t]([^\n]+)$/mu', $text, $m)) {
            $title = V::str($m[1]);
        }

        // week_index is unique per plan: a second fence claiming a taken number is reported, not merged
        $weeks = [];
        foreach ($parsed['weeks'] as $week) {
            if (isset($weeks[$week['week_index']])) {
                $notes[] = ['file' => $file, 'line' => $week['line'], 'note' => "week={$week['week_index']} is used by another fence; this week is not imported"];

                continue;
            }
            $weeks[$week['week_index']] = $week;
        }
        $sessionsById = [];
        foreach ($parsed['sessions'] as $session) {
            $sessionsById[$session['id']] = $session;
        }

        if ($stem !== null) {
            $slug = TrainingPlanFile::slugOf($stem);
            $plan = $this->existing->get($slug);
        } else {
            [$slug, $plan] = $this->identify($start, $title);
        }

        $weekRows = [];
        $sessionRows = [];
        $activitiesMissing = 0;
        foreach ($weeks as $index => $week) {
            $kind = $week['kind'];
            $min = $week['load_target_min'];
            $max = $week['load_target_max'];
            if ($min !== null && $max !== null && $max < $min) {
                $notes[] = ['file' => $file, 'line' => $week['line'], 'note' => 'load_target ends below where it starts; left empty'];
                $min = $max = null;
            }
            $weekRows[$index] = [
                'start_date' => $week['start_date'],
                'end_date' => $week['end_date'],
                'kind' => $kind !== null && in_array($kind, PlanWeekKind::values(), true) ? $kind : null,
                'load_target_min' => $min,
                'load_target_max' => $max,
                'heading' => V::str($week['heading']),
                'purpose' => $week['lede'],
                'notes_md' => $week['prose'] === '' ? null : $week['prose'],
            ];
            $sessionRows[$index] = [];
            foreach ($week['session_ids'] as $id) {
                $row = $this->sessionRow($sessionsById[$id]);
                if ($row['strava_activity_id'] !== null && $row['activity_id'] === null) {
                    $activitiesMissing++;
                }
                $sessionRows[$index][] = $row;
            }
        }

        return new PlanDraft(
            plan: [
                'slug' => mb_substr($slug, 0, 128),
                'title' => $title ?? $slug,
                'start_date' => $start,
                'end_date' => $end,
                'race_id' => $raceId,
                'status' => $status,
                'plan_format' => V::int($meta['plan_format'] ?? null),
                'sections' => array_map(fn (array $s) => [
                    'title' => $s['title'], 'level' => $s['level'], 'where' => $s['where'], 'line' => $s['line'], 'md' => $s['md'],
                ], $parsed['sections']),
                'source_md' => $text,
                'parse_notes' => $notes === [] ? null : $notes,
            ],
            weeks: $weekRows,
            sessions: $sessionRows,
            notes: $notes,
            existing: $plan,
            untitled: $title === null,
            raceMissing: $goal !== null && $raceId === null,
            activitiesMissing: $activitiesMissing,
        );
    }

    /**
     * Make the plan, its weeks and its sessions exactly what was read; every row is counted.
     *
     * With $resetHandEdits a session the text rewrites is the text's again: the marks of a hand
     * edit (edited_at, the date first planned, the words beside a skip, the key of a session
     * added in the app) are cleared, so it no longer counts as changed by hand. The athlete's own
     * note on a session is kept either way.
     */
    public function write(PlanDraft $draft, ImportReport $report, bool $resetHandEdits = false): TrainingPlan
    {
        if ($draft->raceMissing) {
            $report->warn('training_plans: goal_race is not an imported race (left unlinked)');
        }

        $plan = $draft->existing;
        if ($plan === null) {
            $plan = new TrainingPlan;
            $plan->forceFill(['user_id' => $this->user->getKey()]);
        }
        Upsert::save($report, 'training_plans', $plan, $draft->plan);
        $this->existing->put($plan->slug, $plan);

        Upsert::children($report, 'plan_weeks', $plan->weeks(), 'week_index', $draft->weeks);

        foreach ($plan->weeks()->get() as $row) {
            $this->sessions($report, $plan, $row, $draft->sessions[$row->week_index], $resetHandEdits);
        }
        if ($draft->activitiesMissing > 0) {
            $report->warn('plan_sessions: a strava: tag names an activity not imported yet (linked on a later run)', $draft->activitiesMissing);
        }

        return $plan;
    }

    /**
     * The identity of a text without a file name: its slug, and the plan on file it is a new
     * version of (null: a new plan).
     *
     * @return array{0: string, 1: ?TrainingPlan}
     */
    private function identify(string $start, ?string $title): array
    {
        $name = rtrim(mb_substr(Str::slug((string) $title), 0, 100), '-');
        $slug = $start.'_'.($name === '' ? 'plan' : $name);
        $plan = $this->existing->get($slug);
        if ($plan === null && $title !== null) {
            $same = $this->existing->filter(
                fn (TrainingPlan $p) => $p->title === $title && $p->start_date->format('Y-m-d') === $start,
            );
            if ($same->count() === 1) {
                $plan = $same->first();
                $slug = $plan->slug;
            }
        }

        return [$slug, $plan];
    }

    /**
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function sessionRow(array $s): array
    {
        $skip = $s['skip_reason'];

        return [
            'local_date' => $s['date'],
            'end_date' => $s['date_end'],
            'seq' => $s['seq'],
            'sport_type' => mb_substr($s['sport_type'], 0, 48),
            'is_rest' => $s['is_rest'],
            'title' => $s['title_md'] === '' ? null : mb_substr($s['title_md'], 0, 255),
            'prescription_md' => $s['session_md'] === '' ? null : $s['session_md'],
            'dose_text' => $s['dose_text'] === null ? null : mb_substr($s['dose_text'], 0, 32),
            'distance_min_m' => $s['distance_min_m'],
            'distance_max_m' => $s['distance_max_m'],
            'duration_min_s' => $s['duration_min_s'] === null ? null : (int) round($s['duration_min_s']),
            'duration_max_s' => $s['duration_max_s'] === null ? null : (int) round($s['duration_max_s']),
            'is_ceiling' => $s['is_ceiling'],
            'load_planned' => $s['load_planned'],
            'load_estimated' => $s['load_estimated'],
            'is_key' => $s['is_key'],
            // as written; the default (0 for a key session, 2 otherwise) is PlanSession::effectiveFlexDays()
            'flex_days' => $s['flex_days_written'],
            'start_time' => V::time($s['start_time']),
            'strength' => $s['strength'] === null ? null : mb_substr($s['strength'], 0, 16),
            'strava_activity_id' => $s['explicit_activity_id'],
            'activity_id' => $s['explicit_activity_id'] === null ? null : $this->activities->get($s['explicit_activity_id']),
            'skip_reason' => $skip === null ? null : (in_array($skip, SkipReason::values(), true) ? $skip : 'other'),
            'labels' => $s['labels'],
            'line' => $s['line'],
        ];
    }

    /**
     * Make a week's sessions exactly $rows, matched on (date, seq).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function sessions(ImportReport $report, TrainingPlan $plan, PlanWeek $week, array $rows, bool $resetHandEdits): void
    {
        $reset = $resetHandEdits ? ['edited_at' => null, 'planned_date' => null, 'skip_note' => null, 'client_id' => null] : [];
        $existing = $week->sessions()->get()
            ->keyBy(fn (PlanSession $s) => $s->local_date->format('Y-m-d').'|'.$s->seq);
        foreach ($rows as $attributes) {
            $key = $attributes['local_date'].'|'.$attributes['seq'];
            $session = $existing->pull($key);
            if ($session === null) {
                $session = new PlanSession;
                $session->forceFill(['user_id' => $plan->user_id]);
            }
            Upsert::save($report, 'plan_sessions', $session,
                ['training_plan_id' => $plan->getKey(), 'plan_week_id' => $week->getKey()] + $attributes + $reset);
        }
        foreach ($existing as $stale) {
            $stale->delete();
            $report->deleted('plan_sessions');
        }
    }
}
