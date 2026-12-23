<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Domain\Import\ImportRunner;
use App\Domain\Sources\ActivityWriter;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\QueryException;
use JsonException;

/**
 * raw/activities/<strava id>.json -> the raw store (copied byte for byte, the source of truth)
 * and activities, laps, splits (metric) and best_efforts.
 *
 * Incremental: a file whose SHA-256 equals activities.raw_sha256, with its copy in place, is not
 * read again. A changed activity gets derived_at null, so mp:derive
 * knows to recompute it. An activity whose file is gone from the folder is left as it is.
 */
final class ActivityImporter implements Importer
{
    public const NAME = 'activities';

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);
        $files = $context->files('raw/activities', '*.json');
        if ($files === []) {
            $report->warn('raw/activities: no activity files in the snapshot');

            return $report;
        }

        $known = Activity::withTrashed()->get(['id', 'strava_id', 'raw_sha256'])->keyBy('strava_id');
        $seen = [];

        foreach ($files as $path) {
            $stem = basename($path, '.json');
            if (! ctype_digit($stem)) {
                $report->skipped('activities', 1, 'a file whose name is not a Strava id');

                continue;
            }
            $stravaId = (int) $stem;
            $seen[$stravaId] = true;
            $relative = "activities/{$stem}.json";
            $target = $context->rawPath($user, $relative);
            $sha = hash_file('sha256', $path);
            $existing = $known->get($stravaId);

            if ($existing !== null && $existing->raw_sha256 === $sha && $context->sameFile($path, $target, $sha)) {
                $report->unchanged('activities');

                continue;
            }

            try {
                $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $report->skipped('activities', 1, 'a file that is not valid JSON');

                continue;
            }
            $row = is_array($record) ? ActivityMapper::activity($record) : null;
            if ($row === null) {
                $report->skipped('activities', 1, 'a record without an id or a start time');

                continue;
            }
            if ($row['strava_id'] !== $stravaId) {
                $report->skipped('activities', 1, 'a file whose name and id disagree');

                continue;
            }

            // Raw first: the row points at a file that is already in place.
            $context->copyFile($path, $target, $sha);

            $row['raw_path'] = $relative;
            $row['raw_sha256'] = $sha;
            try {
                $report->merge($this->write($user, $existing?->getKey(), $row, $record));
            } catch (QueryException $e) {
                report($e);
                $report->skipped('activities', 1, 'a row the database refused: '.ImportRunner::describe($e));
            }
        }

        // A partial source (the Strava sync's staging folder) holds only what it fetched: an
        // absent file is no news, and its deletions come from Strava itself (App\Domain\Strava).
        if ($context->partial) {
            return $report;
        }

        $orphans = $known->keys()->reject(fn ($id) => isset($seen[$id]))->count();
        if ($orphans > 0) {
            $report->warn('activities: in the database but not in raw/activities (left as they are)', $orphans);
        }

        return $report;
    }

    /**
     * One activity and its children, atomically (Sources\ActivityWriter, shared with Garmin's
     * import). A record without its detail fetch has no laps, splits or efforts yet: those the
     * database already holds stay.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $record
     */
    private function write(User $user, ?int $id, array $row, array $record): ImportReport
    {
        $detail = ! empty($record['detail']);

        return ActivityWriter::write(
            $user,
            $id,
            $row,
            // laps from the row as written: the athlete's corrections decide what a lap measured
            $detail ? fn (array $written): array => ActivityMapper::laps($record, $written) : null,
            $detail ? ActivityMapper::splits($record) : null,
            $detail ? ActivityMapper::bestEfforts($record) : null,
            self::NAME,
        );
    }
}
