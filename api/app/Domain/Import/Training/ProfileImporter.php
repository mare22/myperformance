<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Domain\Import\Upsert;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\PaceZone;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * config/profile.json -> athlete_profiles (body, HR and pace anchors), hr_zones and pace_zones;
 * config/athlete.md -> athlete_profiles.about_md; raw/athlete.json and raw/athlete_zones.json are
 * copied into the raw store as they are.
 *
 * Zones: profile.json holds one set, meant for the whole history. Zone sets are versioned by
 * valid_from, so the imported set is the user's earliest set, dated on the first activity (or
 * today without any), and a change in profile.json rewrites that set in place. A set made in this
 * app (a later valid_from) is never touched. Pace bounds
 * 0.0 (fastest zone) and 99999 (slowest) are "no limit" and become null.
 *
 * A change to the zones or to a derive anchor (TrainingProfiles::ANCHORS: max, resting and
 * threshold HR, threshold pace, use_gap, sex) marks every activity for a new derive in the same
 * transaction, under the profile lock (derived_at null, counted as activities.derived_at
 * updated). Nothing is derived here: whoever runs the import derives or queues what is missing
 * afterwards (Deriver, DeriveQueue), which recomputes the metrics, zone times and the daily load.
 *
 * week_start, timezone and display.lang are the user's settings in this app (users table) and are
 * not overwritten; a difference is reported. profile.nutrition belongs to the nutrition import.
 * Runs after activities (the zone date comes from the first one).
 */
final class ProfileImporter implements Importer
{
    public const NAME = 'profile';

    /** Pace bound at or above this many s/km is the "open" sentinel (99999). */
    private const PACE_OPEN = 99000.0;

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);

        foreach (['raw/athlete.json' => 'athlete.json', 'raw/athlete_zones.json' => 'athlete_zones.json'] as $from => $to) {
            if (! $context->exists($from)) {
                continue;
            }
            $target = $context->rawPath($user, $to);
            if ($context->sameFile($context->path($from), $target)) {
                $report->unchanged('raw files');
            } else {
                $report->count('raw files', is_file($target) ? 'updated' : 'created');
                $context->copyFile($context->path($from), $target);
            }
        }

        $profile = $context->readJson('config/profile.json');
        $about = $context->readText('config/athlete.md');
        if (! is_array($profile)) {
            $report->warn('config/profile.json: not in the snapshot');
            $profile = null;
        }
        if ($profile === null && $about === null) {
            return $report;
        }

        DB::transaction(function () use ($user, $report, $profile, $about): void {
            TrainingProfiles::lock($user);
            $anchorsChanged = $this->profile($user, $report, $profile ?? [], $about);
            if ($profile !== null) {
                $this->zones($user, $report, $profile);
                $this->compareSettings($user, $report, $profile);
            }
            if ($anchorsChanged || $this->rowsChanged($report, ['hr_zones', 'pace_zones'])) {
                $marked = TrainingProfiles::invalidate($user);
                if ($marked > 0) {
                    $report->updated('activities.derived_at', $marked);
                }
            }
        });

        return $report;
    }

    /**
     * Whether any row of these tables was created, updated or deleted in this report.
     *
     * @param  list<string>  $tables
     */
    private function rowsChanged(ImportReport $report, array $tables): bool
    {
        foreach ($tables as $table) {
            $kinds = $report->counts()[$table] ?? [];
            if (($kinds['created'] ?? 0) + ($kinds['updated'] ?? 0) + ($kinds['deleted'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return bool whether a derive anchor (TrainingProfiles::ANCHORS) was written: the row is new or one of them changed
     */
    private function profile(User $user, ImportReport $report, array $p, ?string $about): bool
    {
        $row = AthleteProfile::query()->first();
        if ($row === null) {
            $row = new AthleteProfile;
            $row->forceFill(['user_id' => $user->getKey()]);
        }
        $hr = is_array($p['hr'] ?? null) ? $p['hr'] : [];
        $pace = is_array($p['pace'] ?? null) ? $p['pace'] : [];

        $attributes = [];
        if ($p !== []) {
            // Read by its first letter, upper-cased, so
            // "female" is F. TRIMP's constant depends on it.
            $sex = is_string($p['sex'] ?? null) && trim($p['sex']) !== ''
                ? strtoupper(mb_substr(trim($p['sex']), 0, 1)) : null;
            $attributes = [
                'birthdate' => $this->date($p['birth_date'] ?? null),
                'birth_year' => $this->intIn($report, 'birth_year', $p['birth_year'] ?? null, 1900, 2100),
                'sex' => in_array($sex, ['M', 'F', 'X'], true) ? $sex : null,
                'height_cm' => $this->floatIn($report, 'height_cm', $p['height_cm'] ?? null, 50, 260),
                'weight_kg' => $this->floatIn($report, 'weight_kg', $p['weight_kg'] ?? null, 20, 400),
                'max_hr' => $this->intIn($report, 'hr.max', $hr['max'] ?? null, 100, 250),
                'resting_hr' => $this->intIn($report, 'hr.resting', $hr['resting'] ?? null, 20, 120),
                'lthr' => $this->intIn($report, 'hr.threshold', $hr['threshold'] ?? null, 80, 240),
                'hr_basis' => $this->str($hr['basis'] ?? null, 32),
                'hr_source_note' => $this->text($hr['_source'] ?? null),
                'threshold_pace_s_per_km' => $this->floatIn($report, 'pace.threshold_s_per_km', $pace['threshold_s_per_km'] ?? null, 60, 1800),
                'pace_basis' => $this->str($pace['basis'] ?? null, 32),
                'pace_use_gap' => array_key_exists('use_gap', $pace) ? (bool) $pace['use_gap'] : true,
                'pace_source_note' => $this->text($pace['_source'] ?? null),
            ];
            if ($sex !== null && $attributes['sex'] === null) {
                $report->warn('profile: sex is not M, F or X (left empty)');
            }
        }
        if ($about !== null && $about !== $row->about_md) {
            $attributes['about_md'] = $about;
            $attributes['about_version'] = (int) $row->about_version + 1;
        }

        Upsert::save($report, 'athlete_profiles', $row, $attributes);

        return $row->wasRecentlyCreated || $row->wasChanged(TrainingProfiles::ANCHORS);
    }

    /** @param  array<string, mixed>  $p */
    private function zones(User $user, ImportReport $report, array $p): void
    {
        $hr = is_array($p['hr']['zones'] ?? null) ? array_values($p['hr']['zones']) : [];
        $pace = is_array($p['pace']['zones'] ?? null) ? array_values($p['pace']['zones']) : [];

        $hrRows = [];
        $top = array_key_last($hr);
        foreach ($hr as $i => $zone) {
            if (! is_array($zone) || ! is_numeric($zone['min'] ?? null)) {
                $report->skipped('hr_zones', 1, 'a zone without a lower bound');

                continue;
            }
            $min = (int) round((float) $zone['min']);
            $max = is_numeric($zone['max'] ?? null) ? (int) round((float) $zone['max']) : null;
            // The top zone's max of null, '' or 0 is "no upper bound".
            if ($i === $top && $max === 0) {
                $max = null;
            }
            if ($min < 0 || ($max !== null && $max <= $min)) {
                $report->skipped('hr_zones', 1, 'a zone whose bounds are out of order');

                continue;
            }
            $hrRows[$i] = [
                'name' => $this->str($zone['name'] ?? null, 16) ?? 'Z'.($i + 1),
                'label' => $this->str($zone['label'] ?? null, 255),
                'min_bpm' => $min,
                'max_bpm' => $max,
            ];
        }

        $paceRows = [];
        foreach ($pace as $i => $zone) {
            if (! is_array($zone)) {
                continue;
            }
            $fast = is_numeric($zone['fast_s_per_km'] ?? null) ? (float) $zone['fast_s_per_km'] : null;
            $slow = is_numeric($zone['slow_s_per_km'] ?? null) ? (float) $zone['slow_s_per_km'] : null;
            $fast = $fast !== null && $fast > 0 && $fast < self::PACE_OPEN ? $fast : null;
            $slow = $slow !== null && $slow > 0 && $slow < self::PACE_OPEN ? $slow : null;
            if ($fast !== null && $slow !== null && $slow <= $fast) {
                $report->skipped('pace_zones', 1, 'a zone whose bounds are out of order');

                continue;
            }
            $pct = is_array($zone['pct_threshold_speed'] ?? null) ? array_values($zone['pct_threshold_speed']) : [];
            $paceRows[$i] = [
                'name' => $this->str($zone['name'] ?? null, 16) ?? 'P'.($i + 1),
                'label' => $this->str($zone['label'] ?? null, 255),
                'fast_s_per_km' => $fast,
                'slow_s_per_km' => $slow,
                'pct_threshold_speed_min' => is_numeric($pct[0] ?? null) ? (float) $pct[0] : null,
                'pct_threshold_speed_max' => is_numeric($pct[1] ?? null) ? (float) $pct[1] : null,
            ];
        }

        $this->zoneSet($user, $report, HrZone::class, 'hr_zones', $hrRows);
        $this->zoneSet($user, $report, PaceZone::class, 'pace_zones', $paceRows);
    }

    /**
     * Write the imported set: the user's earliest one, moved earlier if an activity predates it.
     *
     * @param  class-string<HrZone|PaceZone>  $class
     * @param  array<int, array<string, mixed>>  $rows  keyed by zone_index
     */
    private function zoneSet(User $user, ImportReport $report, string $class, string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $first = Activity::withTrashed()->min('local_date');
        $from = $first !== null ? Carbon::parse($first)->format('Y-m-d') : Carbon::now($user->timezone)->format('Y-m-d');
        $current = $class::query()->min('valid_from');
        $current = $current !== null ? Carbon::parse($current)->format('Y-m-d') : null;
        $validFrom = $current === null ? $from : min($current, $from);

        /** @var array<int, Model> $existing */
        $existing = $current === null ? [] : $class::query()->where('valid_from', $current)->get()->keyBy('zone_index')->all();

        foreach ($rows as $index => $attributes) {
            $zone = $existing[$index] ?? null;
            unset($existing[$index]);
            if ($zone === null) {
                $zone = new $class;
                $zone->forceFill(['user_id' => $user->getKey()]);
            }
            Upsert::save($report, $table, $zone, ['valid_from' => $validFrom, 'zone_index' => $index] + $attributes);
        }
        foreach ($existing as $stale) {
            $stale->delete();
            $report->deleted($table);
        }
    }

    /** @param  array<string, mixed>  $p */
    private function compareSettings(User $user, ImportReport $report, array $p): void
    {
        $week = is_string($p['week_start'] ?? null) ? strtolower($p['week_start']) : null;
        if ($week !== null && $week !== $user->week_start->value) {
            $report->warn('users.week_start differs from profile.week_start (the app setting is kept)');
        }
        $tz = is_string($p['timezone'] ?? null) ? $p['timezone'] : null;
        if ($tz !== null && $tz !== $user->timezone) {
            $report->warn('users.timezone differs from profile.timezone (the app setting is kept)');
        }
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function intIn(ImportReport $report, string $field, mixed $value, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || $value < $min || $value > $max) {
            $report->warn("profile: {$field} is out of range (left empty)");

            return null;
        }

        return (int) round((float) $value);
    }

    private function floatIn(ImportReport $report, string $field, mixed $value, float $min, float $max): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || $value < $min || $value > $max) {
            $report->warn("profile: {$field} is out of range (left empty)");

            return null;
        }

        return (float) $value;
    }

    private function str(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
