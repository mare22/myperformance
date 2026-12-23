<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportContext;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportReport;
use App\Domain\Import\ImportRunner;
use App\Domain\Import\Upsert;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * raw/streams/<strava id>.json.gz -> the raw store (copied byte for byte) and one activity_streams
 * row saying what the file holds: the stream keys, the sample count, whether Strava answered with
 * nothing. The activity gets streams_synced_at and streams_available; an activity
 * without a stream file keeps streams_available null (never fetched).
 *
 * Runs after activities: a stream whose activity is not in the database is skipped.
 */
final class StreamImporter implements Importer
{
    public const NAME = 'streams';

    public function name(): string
    {
        return self::NAME;
    }

    public function import(User $user, ImportContext $context): ImportReport
    {
        $report = new ImportReport(self::NAME);
        $files = $context->files('raw/streams', '*.json.gz');
        if ($files === []) {
            $report->warn('raw/streams: no stream files in the snapshot');

            return $report;
        }

        /** @var array<int, array{id: int, local_date: string}> $activities */
        $activities = Activity::withTrashed()->whereNotNull('strava_id')->get(['id', 'strava_id', 'local_date'])
            ->mapWithKeys(fn (Activity $a) => [(int) $a->strava_id => ['id' => (int) $a->id, 'local_date' => $a->local_date->format('Y-m-d')]])
            ->all();
        $known = ActivityStream::query()->get(['id', 'activity_id', 'sha256'])->keyBy('activity_id');

        foreach ($files as $path) {
            $stem = basename($path, '.json.gz');
            if (! ctype_digit($stem)) {
                $report->skipped('activity_streams', 1, 'a file whose name is not a Strava id');

                continue;
            }
            $activity = $activities[(int) $stem] ?? null;
            if ($activity === null) {
                $report->skipped('activity_streams', 1, 'a stream whose activity is not imported');

                continue;
            }

            $relative = "streams/{$stem}.json.gz";
            $target = $context->rawPath($user, $relative);
            $sha = hash_file('sha256', $path);
            $existing = $known->get($activity['id']);

            if ($existing !== null && $existing->sha256 === $sha && $context->sameFile($path, $target, $sha)) {
                $report->unchanged('activity_streams');

                continue;
            }

            $summary = $this->summarize($path);
            if ($summary === null) {
                $report->skipped('activity_streams', 1, 'a stream file that is not gzipped JSON');

                continue;
            }

            $context->copyFile($path, $target, $sha);

            try {
                $this->write($report, $user, $activity, $existing?->getKey(), $relative, $path, $sha, $summary);
            } catch (QueryException $e) {
                report($e);
                $report->skipped('activity_streams', 1, 'a row the database refused: '.ImportRunner::describe($e));
            }
        }

        return $report;
    }

    /**
     * @param  array{id: int, local_date: string}  $activity
     * @param  array{keys: list<string>, sample_count: ?int, is_empty: bool, fetched_at: ?CarbonImmutable}  $summary
     */
    private function write(ImportReport $report, User $user, array $activity, ?int $streamId, string $relative, string $path, string $sha, array $summary): void
    {
        DB::transaction(function () use ($report, $user, $activity, $streamId, $relative, $path, $sha, $summary): void {
            $stream = $streamId === null ? null : ActivityStream::query()->find($streamId);
            if ($stream === null) {
                $stream = new ActivityStream;
                $stream->forceFill(['user_id' => $user->getKey(), 'activity_id' => $activity['id']]);
            }
            Upsert::save($report, 'activity_streams', $stream, [
                'path' => $relative,
                'keys' => $summary['keys'],
                'sample_count' => $summary['sample_count'],
                'is_empty' => $summary['is_empty'],
                'bytes' => (int) filesize($path),
                'sha256' => $sha,
                'fetched_at' => $summary['fetched_at'],
            ]);

            $model = Activity::withTrashed()->find($activity['id']);
            $model->fill([
                'streams_synced_at' => $summary['fetched_at'] ?? $model->streams_synced_at ?? now(),
                'streams_available' => ! $summary['is_empty'],
            ]);
            if ($stream->wasRecentlyCreated || $stream->wasChanged()) {
                // New samples: everything derived from the streams is stale.
                $model->derived_at = null;
            }
            $model->save();
        });
    }

    /**
     * What a stream file holds, without keeping the samples.
     *
     * @return array{keys: list<string>, sample_count: ?int, is_empty: bool, fetched_at: ?CarbonImmutable}|null
     */
    private function summarize(string $path): ?array
    {
        $raw = @file_get_contents($path);
        $json = $raw === false ? false : @gzdecode($raw);
        if ($json === false) {
            return null;
        }
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        unset($raw, $json);
        if (! is_array($payload)) {
            return null;
        }

        $streams = is_array($payload['streams'] ?? null) ? $payload['streams'] : [];
        $counts = [];
        foreach ($streams as $key => $stream) {
            $data = is_array($stream) && array_key_exists('data', $stream) ? $stream['data'] : $stream;
            if (is_array($data)) {
                $counts[(string) $key] = count($data);
            }
        }
        $keys = array_keys($counts);
        sort($keys);

        $fetched = null;
        if (is_string($payload['fetched'] ?? null)) {
            try {
                $fetched = CarbonImmutable::parse($payload['fetched'])->utc();
            } catch (Throwable) {
                $fetched = null;
            }
        }

        return [
            'keys' => $keys,
            'sample_count' => $counts['time'] ?? ($counts === [] ? null : max($counts)),
            'is_empty' => (bool) ($payload['empty'] ?? false) || $counts === [],
            'fetched_at' => $fetched,
        ];
    }
}
