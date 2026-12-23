<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Garmin\Fit\FitException;
use App\Domain\Import\ImportException;
use App\Domain\Import\ImportReport;
use App\Domain\Import\ImportRunner;
use App\Domain\Import\Training\RawStore;
use App\Domain\Import\Upsert;
use App\Domain\Sources\ActivityWriter;
use App\Domain\Sources\Contracts\SourceInbox;
use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use JsonException;
use Throwable;

/**
 * Where a Garmin sync puts what Garmin answered before anything is parsed, and how it becomes
 * rows. Raw is the source of truth:
 *
 * - staging `{raw_root}/{user}/garmin-inbox/raw/activities/{id}.json` (`{summary, detail,
 *   fetched}`, a summary merged into the record on file so a re-listed summary keeps its detail)
 *   and `.../fit/{id}.fit` (Garmin's original file; `{id}.none` when there is none);
 * - ingest() copies each into the raw store (`garmin/activities/{id}.json`, `garmin/fit/{id}.fit`),
 *   maps it (GarminMapper, GarminStreams), writes the rows (ActivityWriter) and the stream file in
 *   the app's shape (`garmin/streams/{id}.json.gz`, rebuilt from the FIT whenever needed), and
 *   clears what reached the raw store. A run that dies leaves its files staged for the next.
 *
 * A re-listed summary whose sport, duration or distance changed makes the detail and the file
 * owed again (an edit or a crop in Garmin Connect).
 */
final class GarminInbox implements SourceInbox
{
    public const DIR = 'garmin-inbox';

    public function __construct(private readonly User $user) {}

    public function root(): string
    {
        return RawStore::root().'/'.(int) $this->user->getKey().'/'.self::DIR;
    }

    public function stageSummary(ListedActivity $activity, bool $detailOwed = false): void
    {
        $id = (int) $activity->externalId;
        $record = $this->record($id);
        $record['summary'] = $activity->raw;
        $record['fetched'] = is_array($record['fetched'] ?? null) ? $record['fetched'] : [];
        $record['fetched']['summary'] = self::now();
        if ($detailOwed) {
            unset($record['fetched']['detail']);
        }
        self::write($this->activityPath($id), self::encode($record));
    }

    /** @param  array<string, mixed>  $detail */
    public function stageDetail(string $externalId, array $detail): void
    {
        $id = (int) $externalId;
        $record = $this->record($id);
        $record['detail'] = $detail;
        $record['fetched'] = is_array($record['fetched'] ?? null) ? $record['fetched'] : [];
        $record['fetched']['detail'] = self::now();
        self::write($this->activityPath($id), self::encode($record));
    }

    public function stageFile(string $externalId, RawFile $file): void
    {
        $id = (int) $externalId;
        if ($file->empty || ! is_string($file->payload)) {
            self::write($this->root()."/raw/fit/{$id}.none", self::now());

            return;
        }
        self::write($this->root()."/raw/fit/{$id}.fit", $file->payload);
    }

    public function pending(): bool
    {
        return $this->staged('activities', '*.json') !== [] || $this->staged('fit', '*') !== [];
    }

    /** @return list<ImportReport> */
    public function ingest(): array
    {
        if (! $this->pending()) {
            return [];
        }

        return UserScope::actingAs($this->user, function (): array {
            $reports = [];
            if ($this->staged('activities', '*.json') !== []) {
                $reports[] = $this->ingestActivities();
            }
            if ($this->staged('fit', '*') !== []) {
                $reports[] = $this->ingestFiles();
            }

            return $reports;
        });
    }

    public function discard(): void
    {
        File::deleteDirectory($this->root());
    }

    private function ingestActivities(): ImportReport
    {
        $report = new ImportReport('garmin_activities');
        $mapper = new GarminMapper;
        foreach ($this->staged('activities', '*.json') as $staged) {
            $id = (int) basename($staged, '.json');
            try {
                $record = json_decode((string) file_get_contents($staged), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $report->skipped('activities', 1, 'a staged file that is not valid JSON');
                @unlink($staged);

                continue;
            }
            $row = is_array($record) ? $mapper->activity($record) : null;
            if ($row === null || $row['garmin_activity_id'] !== $id) {
                $report->skipped('activities', 1, 'a record without an id or a start time');
                @unlink($staged);

                continue;
            }
            $relative = "garmin/activities/{$id}.json";
            $sha = self::copy($staged, RawStore::path($this->user, $relative));
            $existing = Activity::withTrashed()->where('garmin_activity_id', $id)->first();
            $changed = $existing !== null && self::reshaped($existing, $row);
            $row['raw_path'] = $relative;
            $row['raw_sha256'] = $sha;
            try {
                $report->merge(ActivityWriter::write($this->user, $existing?->getKey(), $row, null, null, null, 'garmin_activities'));
                if ($changed) {
                    // an edit or a crop in Garmin Connect: the detail and the file again
                    Activity::withTrashed()->whereKey($existing->getKey())->update(['detail_synced_at' => null, 'streams_synced_at' => null]);
                }
            } catch (Throwable $e) {
                report($e);
                $report->skipped('activities', 1, 'a row the database refused: '.ImportRunner::describe($e));

                continue;
            }
            @unlink($staged);
        }

        return $report;
    }

    private function ingestFiles(): ImportReport
    {
        $report = new ImportReport('garmin_files');
        foreach ($this->staged('fit', '*') as $staged) {
            $name = basename($staged);
            $id = (int) $name;
            $activity = Activity::withTrashed()->where('garmin_activity_id', $id)->where('source', 'garmin')->first();
            if ($activity === null) {
                $report->skipped('activity_streams', 1, 'a file whose activity is not imported');

                continue; // stays staged: its summary comes first in the next ingest
            }
            try {
                if (str_ends_with($name, '.none')) {
                    $this->writeStreams($report, $activity, null);
                } else {
                    $relative = "garmin/fit/{$id}.fit";
                    self::copy($staged, RawStore::path($this->user, $relative));
                    $this->writeStreams($report, $activity, (string) file_get_contents(RawStore::path($this->user, $relative)));
                }
            } catch (FitException $e) {
                $report->skipped('activity_streams', 1, 'a FIT file that cannot be read: '.$e->reason);
                // the original stays in the raw store; mark it read so the run does not fetch it forever
                Activity::withTrashed()->whereKey($activity->getKey())->update(['streams_synced_at' => now(), 'streams_available' => false]);
            } catch (Throwable $e) {
                report($e);
                $report->skipped('activity_streams', 1, 'a row the database refused: '.ImportRunner::describe($e));

                continue;
            }
            @unlink($staged);
        }

        return $report;
    }

    /**
     * The FIT file (or none) into the stream file, the activity_streams row, the laps, splits and
     * best efforts and the device name.
     */
    private function writeStreams(ImportReport $report, Activity $activity, ?string $fit): void
    {
        $row = ['sport_type' => (string) $activity->sport_type, 'distance_m' => $activity->distance_m,
            'elevation_gain_m' => $activity->elevation_gain_m, 'utc_offset_s' => $activity->utc_offset_s];
        $data = $fit === null ? (new GarminStreams)->map(RawFile::none(RawFile::FIT), $row)
            : (new GarminStreams)->map(RawFile::fit($fit), $row);
        $payload = $data->payload(self::now());
        $gz = gzencode(self::encode($payload), 6);
        if ($gz === false) {
            throw new ImportException('cannot compress a stream file');
        }
        $id = (int) $activity->garmin_activity_id;
        $relative = "garmin/streams/{$id}.json.gz";
        $path = RawStore::path($this->user, $relative);
        self::write($path, $gz);
        $keys = array_keys($data->channels);
        sort($keys);

        DB::transaction(function () use ($report, $activity, $data, $relative, $path, $keys): void {
            $stream = ActivityStream::query()->where('activity_id', $activity->getKey())->first();
            if ($stream === null) {
                $stream = new ActivityStream;
                $stream->forceFill(['user_id' => $this->user->getKey(), 'activity_id' => $activity->getKey()]);
            }
            Upsert::save($report, 'activity_streams', $stream, [
                'path' => $relative,
                'keys' => $keys,
                'sample_count' => $data->isEmpty() ? null : $data->sampleCount(),
                'is_empty' => $data->isEmpty(),
                'bytes' => (int) filesize($path),
                'sha256' => hash_file('sha256', $path),
                'fetched_at' => now(),
            ]);

            /** @var Activity $model */
            $model = Activity::withTrashed()->findOrFail($activity->getKey());
            $local = new ImportReport('garmin_files');
            Upsert::children($local, 'laps', $model->laps(), 'lap_index', $data->laps);
            Upsert::children($local, 'splits', $model->splits(), 'split_index', $data->splits ?? []);
            Upsert::children($local, 'best_efforts', $model->bestEfforts(), 'effort_index', $data->bestEfforts ?? []);
            $report->merge($local);
            $model->fill(['streams_synced_at' => now(), 'streams_available' => ! $data->isEmpty()]);
            if ($data->deviceName !== null) {
                $model->device_name = $data->deviceName;
            }
            if ($stream->wasRecentlyCreated || $stream->wasChanged() || $local->changed()) {
                $model->derived_at = null; // new samples: everything derived from them is stale
            }
            $model->save();
        });
    }

    /** Whether a re-listed summary changed what the detail and the file describe. */
    private static function reshaped(Activity $existing, array $row): bool
    {
        if ($existing->detail_synced_at === null && $existing->streams_synced_at === null) {
            return false;
        }
        $distance = fn ($v) => $v === null ? null : round((float) $v);

        return $existing->sport_type !== $row['sport_type']
            || $existing->elapsed_time_s !== $row['elapsed_time_s']
            || $distance($existing->distance_m) !== $distance($row['distance_m']);
    }

    /** @return array<string, mixed> the record on file: staged first, else the raw store's */
    private function record(int $id): array
    {
        foreach ([$this->activityPath($id), RawStore::path($this->user, "garmin/activities/{$id}.json")] as $path) {
            if (! is_file($path)) {
                continue;
            }
            try {
                $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (is_array($record)) {
                return $record;
            }
        }

        return [];
    }

    /** @return list<string> */
    private function staged(string $dir, string $pattern): array
    {
        $files = glob($this->root()."/raw/{$dir}/{$pattern}") ?: [];

        return array_values(array_filter($files, fn (string $f) => ! str_contains(basename($f), '.tmp-')));
    }

    private function activityPath(int $id): string
    {
        return $this->root()."/raw/activities/{$id}.json";
    }

    /** Copy into the raw store (only when the bytes differ); returns the file's SHA-256. */
    private static function copy(string $from, string $to): string
    {
        $sha = hash_file('sha256', $from);
        if (! is_file($to) || hash_file('sha256', $to) !== $sha) {
            self::write($to, (string) file_get_contents($from));
        }

        return (string) $sha;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** Atomically: a temp file in the same folder, then rename. */
    private static function write(string $path, string $bytes): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new ImportException('cannot create a Garmin folder in the raw store');
        }
        $tmp = $path.'.tmp-'.getmypid();
        if (@file_put_contents($tmp, $bytes) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new ImportException('cannot write a Garmin file');
        }
    }

    private static function now(): string
    {
        return now('UTC')->format('Y-m-d\TH:i:sP');
    }
}
