<?php

namespace App\Jobs;

use App\Domain\Training\Derive\ActivityDeriver;
use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\ProfileChanged;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Models\Activity;
use App\Models\Scopes\UserScope;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Derive one activity (metrics, zone time, track) for its owner. Part of the batch
 * App\Domain\Training\Derive\DeriveQueue dispatches; that batch ends with DeriveDailyLoadJob, so
 * this job never touches the daily load itself. An activity that is gone or soft-deleted by the
 * time the job runs is skipped.
 *
 * Unique per user and activity until it starts: a second request while one waits is the same
 * work and is dropped (DeriveQueue takes the lock, since a batch does not), but one made while
 * it runs is queued, because the profile or the activity may have changed after this job read
 * them. The profile is read when the job starts, and ActivityDeriver stores nothing computed
 * from a profile that is no longer in force. When it gives up because the profile kept changing
 * (ProfileChanged), the job ends and queues the activity again: no save may have marked it (it
 * was missing already), so nothing else would.
 */
class DeriveActivityJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Batchable, Queueable;

    /** A big activity takes about two seconds; well inside the queue's retry_after. */
    public int $timeout = 60;

    /**
     * Seconds the uniqueness lock lives when the job has not started by then. A job that waits
     * longer (behind a batch of a few thousand activities) can be queued a second time, and a
     * job lost with the queue stops standing in the way: a duplicate only costs time.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $userId,
        public readonly int $activityId,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->userId}:{$this->activityId}";
    }

    public function handle(ActivityDeriver $deriver): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        try {
            UserScope::actingAs($this->userId, function () use ($deriver): void {
                $activity = Activity::forUser($this->userId)->with('stream')->find($this->activityId);
                if ($activity === null) {
                    return;
                }
                $profile = TrainingProfiles::for($this->userId)->on($activity->local_date->format('Y-m-d'));
                $deriver->derive($activity, $profile);
            });
        } catch (ProfileChanged) {
            // This job's lock was released when it started, so the new job is accepted (or one
            // already waits). Each job computes ATTEMPTS times at most, so this goes on only
            // while the profile keeps being saved.
            Log::info('Derive queued again: the profile kept changing', ['user_id' => $this->userId, 'activity_id' => $this->activityId]);
            DeriveQueue::dispatch($this->userId, [$this->activityId]);
        }
    }
}
