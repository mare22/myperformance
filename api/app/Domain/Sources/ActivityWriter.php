<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Import\ImportReport;
use App\Domain\Import\Upsert;
use App\Domain\Training\ActivityEdits;
use App\Models\Activity;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One activity and its children written atomically, for every source: the
 * importer of Strava's records (Import\Training\ActivityImporter) and Garmin's inbox share it.
 *
 * - The file columns (raw_path, raw_sha256) are not data: new bytes with the same content update
 *   them quietly, count as unchanged and leave derived_at alone.
 * - The athlete's corrections of an indoor session (ActivityEdits) outlive every sync.
 * - Children given as null are left as they are (a record without its detail has none to say);
 *   given as a list they replace what is there. Laps may be given as a closure of the row as
 *   written (after the corrections): a lap's distance, speeds and climb count as measured when
 *   the session's do (ActivityMapper::laps), so a corrected treadmill run keeps its laps' 0 m.
 * - A changed activity gets derived_at null, so mp:derive recomputes it.
 */
final class ActivityWriter
{
    /**
     * @param  array<string, mixed>  $row  the activities row, with raw_path and raw_sha256
     * @param  array<int, array<string, mixed>>|(Closure(array<string, mixed>): array<int, array<string, mixed>>)|null  $laps
     * @param  array<int, array<string, mixed>>|null  $splits
     * @param  array<int, array<string, mixed>>|null  $bestEfforts
     */
    public static function write(User $user, ?int $id, array $row, array|Closure|null $laps, ?array $splits, ?array $bestEfforts, string $importer = 'activities'): ImportReport
    {
        return DB::transaction(function () use ($user, $id, $row, $laps, $splits, $bestEfforts, $importer): ImportReport {
            $local = new ImportReport($importer);
            $file = ['raw_path' => $row['raw_path'], 'raw_sha256' => $row['raw_sha256']];
            unset($row['raw_path'], $row['raw_sha256']);

            $activity = $id === null ? null : Activity::withTrashed()->find($id);
            if ($activity === null) {
                $activity = new Activity;
                $activity->forceFill(['user_id' => $user->getKey()]);
                $row += $file;
            }
            $row = ActivityEdits::overlay($row, $activity->exists ? $activity : null);
            Upsert::save($local, 'activities', $activity, $row);

            if ($laps instanceof Closure) {
                $laps = $laps($row);
            }
            if ($laps !== null) {
                Upsert::children($local, 'laps', $activity->laps(), 'lap_index', $laps);
            }
            if ($splits !== null) {
                Upsert::children($local, 'splits', $activity->splits(), 'split_index', $splits);
            }
            if ($bestEfforts !== null) {
                Upsert::children($local, 'best_efforts', $activity->bestEfforts(), 'effort_index', $bestEfforts);
            }

            $activity->fill($file);
            if ($local->changed() && ! $activity->wasRecentlyCreated) {
                $activity->derived_at = null; // the data changed: mp:derive must recompute it
            }
            if ($activity->isDirty()) {
                $activity->save();
            }

            return $local;
        });
    }
}
