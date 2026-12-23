<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use App\Domain\Training\Analytics\Load;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily_loads table for one user: one row per
 * calendar day from the first activity to today in the user's time zone, with the day's summed
 * load and the curves over it (CTL, ATL, TSB, ACWR, ramp, monotony, strain; Load::buildCurves).
 *
 * A day without training has load 0 - that is a real rest day on the curve. An activity whose
 * load could not be computed (no metrics row yet, or a load of null) adds nothing to the sum
 * and is counted in unloaded_count so a reader knows the day is a floor.
 * Soft-deleted activities are left out.
 *
 * Rebuilt whole every time (about a thousand rows) inside one transaction, serialised per user
 * by a Postgres advisory lock, so two derives finishing together cannot interleave.
 */
final class DailyLoads
{
    /** First key of the advisory lock (the second is the user id). */
    private const LOCK_CLASS = 7_310_042;

    /** @return int the number of daily_loads rows written */
    public function rebuild(User|int $user, ?string $today = null): int
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $today ??= $this->today($user);

        return DB::transaction(function () use ($userId, $today): int {
            // Read under the lock too: the rebuild that commits last has seen the latest metrics.
            DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [self::LOCK_CLASS, $userId]);
            $insert = $this->rows($userId, $today);
            DB::table('daily_loads')->where('user_id', $userId)->delete();
            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('daily_loads')->insert($chunk);
            }

            return count($insert);
        });
    }

    /**
     * The rows rebuild() writes, computed from the activities and their metrics.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(int $userId, string $today): array
    {
        $rows = DB::table('activities as a')
            ->leftJoin('activity_metrics as m', function ($join): void {
                $join->on('m.activity_id', '=', 'a.id')->on('m.user_id', '=', 'a.user_id');
            })
            ->where('a.user_id', $userId)
            ->whereNull('a.deleted_at')
            ->orderBy('a.local_date')->orderBy('a.start_utc')->orderBy('a.id')
            ->get(['a.local_date', 'm.id as metric_id', 'm.load'])
            ->map(fn (object $r) => [
                'local_date' => substr((string) $r->local_date, 0, 10),
                'load' => $r->load === null ? null : (float) $r->load,
                'unloaded' => $r->metric_id === null || $r->load === null,
            ])
            ->all();

        $counts = [];
        foreach ($rows as $r) {
            $counts[$r['local_date']] ??= [0, 0];
            $counts[$r['local_date']][0]++;
            $counts[$r['local_date']][1] += $r['unloaded'] ? 1 : 0;
        }

        $stamp = CarbonImmutable::now()->toIso8601String();
        $insert = [];
        foreach (Load::rebuildCurves($rows, $today) as $day) {
            [$count, $unloaded] = $counts[$day['local_date']] ?? [0, 0];
            $insert[] = [
                'user_id' => $userId,
                'local_date' => $day['local_date'],
                'load' => $day['load'],
                'activity_count' => $count,
                'unloaded_count' => $unloaded,
                'ctl' => $day['ctl'],
                'atl' => $day['atl'],
                'tsb' => $day['tsb'],
                'acwr' => $day['acwr'],
                'ramp_pct' => $day['ramp_pct'],
                'monotony' => $day['monotony'],
                'strain' => $day['strain'],
                'computed_at' => $stamp,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        return $insert;
    }

    /** Today's date where the user lives. */
    public function today(User|int $user): string
    {
        $timezone = $user instanceof User ? $user->timezone
            : DB::table('users')->where('id', $user)->value('timezone');

        return CarbonImmutable::now($timezone ?: User::DEFAULT_TIMEZONE)->format('Y-m-d');
    }
}
