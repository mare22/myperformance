<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use App\Models\Activity;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * mp:derive for one user: choose the activities (every one, the ones missing an output, or named
 * ones), derive each (ActivityDeriver), then rebuild the daily load (DailyLoads).
 *
 * "Missing" means missing an output, not a row: derived_at null, no metrics
 * row, no track row, or metrics from an older FORMULA_VERSION. The import clears derived_at when
 * an activity's data or streams change, and on every activity when the zones or the HR/pace
 * anchors change (ProfileImporter, TrainingProfiles::invalidate()); anything else that edits
 * zones or anchors calls TrainingProfiles::invalidate() too, since nothing here compares them.
 *
 * Soft-deleted activities are never derived; their rows stay until a hard delete, and the daily
 * load leaves them out.
 */
final class Deriver
{
    public const ALL = 'all';

    public const MISSING = 'missing';

    public function __construct(
        private readonly ActivityDeriver $activities,
        private readonly DailyLoads $dailyLoads,
    ) {}

    /**
     * The activity ids to derive, newest first.
     *
     * @param  list<int>|null  $only  activity ids (already resolved for this user) or null for $mode
     * @return list<int>
     */
    public function select(User $user, string $mode, ?array $only = null): array
    {
        $query = Activity::forUser($user)->select('activities.id');
        if ($only !== null) {
            $query->whereIn('activities.id', $only === [] ? [0] : $only);
        }
        if ($mode === self::MISSING) {
            $query->where(function (Builder $q): void {
                $q->whereNull('activities.derived_at')
                    ->orWhereNotExists(fn ($s) => $s->selectRaw('1')->from('activity_metrics as m')
                        ->whereColumn('m.activity_id', 'activities.id')
                        ->where('m.formula_version', ActivityDeriver::FORMULA_VERSION))
                    ->orWhereNotExists(fn ($s) => $s->selectRaw('1')->from('activity_tracks as t')
                        ->whereColumn('t.activity_id', 'activities.id'));
            });
        }

        return $query->orderByDesc('activities.start_utc')->orderByDesc('activities.id')
            ->pluck('activities.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Activity ids from what a person typed: our ids or Strava ids, this user's only.
     *
     * @param  list<string>  $values
     * @return array{found: list<int>, unknown: list<string>}
     */
    public function resolve(User $user, array $values): array
    {
        $found = [];
        $unknown = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '' || ! ctype_digit($value)) {
                $unknown[] = $value;

                continue;
            }
            $id = Activity::forUser($user)->whereKey((int) $value)->value('id')
                ?? Activity::forUser($user)->where('strava_id', (int) $value)->value('id');
            if ($id === null) {
                $unknown[] = $value;
            } else {
                $found[] = (int) $id;
            }
        }

        return ['found' => array_values(array_unique($found)), 'unknown' => $unknown];
    }

    /**
     * Derive these activities and rebuild the daily load. One activity that cannot be read (a
     * corrupt raw file), or whose profile kept changing while it was computed, is counted as
     * failed and the rest go on.
     *
     * @param  list<int>  $activityIds
     * @param  (Closure(int $done, int $total): void)|null  $progress
     * @return array{activities: int, with_streams: int, with_hr_zones: int, with_track: int, failed: int, failures: list<array{activity_id: int, error: string}>, daily_loads: int, seconds: float}
     */
    public function run(User $user, array $activityIds, ?Closure $progress = null, ?string $today = null): array
    {
        $started = microtime(true);
        $counts = ['activities' => 0, 'with_streams' => 0, 'with_hr_zones' => 0, 'with_track' => 0, 'failed' => 0, 'failures' => []];

        UserScope::actingAs($user, function () use ($user, $activityIds, $progress, &$counts): void {
            $now = CarbonImmutable::now();
            $total = count($activityIds);
            foreach (array_chunk($activityIds, 100) as $chunk) {
                // read again for every chunk: after a profile save during a long run, only the
                // rest of one chunk is computed twice (ActivityDeriver drops a stale result)
                $profiles = TrainingProfiles::for($user);
                $rows = Activity::forUser($user)->with('stream')->whereIn('id', $chunk)->get()->keyBy('id');
                foreach ($chunk as $id) {
                    $activity = $rows->get($id);
                    if ($activity !== null) {
                        $this->one($activity, $profiles, $now, $counts);
                    }
                    if ($progress !== null) {
                        $progress($counts['activities'] + $counts['failed'], $total);
                    }
                }
            }
        });

        $counts['daily_loads'] = $this->dailyLoads->rebuild($user, $today);
        $counts['seconds'] = round(microtime(true) - $started, 1);

        return $counts;
    }

    /** @param  array<string, mixed>  $counts */
    private function one(Activity $activity, TrainingProfiles $profiles, CarbonImmutable $now, array &$counts): void
    {
        try {
            $result = $this->activities->derive($activity, $profiles->on($activity->local_date->format('Y-m-d')), $now);
        } catch (Throwable $e) {
            report($e);
            $counts['failed']++;
            $counts['failures'][] = ['activity_id' => (int) $activity->getKey(), 'error' => class_basename($e)];

            return;
        }
        $counts['activities']++;
        $counts['with_streams'] += $result['has_streams'] ? 1 : 0;
        $counts['with_hr_zones'] += $result['has_hr_zones'] ? 1 : 0;
        $counts['with_track'] += $result['track_source'] !== null ? 1 : 0;
    }
}
