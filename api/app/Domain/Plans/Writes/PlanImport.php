<?php

declare(strict_types=1);

namespace App\Domain\Plans\Writes;

use App\Domain\Import\ImportReport;
use App\Domain\Import\Plans\PlanDraft;
use App\Domain\Import\Plans\PlanFileRows;
use App\Domain\Import\Support\Values as V;
use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\PlanFile\PlanNotes;
use App\Domain\Plans\PlanFile\PlanText;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\PlanStatus;
use App\Models\PlanSession;
use App\Models\Race;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bringing in a training plan written in the plan-file format (the shipped template shows it):
 * the text is checked and, when asked and nothing in it would be lost, written through
 * PlanFileRows as the demo seed's importer writes a plan file. Used by POST /api/v1/plan/import
 * and `mp:plan-import`; the caller has the user in scope.
 *
 * The text is someone's typing: it is only ever read by the grammar (never evaluated), and both
 * its size and the work it can ask for are bounded (bytes, lines, the length of a line, weeks,
 * sessions, notes) before and after parsing.
 *
 * What comes back (the same shape for a check and for a save):
 * - `refused`: null, or why nothing was (or would be) written: `encoding`, `empty`, `too_long`,
 *   `too_many_lines`, `line_too_long`, `too_many_weeks`, `too_many_sessions`, `too_many_notes`
 *   (the text itself is not acceptable), or `errors` (the plan was read and has errors);
 * - `plan`: what the plan is (title, dates, status, weeks, sessions, the goal race when it is on
 *   file); `replaces`: the plan on file it is a new version of, with how many of its sessions
 *   carry a hand edit that the text replaces; `overlaps`: other plans in force on the same days
 *   (both stay); `shown`: the plan the Plan and Today screens would show now (PlanPayload::choose);
 * - `notes`: every error and warning with its line, a code, the value as written and the line's
 *   text. Errors refuse the save; warnings do not.
 *
 * A check writes nothing. A save is one transaction under a per-user lock: all of the plan or
 * none of it, and two saves of one text make one plan. A plan with the same start date and title
 * as one on file is that plan (updated in place); races are linked by slug when they exist and
 * are never created here.
 */
final class PlanImport
{
    /** The text's size limit in UTF-8 bytes: several times a year-long plan with its prose. */
    public const MAX_BYTES = 200_000;

    public const MAX_LINES = 10_000;

    /** One line (a table row with its prescription, a paragraph of prose) in bytes. */
    public const MAX_LINE_BYTES = 5_000;

    /** Two years of weeks. */
    public const MAX_WEEKS = 104;

    /** Two years of weeks with a row a day (728), and room for a second row on a third of the days. */
    public const MAX_SESSIONS = 1_000;

    /** The longest one fence may span (a week is seven days; a block written as one fence is rare). */
    public const MAX_WEEK_DAYS = 62;

    /** The longest a plan may be from its first day to its last: MAX_WEEKS weeks. */
    public const MAX_PLAN_DAYS = self::MAX_WEEKS * 7;

    /** The years a plan's dates may fall in. */
    public const YEARS = [2000, 2100];

    /** A text with more notes than this is not a plan with a few slips. */
    public const MAX_NOTES = 500;

    /** How much of a line an answer repeats beside its note. */
    private const LINE_CHARS = 160;

    /** pg_advisory_xact_lock class: one plan import at a time per user. */
    private const LOCK_CLASS = 7_402;

    /** What a value may be so that its column takes it: [min, max]. */
    private const RANGES = [
        'week' => [0, 999],
        'flex' => [0, 60],
        'load' => [0, 100_000],
        'load_target' => [0, 1_000_000],
        'distance' => [0, 10_000_000],
        'duration' => [0, 10_000_000],
        'plan_format' => [0, 32_767],
    ];

    /** A first cell that is a date written some other way (16.6., 16.6.2026, 2026/06/16, 2026-6-16). */
    private const DATE_LIKE = '/^\d{1,4}(?:[.\/-]\d{1,4}){1,2}\.?$/';

    /** What is taken off both ends of a text: whitespace and the invisible marks an editor leaves. */
    private const EDGE = '\s\x{200B}\x{200E}\x{FEFF}';

    /** @return array<string, int> */
    public static function limits(): array
    {
        return [
            'max_bytes' => self::MAX_BYTES,
            'max_lines' => self::MAX_LINES,
            'max_line_bytes' => self::MAX_LINE_BYTES,
            'max_weeks' => self::MAX_WEEKS,
            'max_sessions' => self::MAX_SESSIONS,
        ];
    }

    /** The plan template the app ships: a small plan that is itself importable. */
    public static function template(): string
    {
        return (string) file_get_contents(resource_path('plans/template.md'));
    }

    /**
     * Check the text and, unless $dryRun, save the plan when it has no errors.
     *
     * @return array<string, mixed>
     */
    public static function run(User $user, string $text, bool $dryRun): array
    {
        $answer = [
            'dry_run' => $dryRun,
            'saved' => false,
            'refused' => null,
            'bytes' => strlen($text),
            'limits' => self::limits(),
            'plan' => null,
            'replaces' => null,
            'overlaps' => [],
            'shown' => null,
            'races' => [],
            'notes' => [],
            'counts' => ['errors' => 0, 'warnings' => 0],
            'written' => null,
        ];

        // nothing normalising can halve: a text this long is too long whatever its line ends are
        if (strlen($text) > 2 * self::MAX_BYTES) {
            return ['refused' => 'too_long'] + $answer;
        }
        $whole = self::normalize($text);
        if ($whole === null) {
            return ['refused' => 'encoding'] + $answer;
        }
        // what stands around the text is not stored (blank lines, spaces, a no-break or zero-width
        // space before the header's `---`), but the lines an answer names are the lines of the
        // text as it was sent: the blank lines above it still count
        preg_match('/^['.self::EDGE.']*+/u', $whole, $lead);
        $above = substr_count($lead[0], "\n");
        $clean = preg_match('/^(.*[^'.self::EDGE.'])?/su', substr($whole, strlen($lead[0])), $body) ? ($body[1] ?? '') : '';
        $answer['bytes'] = strlen($clean);
        $refused = self::unacceptable($clean);
        if ($refused !== null) {
            return ['refused' => $refused] + $answer;
        }

        if ($dryRun) {
            return self::import($user, $clean, $above, true, $answer);
        }

        return DB::transaction(function () use ($user, $clean, $above, $answer): array {
            DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [self::LOCK_CLASS, (int) $user->getKey()]);

            return self::import($user, $clean, $above, false, $answer);
        });
    }

    /**
     * The text as it is read: valid UTF-8 (else null), no byte order mark, LF line ends, no
     * control characters but the line feed and the tab. It is stored without the whitespace and
     * the invisible marks around the whole (EDGE).
     */
    public static function normalize(string $text): ?string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);

        return preg_replace('/^\x{FEFF}|[^\P{Cc}\n\t]/u', '', $text);
    }

    /** Why the text is not read at all (its size, before any parsing), or null. */
    private static function unacceptable(string $text): ?string
    {
        if ($text === '') {
            return 'empty';
        }
        if (strlen($text) > self::MAX_BYTES) {
            return 'too_long';
        }
        $lines = explode("\n", $text);
        if (count($lines) > self::MAX_LINES) {
            return 'too_many_lines';
        }
        $fences = 0;
        foreach ($lines as $line) {
            if (strlen($line) > self::MAX_LINE_BYTES) {
                return 'line_too_long';
            }
            // every fence opener is a line that starts with ```plan: an upper bound of the weeks
            if (str_contains($line, '```plan') && preg_match('/^\s*```plan/u', $line)) {
                $fences++;
            }
        }

        return $fences > self::MAX_WEEKS ? 'too_many_weeks' : null;
    }

    /**
     * @param  int  $above  the blank lines that stood above the text when it was sent
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private static function import(User $user, string $text, int $above, bool $dryRun, array $answer): array
    {
        $rows = new PlanFileRows($user);
        $draft = $rows->read($text, null);
        $lines = PlanText::lines($text);

        if ($draft === null) {
            // no dates to hang a plan on: say so, beside what the fences themselves could not read
            $notes = array_map(PlanNotes::classify(...), TrainingPlanFile::parseText($text, 'plan')['parse_notes']);
            array_unshift($notes, PlanNotes::make(null, PlanNotes::ERROR, 'no_dates', null, 'no readable start and end (frontmatter or weeks)'));

            return ['refused' => 'errors'] + self::withNotes($answer, array_slice($notes, 0, self::MAX_NOTES), $lines, $above);
        }
        if (count($draft->weeks) > self::MAX_WEEKS) {
            return ['refused' => 'too_many_weeks'] + $answer;
        }
        if ($draft->sessionCount() > self::MAX_SESSIONS) {
            return ['refused' => 'too_many_sessions'] + $answer;
        }
        if (count($draft->notes) > self::MAX_NOTES) {
            return ['refused' => 'too_many_notes'] + $answer;
        }

        $ctx = Context::for($user);
        $plans = TrainingPlan::query()->orderBy('start_date')->orderBy('id')
            ->get(['id', 'user_id', 'title', 'start_date', 'end_date', 'status']);
        $answer = self::withNotes($answer, self::notes($draft, $text), $lines, $above);
        $answer['plan'] = self::planView($draft);
        $answer['replaces'] = self::replaces($draft);
        $answer['overlaps'] = self::overlaps($ctx, $draft, $plans);
        $answer['shown'] = self::shown($ctx, $draft, $plans);
        if ($draft->raceMissing) {
            $answer['races'] = Race::query()->where('local_date', '>=', $draft->plan['start_date'])
                ->orderBy('local_date')->orderBy('id')->limit(12)->get(['slug', 'name', 'local_date'])
                ->map(fn (Race $r) => ['slug' => $r->slug, 'name' => $r->name, 'date' => $r->local_date->format('Y-m-d')])->all();
        }

        if ($answer['counts']['errors'] > 0) {
            return ['refused' => 'errors'] + $answer;
        }
        if ($dryRun) {
            return $answer;
        }

        $report = new ImportReport('plan-import');
        $plan = $rows->write($draft, $report, resetHandEdits: true);
        $answer['saved'] = true;
        $answer['plan']['id'] = (int) $plan->getKey();
        if ($answer['shown'] !== null && $answer['shown']['this']) {
            $answer['shown']['id'] = (int) $plan->getKey();
        }
        $answer['written'] = array_map(
            fn (array $kinds) => array_intersect_key($kinds, array_flip(['created', 'updated', 'unchanged', 'deleted'])),
            $report->counts(),
        );

        return $answer;
    }

    // ------------------------------------------------------------------ notes

    /**
     * Every error and warning of a text that was read: the grammar's notes, then what the rows
     * themselves show: a plan with no name or no weeks, a value its column cannot take, dates
     * outside a sane window or span, a session read as a table header, a header value or a tag
     * the reader passes over, a week outside the plan's dates, a row dated outside its week, a
     * goal race or a linked activity that is not on file.
     *
     * @return list<array{line: ?int, level: string, code: string, value: ?string, note: string}>
     */
    private static function notes(PlanDraft $draft, string $text): array
    {
        $notes = [];
        if ($draft->untitled) {
            $notes[] = PlanNotes::make(null, PlanNotes::ERROR, 'no_title', null, 'the plan has no name (plan: in the frontmatter, or a # heading)');
        }
        if ($draft->weeks === []) {
            $notes[] = PlanNotes::make(null, PlanNotes::ERROR, 'no_weeks', null, 'the plan has no ```plan fence that can be read');
        }
        $meta = TrainingPlanFile::frontmatter($text);
        foreach (self::outside(['plan_format' => [$draft->plan['plan_format']]]) as $field) {
            $notes[] = self::outOfRange(null, $field);
        }
        // what the header says and the reader passes over
        foreach (['start', 'end'] as $key) {
            if (($meta[$key] ?? null) !== null && V::date($meta[$key]) === null) {
                $notes[] = PlanNotes::make(null, PlanNotes::WARNING, 'header_date', "{$key}: {$meta[$key]}", "{$key} in the frontmatter is not a date (read from the weeks instead)");
            }
        }
        if (($meta['status'] ?? null) !== null && ! in_array($meta['status'], PlanStatus::values(), true)) {
            $notes[] = PlanNotes::make(null, PlanNotes::WARNING, 'header_status', $meta['status'], 'status in the frontmatter is not one a plan has (the dates decide)');
        }

        // dates a plan can live with: every reader walks a week and a session day by day
        $plan = $draft->plan;
        if (! self::inYears($plan['start_date'], $plan['end_date'])) {
            $notes[] = self::outOfRange(null, 'date');
        } else {
            $first = $draft->weeks === [] ? $plan['start_date'] : min($plan['start_date'], ...array_column($draft->weeks, 'start_date'));
            $last = $draft->weeks === [] ? $plan['end_date'] : max($plan['end_date'], ...array_column($draft->weeks, 'end_date'));
            if (self::inYears($first, $last) && Dates::span($first, $last) > self::MAX_PLAN_DAYS) {
                $notes[] = self::outOfRange(null, 'plan_span');
            }
        }
        // weeks under one heading each carry all of its prose: the notes must not outgrow the text
        if (array_sum(array_map(fn (array $w) => strlen((string) $w['notes_md']), $draft->weeks)) > self::MAX_BYTES) {
            $notes[] = PlanNotes::make(null, PlanNotes::ERROR, 'week_notes_shared', null, 'many weeks share one heading and its prose (give each week a heading)');
        }
        if ($draft->weeks !== [] && (min(array_column($draft->weeks, 'start_date')) < $plan['start_date']
            || max(array_column($draft->weeks, 'end_date')) > $plan['end_date'])) {
            $notes[] = PlanNotes::make(null, PlanNotes::WARNING, 'weeks_outside_plan', null, 'a week lies outside the start and end the frontmatter gives');
        }
        if ($draft->raceMissing) {
            $notes[] = PlanNotes::make(null, PlanNotes::WARNING, 'goal_race_missing', (string) ($meta['goal_race'] ?? ''), 'goal_race is not a race on file (left unlinked)');
        }
        if ($draft->activitiesMissing > 0) {
            $notes[] = PlanNotes::make(null, PlanNotes::WARNING, 'activities_missing', (string) $draft->activitiesMissing, 'strava: tags name activities that are not on file (left unlinked)');
        }
        foreach ($draft->notes as $note) {
            $notes[] = PlanNotes::classify($note);
        }

        // ranges are read from the grammar's own numbers, before any column rounds or cuts them
        $raw = TrainingPlanFile::parseText($text, 'plan');
        $lines = PlanText::lines($text);
        // the line of each fence's first session, by the fence's line (sessions are in text order)
        $fenceLines = array_column($raw['weeks'], 'line');
        sort($fenceLines);
        $firstSession = [];
        $at = -1;
        foreach ($raw['sessions'] as $s) {
            while (isset($fenceLines[$at + 1]) && $fenceLines[$at + 1] < $s['line']) {
                $at++;
            }
            if ($at >= 0) {
                $firstSession[$fenceLines[$at]] ??= $s['line'];
            }
        }
        foreach ($raw['weeks'] as $week) {
            $fields = ['week' => [$week['week_index']], 'load_target' => [$week['load_target_min'], $week['load_target_max']]];
            foreach (self::outside($fields) as $field) {
                $notes[] = self::outOfRange($week['line'], $field);
            }
            if (! self::inYears($week['start_date'], $week['end_date'])) {
                $notes[] = self::outOfRange($week['line'], 'date');
            } elseif (Dates::span($week['start_date'], $week['end_date']) > self::MAX_WEEK_DAYS) {
                $notes[] = self::outOfRange($week['line'], 'week_span');
            }
            // the grammar takes the first row that does not start with an ISO date as the table's
            // header. A header is the table's first row: a row taken for one below a session, or
            // one that starts with a date written another way, is a session the grammar would drop
            $header = $week['header_line'];
            if ($header !== null) {
                $first = PlanText::splitRow($lines[$header - 1] ?? '')[0] ?? '';
                if (($firstSession[$week['line']] ?? PHP_INT_MAX) < $header
                    || preg_match(self::DATE_LIKE, str_replace(' ', '', explode('..', $first)[0]))) {
                    $notes[] = PlanNotes::make($header, PlanNotes::ERROR, 'row_as_header', $first, 'a row without an ISO date was read as the table header (not imported)');
                }
            }
        }
        foreach ($raw['sessions'] as $s) {
            $fields = [
                'flex' => [$s['flex_days_written']],
                'load' => [$s['load_planned']],
                'distance' => [$s['distance_min_m'], $s['distance_max_m']],
                'duration' => [$s['duration_min_s'], $s['duration_max_s']],
            ];
            foreach (self::outside($fields) as $field) {
                $notes[] = self::outOfRange($s['line'], $field);
            }
            $until = $s['date_end'] ?? $s['date'];
            if (! self::inYears($s['date'], $until)) {
                $notes[] = self::outOfRange($s['line'], 'date');
            } elseif (Dates::span($s['date'], $until) > self::MAX_WEEK_DAYS) {
                $notes[] = self::outOfRange($s['line'], 'session_span');
            }
            if ($s['start_time'] !== null && V::time($s['start_time']) === null) {
                $notes[] = PlanNotes::make($s['line'], PlanNotes::WARNING, 'tag_start', $s['start_time'], 'start: is not a time of day (left empty)');
            }
        }
        foreach ($draft->weeks as $index => $week) {
            foreach ($draft->sessions[$index] as $s) {
                if ($s['local_date'] < $week['start_date'] || $s['local_date'] > $week['end_date']) {
                    $notes[] = PlanNotes::make($s['line'], PlanNotes::WARNING, 'row_outside_week', $s['local_date'], "the row's date is outside its week's dates");
                }
            }
        }

        // the plan's own notes first, then by line (a stable sort keeps a line's notes in order)
        usort($notes, fn (array $a, array $b) => ($a['line'] ?? 0) <=> ($b['line'] ?? 0));

        return $notes;
    }

    /**
     * The fields with a value their column cannot take (null is "not said": always fine).
     *
     * @param  array<string, list<int|float|null>>  $fields
     * @return list<string>
     */
    private static function outside(array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $values) {
            [$lo, $hi] = self::RANGES[$field];
            foreach ($values as $value) {
                if ($value !== null && ! (is_finite((float) $value) && $value >= $lo && $value <= $hi)) {
                    $out[] = $field;
                    break;
                }
            }
        }

        return $out;
    }

    /** Whether both dates fall in the years a plan may use. */
    private static function inYears(string $from, string $to): bool
    {
        return (int) substr($from, 0, 4) >= self::YEARS[0] && (int) substr($to, 0, 4) <= self::YEARS[1];
    }

    /** @return array{line: ?int, level: string, code: string, value: ?string, note: string} */
    private static function outOfRange(?int $line, string $field): array
    {
        return PlanNotes::make($line, PlanNotes::ERROR, 'out_of_range', $field, "{$field} is outside what a plan can hold");
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<array{line: ?int, level: string, code: string, value: ?string, note: string}>  $notes
     * @param  list<string>  $lines  the text's lines
     * @param  int  $above  the blank lines that stood above the text when it was sent
     * @return array<string, mixed>
     */
    private static function withNotes(array $answer, array $notes, array $lines, int $above): array
    {
        $answer['notes'] = array_map(function (array $note) use ($lines, $above): array {
            $source = $note['line'] === null ? null : ($lines[$note['line'] - 1] ?? null);
            $source = $source === null ? null : trim($source);

            return ['line' => $note['line'] === null ? null : $note['line'] + $above] + $note + ['text' => $source === null || $source === '' ? null
                : (mb_strlen($source) > self::LINE_CHARS ? mb_substr($source, 0, self::LINE_CHARS).'…' : $source)];
        }, $notes);
        $levels = array_count_values(array_column($notes, 'level'));
        $answer['counts'] = ['errors' => $levels[PlanNotes::ERROR] ?? 0, 'warnings' => $levels[PlanNotes::WARNING] ?? 0];

        return $answer;
    }

    // ------------------------------------------------------------------ the plan and its neighbours

    /** @return array<string, mixed> */
    private static function planView(PlanDraft $draft): array
    {
        $rest = 0;
        foreach ($draft->sessions as $sessions) {
            $rest += count(array_filter($sessions, fn (array $s) => $s['is_rest']));
        }
        $race = $draft->plan['race_id'] === null ? null : Race::query()->find($draft->plan['race_id']);

        return [
            'id' => $draft->existing === null ? null : (int) $draft->existing->getKey(),
            'slug' => $draft->plan['slug'],
            'title' => $draft->plan['title'],
            'start_date' => $draft->plan['start_date'],
            'end_date' => $draft->plan['end_date'],
            'status' => $draft->plan['status'],
            'weeks' => count($draft->weeks),
            'sessions' => $draft->sessionCount() - $rest,
            'rest_days' => $rest,
            'goal_race' => $race === null ? null
                : ['id' => (int) $race->getKey(), 'name' => $race->name, 'date' => $race->local_date->format('Y-m-d')],
        ];
    }

    /**
     * The plan on file the text is a new version of. A session moved, skipped, re-dosed or linked
     * by hand, or added by an accepted proposal, goes back to what the text says.
     *
     * @return array<string, mixed>|null
     */
    private static function replaces(PlanDraft $draft): ?array
    {
        $plan = $draft->existing;
        if ($plan === null) {
            return null;
        }
        $sessions = PlanSession::query()->where('training_plan_id', $plan->getKey());

        return [
            'id' => (int) $plan->getKey(),
            'title' => $plan->title,
            'start_date' => $plan->start_date->format('Y-m-d'),
            'end_date' => $plan->end_date->format('Y-m-d'),
            'sessions' => (clone $sessions)->where('is_rest', false)->count(),
            'hand_edited' => (clone $sessions)->where(fn ($q) => $q->whereNotNull('edited_at')->orWhereNotNull('client_id'))->count(),
            'same_text' => $plan->source_md === $draft->plan['source_md'],
        ];
    }

    /**
     * Other plans in force (active or upcoming as of today) on days this plan covers. Both stay on file.
     *
     * @param  Collection<int, TrainingPlan>  $plans
     * @return list<array<string, mixed>>
     */
    private static function overlaps(Context $ctx, PlanDraft $draft, Collection $plans): array
    {
        if (! in_array($draft->plan['status'], ['active', 'upcoming'], true)) {
            return [];
        }

        return $plans
            ->filter(fn (TrainingPlan $p) => ! ($draft->existing !== null && $p->is($draft->existing))
                && in_array($p->statusOn($ctx->today)->value, ['active', 'upcoming'], true)
                && $p->start_date->format('Y-m-d') <= $draft->plan['end_date']
                && $p->end_date->format('Y-m-d') >= $draft->plan['start_date'])
            ->map(fn (TrainingPlan $p) => [
                'id' => (int) $p->getKey(), 'title' => $p->title, 'status' => $p->statusOn($ctx->today)->value,
                'start_date' => $p->start_date->format('Y-m-d'), 'end_date' => $p->end_date->format('Y-m-d'),
            ])->values()->all();
    }

    /**
     * The plan the Plan and Today screens would show now once this one is on file, by their own rule
     * (PlanPayload::choose over the plans in start order): `this` says whether it is this plan.
     *
     * @param  Collection<int, TrainingPlan>  $plans  the plans on file, by start date and id
     * @return array{id: ?int, title: string, this: bool}|null
     */
    private static function shown(Context $ctx, PlanDraft $draft, Collection $plans): ?array
    {
        $mine = new TrainingPlan;
        $mine->forceFill([
            // a new plan takes the highest id: among plans starting the same day it comes last
            'id' => $draft->existing === null ? PHP_INT_MAX : $draft->existing->getKey(),
            'title' => $draft->plan['title'],
            'start_date' => $draft->plan['start_date'],
            'end_date' => $draft->plan['end_date'],
            'status' => $draft->plan['status'],
        ]);
        $after = $plans
            ->reject(fn (TrainingPlan $p) => $draft->existing !== null && $p->is($draft->existing))
            ->push($mine)
            ->sort(fn (TrainingPlan $a, TrainingPlan $b) => [$a->start_date->format('Y-m-d'), $a->getKey()] <=> [$b->start_date->format('Y-m-d'), $b->getKey()])
            ->values();
        $chosen = PlanPayload::choose($ctx, $after, null);
        if ($chosen === null) {
            return null;
        }

        return $chosen === $mine
            ? ['id' => $draft->existing === null ? null : (int) $draft->existing->getKey(), 'title' => (string) $mine->title, 'this' => true]
            : ['id' => (int) $chosen->getKey(), 'title' => (string) $chosen->title, 'this' => false];
    }
}
