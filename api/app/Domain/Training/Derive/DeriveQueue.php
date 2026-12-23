<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use App\Jobs\DeriveActivityJob;
use App\Jobs\DeriveDailyLoadJob;
use App\Models\User;
use Illuminate\Bus\Batch;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * mp:derive on the queue: one DeriveActivityJob per activity in a batch, then one
 * DeriveDailyLoadJob for the user once every activity job has finished, failed ones included
 * (the curve is rebuilt from whatever metrics exist; a failed job stays in Horizon's failed list
 * and its activity keeps derived_at null, so the next --only-missing run picks it up; a job that
 * gave up on a profile that kept changing queues its activity again itself).
 *
 * An activity whose job is still waiting is not queued again: that job has not read anything
 * yet, and its own batch ends with the daily load. A batch pushes its jobs in bulk, past the
 * dispatcher that takes a unique job's lock, so the lock is taken here, before the batch is
 * made: the batch counts only the jobs that are really pushed, and always finishes.
 */
final class DeriveQueue
{
    /**
     * @param  list<int>  $activityIds  the user's activity ids (Deriver::select)
     * @return array{batch_id: ?string, jobs: int} `jobs`: how many jobs this call put on the
     *                                             queue, the daily load included; 0 when every activity already had one waiting
     */
    public static function dispatch(User|int $user, array $activityIds): array
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        if ($activityIds === []) {
            DeriveDailyLoadJob::dispatch($userId);

            return ['batch_id' => null, 'jobs' => 1];
        }

        $unique = new UniqueLock(app(Cache::class));
        $jobs = [];
        foreach ($activityIds as $id) {
            $job = new DeriveActivityJob($userId, $id);
            if ($unique->acquire($job)) {
                $jobs[] = $job;
            }
        }
        if ($jobs === []) {
            return ['batch_id' => null, 'jobs' => 0];
        }

        try {
            $batch = Bus::batch($jobs)
                ->name("derive user {$userId}")
                ->allowFailures()
                ->finally(function (Batch $batch) use ($userId): void {
                    DeriveDailyLoadJob::dispatch($userId);
                })
                ->dispatch();
        } catch (Throwable $e) {
            // nothing waits for these activities: the next request must be able to queue them
            foreach ($jobs as $job) {
                $unique->release($job);
            }

            throw $e;
        }

        return ['batch_id' => $batch->id, 'jobs' => count($jobs) + 1];
    }
}
