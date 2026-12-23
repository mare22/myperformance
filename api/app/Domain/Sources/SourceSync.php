<?php

declare(strict_types=1);

namespace App\Domain\Sources;

use App\Domain\Import\ImportReport;
use App\Domain\Import\ImportRunner;
use App\Domain\Sources\Contracts\ActivityProvider;
use App\Domain\Sources\Contracts\SourceClient;
use App\Domain\Sources\Contracts\SourceInbox;
use App\Domain\Sources\Data\RawFile;
use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\Deriver;
use App\Models\Enums\SourceProvider;
use App\Models\Enums\SyncSource;
use App\Models\Enums\SyncStatus;
use App\Models\Scopes\UserScope;
use App\Models\SourceConnection;
use App\Models\SyncRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One sync run of one user's activity source, recorded in sync_runs (source =
 * the provider). The same steps for every provider:
 *
 * 1. **Listing**: the activities after the newest of the provider's own rows minus the overlap
 *    (edits and deletions there), or the whole history the first time. After a switch nothing
 *    that started at or before the anchor (`import_from`, the newest session of either source
 *    then) is listed or kept: the window never starts before it, and a listing by local date
 *    (Garmin's) is cut at the exact start. So no session comes in twice.
 *    After a complete listing, an own row inside that window the provider no longer lists was
 *    deleted there: it is soft-deleted here (its raw file stays).
 * 2. **Details**: own rows without one, newest first, `detailsPerRun` at a time; a 404 deletes.
 * 3. **Files**: the samples (Strava's streams, Garmin's FIT) the same way, `filesPerRun`.
 *
 * Everything is staged raw first (the provider's SourceInbox), then ingested and derived
 * (Deriver::MISSING on the queue, which ends with the daily load). A spent limit (`rate_limited`)
 * or the run's share (`run_cap`) ends the run "partial" with what it got; the scheduler goes on.
 * One run per user and provider at a time (the provider's cache lock). A connection that stops
 * being live mid-run (a switch) ends it "partial": what was staged and not ingested is discarded.
 */
final class SourceSync
{
    public function __construct(
        private readonly Providers $providers,
        private readonly Deriver $deriver,
    ) {}

    /**
     * @return array{status: string, sync_run_id: ?int, counts: array<string, mixed>, note: ?string}
     *
     * @throws SourceError not_configured, not_connected (before anything is recorded)
     */
    public function run(User $user, SourceProvider $provider, string $mode = 'scheduled'): array
    {
        $adapter = $this->providers->get($provider);
        $adapter->guard($user);

        return UserScope::actingAs($user, function () use ($user, $adapter, $mode): array {
            $connection = self::connection($adapter);
            if ($connection === null) {
                throw $adapter->notConnected();
            }

            $lock = Cache::lock($adapter->lockKey($user), 900);
            if (! $lock->get()) {
                return ['status' => 'already_running', 'sync_run_id' => null, 'counts' => [], 'note' => null];
            }
            try {
                return $this->runLocked($user, $adapter, $connection, $mode);
            } finally {
                $lock->release();
            }
        });
    }

    /**
     * What the backfill still owes for the user in context, with the same rules the phases use.
     *
     * @return array{details: int, streams: int}
     */
    public static function pending(ActivityProvider $adapter): array
    {
        return [
            'details' => $adapter->detailsPending()->count(),
            'streams' => $adapter->filesPending()->count(),
        ];
    }

    /**
     * The backfill's denominators beside pending(): every own row, and those that get samples.
     *
     * @return array{activities: int, streams: int}
     */
    public static function totals(ActivityProvider $adapter): array
    {
        return [
            'activities' => $adapter->listedRows()->count(),
            'streams' => $adapter->filesQuery()->count(),
        ];
    }

    /** The user's live connection to the provider, or null. */
    private static function connection(ActivityProvider $adapter): ?SourceConnection
    {
        $connection = SourceConnection::query()->where('provider', $adapter->provider()->value)->first();

        return $connection !== null && $connection->isLive() ? $connection : null;
    }

    /** @return array{status: string, sync_run_id: int, counts: array<string, mixed>, note: ?string} */
    private function runLocked(User $user, ActivityProvider $adapter, SourceConnection $connection, string $mode): array
    {
        $run = new SyncRun;
        $run->forceFill(['user_id' => $user->getKey()])->fill([
            'source' => SyncSource::from($adapter->provider()->value), 'mode' => $mode, 'status' => SyncStatus::Running, 'started_at' => now(),
        ])->save();

        $limits = $adapter->limits();
        $inbox = $adapter->inbox($user);
        $client = $adapter->client($connection, $limits->maxRequestsPerRun);
        $counts = ['summaries' => 0, 'details' => 0, 'streams' => 0, 'deleted' => 0];
        $reports = [];
        $status = SyncStatus::Ok;
        $note = null;
        $error = null;

        try {
            // what an earlier run fetched but never ingested goes in first
            $reports = array_merge($reports, $inbox->ingest());
            $this->listing($adapter, $client, $inbox, $connection, $counts);
            $this->stillLive($adapter);
            $reports = array_merge($reports, $inbox->ingest());
            $this->details($adapter, $client, $inbox, $counts);
            $this->stillLive($adapter);
            $this->files($adapter, $client, $inbox, $counts);
            $this->stillLive($adapter);
        } catch (SourceError $e) {
            if ($e->errorCode === 'rate_limited') {
                $status = SyncStatus::Partial;
                $note = 'rate_limited ('.($e->extra['window'] ?? 'short').') until '.($e->extra['resumes_at'] ?? '');
            } else {
                $status = in_array($e->errorCode, ['run_cap', 'disconnected'], true) ? SyncStatus::Partial : SyncStatus::Failed;
                $note = $e->errorCode;
                $error = $status === SyncStatus::Partial ? null : $e->errorCode;
            }
        } catch (Throwable $e) {
            report($e);
            $status = SyncStatus::Failed;
            $note = ImportRunner::describe($e);
            $error = 'sync_failed';
        }

        try {
            if ($note === 'disconnected') {
                $inbox->discard();
            } else {
                $reports = array_merge($reports, $inbox->ingest());
            }
        } catch (Throwable $e) {
            report($e);
            $status = SyncStatus::Failed;
            $note = trim(($note ?? '').'; ingest: '.ImportRunner::describe($e), '; ');
        }

        $changed = $counts['deleted'];
        foreach ($reports as $report) {
            foreach ($report->counts() as $kinds) {
                $changed += ($kinds['created'] ?? 0) + ($kinds['updated'] ?? 0) + ($kinds['deleted'] ?? 0);
            }
            if ($report->failed()) {
                $status = $status === SyncStatus::Ok ? SyncStatus::Partial : $status;
            }
        }
        $derive = null;
        if ($changed > 0) {
            $derive = DeriveQueue::dispatch($user, $this->deriver->select($user, Deriver::MISSING));
        }

        $pending = self::pending($adapter);
        $counts += [
            'pending_details' => $pending['details'],
            'pending_streams' => $pending['streams'],
            'rows_changed' => $changed,
            'derive_jobs' => $derive['jobs'] ?? 0,
            'import' => array_map(fn (ImportReport $r) => $r->toArray(), $reports),
            'budget' => $adapter->budgetSnapshot(),
        ];
        $run->fill([
            'status' => $status, 'finished_at' => now(), 'counts' => $counts, 'requests' => $client->requests(), 'note' => $note,
        ])->save();

        $connection->refresh();
        $connection->forceFill($status === SyncStatus::Failed
            ? ['last_error' => $error ?? $connection->last_error, 'last_error_at' => now()]
            : ['last_synced_at' => now(), 'last_error' => null, 'last_error_at' => null])->save();

        Log::info($adapter->label().' sync', ['user_id' => $user->getKey(), 'mode' => $mode, 'status' => $status->value,
            'requests' => $client->requests(), 'rows_changed' => $changed, 'pending' => $pending]);

        return ['status' => $status->value, 'sync_run_id' => (int) $run->getKey(), 'counts' => $counts, 'note' => $note];
    }

    /** @param  array<string, int>  $counts */
    private function listing(ActivityProvider $adapter, SourceClient $client, SourceInbox $inbox, SourceConnection $connection, array &$counts): void
    {
        // the provider's own rows again over the overlap (whole seconds, as Strava's `after` reads them)
        $newest = $adapter->ownRows()->max('start_utc');
        $since = $newest === null ? null
            : CarbonImmutable::createFromTimestampUTC(CarbonImmutable::parse((string) $newest)->subDays($adapter->limits()->overlapDays)->getTimestamp());
        // after a switch: nothing at or before the anchor, ever
        $from = $connection->import_from === null ? null : CarbonImmutable::createFromTimestampUTC($connection->import_from->getTimestamp());
        if ($from !== null && ($since === null || $since->lt($from))) {
            $since = $from;
        }
        // rows waiting for a detail (never fetched, or asked for again): a re-listed summary must not
        // mark the detail on file as fetched again
        $owed = [];
        foreach ($adapter->detailsPending()->get() as $activity) {
            $owed[$adapter->externalIdOf($activity)] = true;
        }

        $listed = [];
        foreach ($client->listSince($since) as $activity) {
            if ($from !== null && $activity->startUtc->lte($from)) {
                continue; // the old source's time (Garmin lists whole local days)
            }
            $listed[$activity->externalId] = true;
            $inbox->stageSummary($activity, isset($owed[$activity->externalId]));
            $counts['summaries']++;
        }

        // the listing finished: anything the app knew inside the window that the provider no longer
        // lists was deleted there
        if ($since === null) {
            return;
        }
        foreach ($adapter->listedRows()->where('start_utc', '>', $since)->get() as $activity) {
            if (! isset($listed[$adapter->externalIdOf($activity)])) {
                $activity->delete();
                $counts['deleted']++;
            }
        }
    }

    /** @param  array<string, int>  $counts */
    private function details(ActivityProvider $adapter, SourceClient $client, SourceInbox $inbox, array &$counts): void
    {
        $todo = $adapter->detailsPending()->orderByDesc('start_utc')->limit($adapter->limits()->detailsPerRun)->get();
        foreach ($todo as $activity) {
            $id = $adapter->externalIdOf($activity);
            $detail = $client->detail($id);
            if ($detail === null) {
                $activity->delete();
                $counts['deleted']++;

                continue;
            }
            $inbox->stageDetail($id, $detail);
            $counts['details']++;
        }
    }

    /** @param  array<string, int>  $counts */
    private function files(ActivityProvider $adapter, SourceClient $client, SourceInbox $inbox, array &$counts): void
    {
        $todo = $adapter->filesPending()->orderByDesc('start_utc')->limit($adapter->limits()->filesPerRun)->get();
        foreach ($todo as $activity) {
            $id = $adapter->externalIdOf($activity);
            $file = $client->file($id);
            $inbox->stageFile($id, $file ?? RawFile::none($adapter->provider() === SourceProvider::Strava ? RawFile::STRAVA_STREAMS : RawFile::FIT));
            $counts['streams']++;
        }
    }

    /** @throws SourceError disconnected, when the connection ended during the run (a switch) */
    private function stillLive(ActivityProvider $adapter): void
    {
        if (self::connection($adapter) === null) {
            throw new SourceError('disconnected', 'The connection ended during the run.');
        }
    }
}
