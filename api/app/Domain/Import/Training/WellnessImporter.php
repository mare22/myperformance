<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Domain\Import\Upsert;
use App\Models\Activity;
use App\Models\Enums\JournalEntryType;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\SessionRpe;
use App\Models\User;
use App\Models\WellnessCheckin;
use Illuminate\Support\Facades\DB;

/**
 * config/journal.json -> its three arrays, never merged:
 *
 * - wellness    -> wellness_checkins, one per local date (sleep_secs -> sleep_s,
 *                  hrv_rmssd -> hrv_rmssd_ms). A value outside the scale is dropped, never clamped.
 * - session_rpe -> session_rpes, one per activity (the Strava id is resolved to the imported
 *                  activity). The fields feeling, vs_plan and tags are dropped; a record
 *                  holding neither a rating nor a note is nothing to import.
 * - entries     -> journal_entries. The file's log has no ids: an entry is addressed by its date
 *                  and its position on that date, kept in import_key as "<date>#<n>". An
 *                  import_key no longer in the file is deleted, unless rows were written under
 *                  the entry in this app (it is kept and reported); entries made in this app
 *                  (import_key null) are never touched.
 *
 * Check-ins and ratings missing from the file are left alone (they may come from this app) and
 * reported. Runs after activities.
 */
final class WellnessImporter implements Importer
{
    public const NAME = 'wellness';

    /** Journal file field -> [column, min, max, integer?]; bounds are the database's checks. */
    private const CHECKIN_FIELDS = [
        'sleep_secs' => ['sleep_s', 1, 86400, true],
        'sleep_quality' => ['sleep_quality', 1, 5, true],
        'fatigue' => ['fatigue', 1, 5, true],
        'soreness' => ['soreness', 1, 5, true],
        'stress' => ['stress', 1, 5, true],
        'mood' => ['mood', 1, 5, true],
        'motivation' => ['motivation', 1, 5, true],
        'resting_hr' => ['resting_hr', 20, 150, true],
        'hrv_rmssd' => ['hrv_rmssd_ms', 0.001, 1000, false],
        'weight_kg' => ['weight_kg', 0.001, 500, false],
    ];

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);
        $journal = $context->readJson('config/journal.json');
        if (! is_array($journal)) {
            $report->warn('config/journal.json: not in the snapshot');

            return $report;
        }

        DB::transaction(function () use ($user, $context, $report, $journal): void {
            $this->checkins($user, $context, $report, $this->records($journal, 'wellness'));
            $this->sessionRpes($user, $context, $report, $this->records($journal, 'session_rpe'));
            $this->entries($user, $context, $report, $this->records($journal, 'entries'));
        });

        return $report;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function checkins(User $user, ImportContext $context, ImportReport $report, array $records): void
    {
        $existing = WellnessCheckin::query()->get()->keyBy(fn (WellnessCheckin $c) => $c->local_date->format('Y-m-d'));
        $seen = [];

        foreach ($records as $record) {
            $date = $this->date($record['date'] ?? null);
            if ($date === null) {
                $report->skipped('wellness_checkins', 1, 'a check-in without a date');

                continue;
            }
            if (isset($seen[$date])) {
                $report->skipped('wellness_checkins', 1, 'a second check-in on the same date');

                continue;
            }
            $seen[$date] = true;

            $row = ['local_date' => $date];
            foreach (self::CHECKIN_FIELDS as $key => [$column, $min, $max, $integer]) {
                $row[$column] = $this->number($report, "wellness_checkins.{$column}", $record[$key] ?? null, $min, $max, $integer);
            }
            $row['flags'] = $this->flags($record['flags'] ?? null);
            $sites = is_array($record['soreness_sites'] ?? null)
                ? array_values(array_filter(array_map(fn ($s) => is_string($s) ? trim($s) : null, $record['soreness_sites']), fn ($s) => $s !== null && $s !== ''))
                : [];
            $row['soreness_sites'] = $sites === [] ? null : $sites;
            $row['note'] = $this->text($record['note'] ?? null);
            $measured = is_array($record['measured_keys'] ?? null) ? array_values(array_filter($record['measured_keys'], 'is_string')) : [];
            $row['measured_keys'] = $measured === [] ? null : array_values(array_unique(array_map(
                fn (string $k) => self::CHECKIN_FIELDS[$k][0] ?? $k, $measured,
            )));

            $model = $existing->get($date);
            if ($model === null) {
                $model = new WellnessCheckin;
                $model->forceFill(['user_id' => $user->getKey()]);
            }
            Upsert::save($report, 'wellness_checkins', $model, $row);
        }

        $orphans = $existing->keys()->reject(fn ($d) => isset($seen[$d]))->count();
        if ($orphans > 0) {
            $report->warn('wellness_checkins: in the database but not in journal.json (left as they are)', $orphans);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function sessionRpes(User $user, ImportContext $context, ImportReport $report, array $records): void
    {
        $activities = Activity::withTrashed()->whereNotNull('strava_id')->get(['id', 'strava_id', 'local_date'])->keyBy('strava_id');
        $existing = SessionRpe::query()->get()->keyBy('activity_id');
        $seen = [];

        foreach ($records as $record) {
            $stravaId = is_numeric($record['activity_id'] ?? null) ? (int) $record['activity_id'] : null;
            $activity = $stravaId === null ? null : $activities->get($stravaId);
            if ($activity === null) {
                $report->skipped('session_rpes', 1, 'a rating whose activity is not imported');

                continue;
            }
            $date = $this->date($record['date'] ?? null) ?? $activity->local_date->format('Y-m-d');
            if (isset($seen[$activity->id])) {
                $report->skipped('session_rpes', 1, 'a second rating of the same activity');

                continue;
            }
            $scale = $record['scale'] ?? 'cr10';
            if ($scale !== SessionRpe::SCALE) {
                $report->skipped('session_rpes', 1, 'a rating on a scale other than CR10');

                continue;
            }
            // Only the writable half of a debrief: rpe and note (other fields are dropped).
            $rpe = $this->number($report, 'session_rpes.rpe', $record['rpe'] ?? null, 0, 10, true);
            $note = $this->text($record['note'] ?? null);
            if ($rpe === null && $note === null) {
                $report->skipped('session_rpes');

                continue;
            }
            $seen[$activity->id] = true;

            $model = $existing->get($activity->id);
            if ($model === null) {
                $model = new SessionRpe;
                $model->forceFill(['user_id' => $user->getKey(), 'activity_id' => $activity->id]);
            }
            Upsert::save($report, 'session_rpes', $model, ['local_date' => $date, 'rpe' => $rpe, 'note' => $note]);
        }

        $orphans = $existing->reject(fn (SessionRpe $r, $id) => isset($seen[$id]))->count();
        if ($orphans > 0) {
            $report->warn('session_rpes: in the database but not in journal.json (left as they are)', $orphans);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function entries(User $user, ImportContext $context, ImportReport $report, array $records): void
    {
        $existing = JournalEntry::query()->whereNotNull('import_key')->get()->keyBy('import_key');
        $perDate = [];
        $seen = [];

        foreach ($records as $record) {
            $date = $this->date($record['date'] ?? null);
            if ($date === null) {
                $report->skipped('journal_entries', 1, 'an entry without a date');

                continue;
            }
            // The position counts every entry on the date, imported or not.
            $n = $perDate[$date] = ($perDate[$date] ?? -1) + 1;
            $key = "{$date}#{$n}";
            $seen[$key] = true;

            $type = is_string($record['type'] ?? null) ? strtolower($record['type']) : 'note';
            if (! in_array($type, JournalEntryType::values(), true)) {
                $report->warn('journal_entries: a type outside injury, illness, note, weight (read as note)');
                $type = 'note';
            }
            $severity = $record['severity'] ?? null;
            $severity = is_numeric($severity) && $severity >= 1 && $severity <= 5 ? (int) $severity : null;
            if (($record['severity'] ?? null) !== null && $severity === null) {
                $report->warn('journal_entries: a severity outside 1-5 (left empty)');
            }

            $row = [
                'import_key' => $key,
                'local_date' => $date,
                'type' => $type,
                'area' => $this->str($record['area'] ?? null, 64),
                'label' => $this->str($record['label'] ?? null, 255),
                'severity' => $severity,
                'note' => $this->text($record['note'] ?? null),
                'value' => is_numeric($record['value'] ?? null) ? (float) $record['value'] : null,
                'resolved' => (bool) ($record['resolved'] ?? false),
                'resolved_on' => $this->date($record['resolved_on'] ?? null),
                'affects_running' => array_key_exists('affects_running', $record) && $record['affects_running'] !== null
                    ? (bool) $record['affects_running'] : null,
            ];

            $model = $existing->get($key);
            if ($model === null) {
                $model = new JournalEntry;
                $model->forceFill(['user_id' => $user->getKey()]);
            }
            Upsert::save($report, 'journal_entries', $model, $row);
        }

        // An entry the athlete went on writing under is theirs now: deleting it would take its
        // rows along, so it stays and the report says so.
        $stale = $existing->reject(fn (JournalEntry $entry, $key) => isset($seen[$key]));
        $continued = $stale->isEmpty() ? [] : JournalFollowup::query()->whereIn('journal_entry_id', $stale->modelKeys())
            ->distinct()->pluck('journal_entry_id')->all();
        foreach ($stale as $entry) {
            if (in_array($entry->getKey(), $continued, true)) {
                $report->warn('journal_entries: no longer in journal.json, kept because rows were written under it in the app');

                continue;
            }
            $entry->delete();
            $report->deleted('journal_entries');
        }
    }

    /**
     * @param  array<string, mixed>  $journal
     * @return list<array<string, mixed>>
     */
    private function records(array $journal, string $key): array
    {
        return is_array($journal[$key] ?? null) ? array_values(array_filter($journal[$key], 'is_array')) : [];
    }

    /** Known flags only, as booleans; null when none is set either way. */
    private function flags(mixed $flags): ?array
    {
        if (! is_array($flags)) {
            return null;
        }
        if (array_is_list($flags)) {
            // A list of the flags that are on is accepted too.
            $flags = array_fill_keys(array_filter($flags, 'is_string'), true);
        }
        $out = [];
        foreach (WellnessCheckin::FLAGS as $flag) {
            if (array_key_exists($flag, $flags) && $flags[$flag] !== null) {
                $out[$flag] = (bool) $flags[$flag];
            }
        }

        return $out === [] ? null : $out;
    }

    private function number(ImportReport $report, string $field, mixed $value, int|float $min, int|float $max, bool $integer): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || $value < $min || $value > $max) {
            $report->warn("{$field}: a value outside its scale (left empty)");

            return null;
        }

        return $integer ? (int) round((float) $value) : (float) $value;
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function str(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }

    /** The user's own words, kept exactly. */
    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
