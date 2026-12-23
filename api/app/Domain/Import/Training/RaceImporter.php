<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Domain\Import\Upsert;
use App\Models\Activity;
use App\Models\Enums\RacePriority;
use App\Models\Enums\RaceStatus;
use App\Models\Race;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * config/races.json -> races, keyed by the file's own id (races.slug). distance_km and lap_km become
 * metres, goal.time ("H:MM:SS") seconds; strava_activity_id is linked to the imported activity
 * when there is one. A backyard race keeps format "backyard": it has no predictable finish.
 *
 * A race in the database that is not in races.json is left alone (it may have been made in this
 * app) and reported. Runs after activities.
 */
final class RaceImporter implements Importer
{
    public const NAME = 'races';

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);
        $payload = $context->readJson('config/races.json');
        if (! is_array($payload)) {
            $report->warn('config/races.json: not in the snapshot');

            return $report;
        }
        $races = is_array($payload['races'] ?? null) ? $payload['races'] : (array_is_list($payload) ? $payload : []);

        $existing = Race::query()->get()->keyBy('slug');
        $seen = [];

        foreach ($races as $race) {
            if (! is_array($race)) {
                continue;
            }
            $row = $this->row($report, $race);
            if ($row === null) {
                continue;
            }
            if (isset($seen[$row['slug']])) {
                $report->skipped('races', 1, 'a second race with the same id');

                continue;
            }
            $seen[$row['slug']] = true;

            $model = $existing->get($row['slug']);
            if ($model === null) {
                $model = new Race;
                $model->forceFill(['user_id' => $user->getKey()]);
            }
            Upsert::save($report, 'races', $model, $row);
        }

        $orphans = $existing->keys()->reject(fn ($slug) => isset($seen[$slug]))->count();
        if ($orphans > 0) {
            $report->warn('races: in the database but not in races.json (left as they are)', $orphans);
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $race
     * @return array<string, mixed>|null
     */
    private function row(ImportReport $report, array $race): ?array
    {
        $name = is_string($race['name'] ?? null) && trim($race['name']) !== '' ? $race['name'] : null;
        $date = is_string($race['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $race['date']) ? $race['date'] : null;
        if ($name === null || $date === null) {
            $report->skipped('races', 1, 'a race without a name or a date');

            return null;
        }
        $slug = is_string($race['id'] ?? null) && trim($race['id']) !== '' ? $race['id'] : Str::slug($name.'-'.$date);
        $goal = is_array($race['goal'] ?? null) ? $race['goal'] : [];

        $priority = is_string($race['priority'] ?? null) ? strtoupper($race['priority']) : null;
        if ($priority !== null && ! in_array($priority, RacePriority::values(), true)) {
            $report->warn('races: a priority that is not A, B or C (left empty)');
            $priority = null;
        }
        $status = is_string($race['status'] ?? null) ? strtolower($race['status']) : 'planned';
        if (! in_array($status, RaceStatus::values(), true)) {
            $report->warn('races: an unknown status (read as planned)');
            $status = 'planned';
        }
        $format = is_string($race['format'] ?? null) && $race['format'] !== '' ? strtolower($race['format']) : null;
        if ($format !== null && $format !== 'backyard') {
            $report->warn('races: an unknown format (read as a normal race)');
            $format = null;
        }

        $stravaId = is_numeric($race['strava_activity_id'] ?? null) ? (int) $race['strava_activity_id'] : null;
        $activityId = $stravaId === null ? null : Activity::query()->where('strava_id', $stravaId)->value('id');
        if ($stravaId !== null && $activityId === null) {
            $report->warn('races: a result activity that is not imported (linked by Strava id only)');
        }

        $goalLaps = $race['goal_laps'] ?? $goal['laps'] ?? null;

        return [
            'slug' => mb_substr($slug, 0, 96),
            'name' => $name,
            'local_date' => $date,
            'start_time' => $this->time($race['start_time'] ?? null),
            'sport_type' => is_string($race['sport_type'] ?? null) && $race['sport_type'] !== '' ? $race['sport_type'] : null,
            'format' => $format,
            'distance_m' => $this->metres($race['distance_km'] ?? null),
            'elevation_gain_m' => is_numeric($race['elevation_gain_m'] ?? null) ? (float) $race['elevation_gain_m'] : null,
            'lap_distance_m' => $this->metres($race['lap_km'] ?? null),
            'goal_laps' => is_numeric($goalLaps) ? (int) $goalLaps : null,
            'goal_time_s' => $this->duration($goal['time'] ?? null),
            'goal_note' => is_string($goal['note'] ?? null) && trim($goal['note']) !== '' ? $goal['note'] : null,
            'priority' => $priority,
            'status' => $status,
            'strava_activity_id' => $stravaId,
            'activity_id' => $activityId,
            'notes' => is_string($race['notes'] ?? null) && trim($race['notes']) !== '' ? $race['notes'] : null,
        ];
    }

    private function metres(mixed $km): ?float
    {
        return is_numeric($km) && (float) $km > 0 ? round((float) $km * 1000, 3) : null;
    }

    /** "H:MM:SS" or "MM:SS" -> seconds. */
    private function duration(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (! is_string($value) || ! preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{2})$/', trim($value), $m)) {
            return null;
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
    }

    /** "09:00" -> "09:00:00" (the form Postgres gives back, so a re-run is not a change). */
    private function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($value), $m)) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
    }
}
