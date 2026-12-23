<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\Deriver;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Models\User;
use Throwable;

/**
 * What a change of the anchors or of a zone set does to the derived training data: the
 * activities it judges are marked for a new derive in the writer's own transaction (mark), and
 * once that is committed the derive of everything missing is queued, as a sync does after new
 * activities (queue): one job per activity, then the daily load.
 */
final class Rederive
{
    /**
     * Call inside the transaction that wrote the change.
     *
     * @param  string|null  $from  only activities on or after this local date; null for all
     * @return int how many activities were marked
     */
    public static function mark(User $user, ?string $from = null): int
    {
        return TrainingProfiles::invalidate($user, $from);
    }

    /**
     * Call after the commit. The marks are what matters: when the queue cannot be reached the
     * save still stands, and the next sync's derive of what is missing recomputes them.
     *
     * @return array{activities: int, queued: bool} `queued`: the derive of everything missing
     *                                              is on the queue, in jobs this call queued or in ones that were already waiting
     */
    public static function queue(User $user, int $marked): array
    {
        if ($marked === 0) {
            return ['activities' => 0, 'queued' => false];
        }
        try {
            DeriveQueue::dispatch($user, app(Deriver::class)->select($user, Deriver::MISSING));
        } catch (Throwable $e) {
            report($e);

            return ['activities' => $marked, 'queued' => false];
        }

        return ['activities' => $marked, 'queued' => true];
    }
}
