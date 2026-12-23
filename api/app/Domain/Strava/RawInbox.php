<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportException;
use App\Domain\Import\ImportReport;
use App\Domain\Import\Training\ActivityImporter;
use App\Domain\Import\Training\RawStore;
use App\Domain\Import\Training\StreamImporter;
use App\Domain\Sources\Contracts\SourceInbox;
use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Support\Facades\File;
use JsonException;

/**
 * Where a sync puts what Strava answered before anything is parsed, and how it reaches the
 * database: through the very importers a snapshot import uses, so a synced activity and an
 * imported one are the same rows, the same raw files and the same derive.
 *
 * Responses are written to a staging folder inside the user's raw store,
 * `{raw_root}/{user}/strava-inbox/raw/{activities/{id}.json, streams/{id}.json.gz}`, in the
 * import snapshot's own layout and record shapes (`{summary, detail, fetched}`; streams as
 * gzipped `{streams, fetched, empty}`). ingest() then runs ActivityImporter
 * and StreamImporter over that folder (ImportContext `partial`), which copy each file into the
 * raw store (`activities/{id}.json`, `streams/{id}.json.gz`; atomically, byte for byte) and upsert
 * the rows; a staged file is deleted once the raw store holds its bytes. A run that dies before
 * ingest leaves its files staged, and the next run ingests them first: nothing fetched is lost.
 *
 * A summary or a detail is merged into the record already on file (staged, else in the raw
 * store), so a re-listed summary keeps the detail fetched before,
 * except its fetch time when the detail is owed again (summary()).
 */
final class RawInbox implements SourceInbox
{
    public const DIR = 'strava-inbox';

    public function __construct(private readonly User $user) {}

    public function root(): string
    {
        return RawStore::root().'/'.(int) $this->user->getKey().'/'.self::DIR;
    }

    /**
     * Merge a listed summary into the record on file. `$detailOwed`: the activity's row waits for
     * its detail (a webhook update cleared detail_synced_at to have it fetched again). The detail
     * the record still holds is then stale, so the merged record no longer says when a detail was
     * fetched: re-ingesting it (the new summary changes the file) leaves detail_synced_at null
     * until the new detail arrives, instead of restoring the old fetch time and cancelling the
     * refetch. The stale detail's figures stay in the record until then.
     *
     * @param  array<string, mixed>  $summary
     */
    public function summary(int $id, array $summary, bool $detailOwed = false): void
    {
        $record = $this->record($id);
        $record['summary'] = $summary;
        $record['fetched'] = is_array($record['fetched'] ?? null) ? $record['fetched'] : [];
        $record['fetched']['summary'] = self::now();
        if ($detailOwed) {
            unset($record['fetched']['detail']);
        }
        $this->write($this->activityPath($id), $this->encode($record));
    }

    /** @param  array<string, mixed>  $detail */
    public function detail(int $id, array $detail): void
    {
        $record = $this->record($id);
        $record['detail'] = $detail;
        $record['fetched'] = is_array($record['fetched'] ?? null) ? $record['fetched'] : [];
        $record['fetched']['detail'] = self::now();
        $this->write($this->activityPath($id), $this->encode($record));
    }

    /** @param  array<string, mixed>|null  $streams  null or [] = Strava had none */
    public function streams(int $id, ?array $streams): void
    {
        $payload = ['streams' => $streams === null || $streams === [] ? new \stdClass : $streams, 'fetched' => self::now(), 'empty' => $streams === null || $streams === []];
        $gz = gzencode($this->encode($payload), 6);
        if ($gz === false) {
            throw new ImportException('cannot compress a stream file');
        }
        $this->write($this->root()."/raw/streams/{$id}.json.gz", $gz);
    }

    public function stageSummary(ListedActivity $activity, bool $detailOwed = false): void
    {
        $this->summary((int) $activity->externalId, $activity->raw, $detailOwed);
    }

    /** @param  array<string, mixed>  $detail */
    public function stageDetail(string $externalId, array $detail): void
    {
        $this->detail((int) $externalId, $detail);
    }

    public function stageFile(string $externalId, RawFile $file): void
    {
        $this->streams((int) $externalId, is_array($file->payload) ? $file->payload : null);
    }

    /** Forget what is staged and never reached the raw store (the connection ended mid-run). */
    public function discard(): void
    {
        File::deleteDirectory($this->root());
    }

    /** Whether anything waits to be ingested. */
    public function pending(): bool
    {
        return (glob($this->root().'/raw/activities/*.json') ?: []) !== []
            || (glob($this->root().'/raw/streams/*.json.gz') ?: []) !== [];
    }

    /**
     * Import what is staged (activities first, then streams), as the user, and clear the staged
     * files that reached the raw store.
     *
     * @return list<ImportReport>
     */
    public function ingest(): array
    {
        if (! $this->pending()) {
            return [];
        }
        $context = new ImportContext($this->root(), RawStore::root(), partial: true);
        $reports = UserScope::actingAs($this->user, function () use ($context): array {
            $reports = [];
            if ($context->files('raw/activities', '*.json') !== []) {
                $reports[] = app(ActivityImporter::class)->import($this->user, $context);
            }
            if ($context->files('raw/streams', '*.json.gz') !== []) {
                $reports[] = app(StreamImporter::class)->import($this->user, $context);
            }

            return $reports;
        });

        foreach (['activities' => '*.json', 'streams' => '*.json.gz'] as $dir => $pattern) {
            foreach ($context->files("raw/{$dir}", $pattern) as $staged) {
                $target = $context->rawPath($this->user, $dir.'/'.basename($staged));
                if ($context->sameFile($staged, $target)) {
                    @unlink($staged);
                }
            }
        }

        return $reports;
    }

    /** @return array<string, mixed> the record on file: staged first, else the raw store's */
    private function record(int $id): array
    {
        foreach ([$this->activityPath($id), RawStore::path($this->user, "activities/{$id}.json")] as $path) {
            if (! is_file($path)) {
                continue;
            }
            try {
                $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue; // a broken file is replaced by what Strava says now
            }
            if (is_array($record)) {
                return $record;
            }
        }

        return [];
    }

    private function activityPath(int $id): string
    {
        return $this->root()."/raw/activities/{$id}.json";
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** Atomically: a temp file in the same folder, then rename. */
    private function write(string $path, string $bytes): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new ImportException('cannot create the Strava staging folder');
        }
        $tmp = $path.'.tmp-'.getmypid();
        if (@file_put_contents($tmp, $bytes) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new ImportException('cannot write a staged Strava file');
        }
    }

    private static function now(): string
    {
        return now('UTC')->format('Y-m-d\TH:i:sP');
    }
}
