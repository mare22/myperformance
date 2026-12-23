<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Models\Activity;
use App\Models\Enums\EntrySource;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A standalone gym session (logged without an activity) and the watch's gym activity of the same
 * day find each other:
 *
 * - The candidates of a session are the user's live activities of a gym sport (Activity::GYM:
 *   WeightTraining, Workout, Crossfit, HIIT, Yoga, Pilates) on the session's local date that no
 *   session points at yet.
 * - Exactly one candidate: that one. Several, and the session has a time: the one whose span
 *   (start - 2 h .. end + 2 h, wall clock) holds the session's time, when exactly one does.
 *   Otherwise none (two candidates means neither); the session detail lists them for the user.
 * - It runs when the session is created (the activity is on file already) and when a gym activity
 *   arrives (the import creates it): then a standalone session whose one candidate is that
 *   activity takes it, and when two sessions would, neither does.
 * - Only sessions written in this app (manual, app, ai) link themselves; an imported session
 *   keeps the link it came with. A session the user unlinked stays unlinked until an
 *   activity arrives.
 */
final class StrengthLinker
{
    private const SLACK_MIN = 120;

    /** Activity::created -> activityArrived, once per process. */
    public static function register(): void
    {
        Activity::created(static function (Activity $activity): void {
            self::activityArrived($activity);
        });
    }

    /**
     * The day's unlinked gym activities a session could be.
     *
     * @return Collection<int, Activity>
     */
    public static function candidates(StrengthSession $session): Collection
    {
        if ($session->local_date === null) {
            return collect();
        }

        return Activity::query()
            ->whereIn('sport_type', Activity::GYM)
            ->where('local_date', $session->local_date->format('Y-m-d'))
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('strength_sessions as s')
                    ->whereColumn('s.activity_id', 'activities.id')
                    ->whereColumn('s.user_id', 'activities.user_id');
            })
            ->orderBy('start_local')->orderBy('id')
            ->get();
    }

    /** Link a standalone session to its one matching activity; the activity, or null. */
    public static function linkSession(StrengthSession $session): ?Activity
    {
        if ($session->activity_id !== null || ! self::linksItself($session)) {
            return null;
        }
        $match = self::pick($session, self::candidates($session));
        if ($match === null) {
            return null;
        }
        $session->activity_id = $match->getKey();
        $session->save();

        return $match;
    }

    /** A new activity: the standalone session of that day whose one match it is takes it. */
    public static function activityArrived(Activity $activity): void
    {
        if (! in_array($activity->sport_type, Activity::GYM, true) || $activity->trashed() || $activity->local_date === null) {
            return;
        }
        try {
            UserScope::actingAs((int) $activity->user_id, function () use ($activity): void {
                // a savepoint: a failure here never spoils the import that created the activity
                DB::transaction(function () use ($activity): void {
                    if (StrengthSession::query()->where('activity_id', $activity->getKey())->exists()) {
                        return;
                    }
                    $sessions = StrengthSession::query()
                        ->whereNull('activity_id')
                        ->where('local_date', $activity->local_date->format('Y-m-d'))
                        ->whereIn('source', [EntrySource::Manual->value, EntrySource::App->value, EntrySource::Ai->value])
                        ->get();
                    $takers = $sessions->filter(function (StrengthSession $s) use ($activity) {
                        $match = self::pick($s, self::candidates($s));

                        return $match !== null && (int) $match->getKey() === (int) $activity->getKey();
                    });
                    if ($takers->count() === 1) {
                        $session = $takers->first();
                        $session->activity_id = $activity->getKey();
                        $session->save();
                    }
                });
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function linksItself(StrengthSession $session): bool
    {
        return in_array($session->source, [EntrySource::Manual, EntrySource::App, EntrySource::Ai], true);
    }

    /** @param  Collection<int, Activity>  $candidates */
    private static function pick(StrengthSession $session, Collection $candidates): ?Activity
    {
        if ($candidates->count() === 1) {
            return $candidates->first();
        }
        if ($candidates->isEmpty() || $session->time === null) {
            return null;
        }
        $at = self::minutes((string) $session->time);
        $fits = $candidates->filter(function (Activity $a) use ($at) {
            if ($a->start_local === null) {
                return false;
            }
            $start = (int) $a->start_local->format('H') * 60 + (int) $a->start_local->format('i');
            $end = $start + (int) round(((int) ($a->elapsed_time_s ?? $a->moving_time_s ?? 0)) / 60);

            return $at >= $start - self::SLACK_MIN && $at <= $end + self::SLACK_MIN;
        });

        return $fits->count() === 1 ? $fits->first() : null;
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)) + [0, 0]);

        return $h * 60 + $m;
    }
}
