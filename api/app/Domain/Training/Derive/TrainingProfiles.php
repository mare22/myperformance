<?php

declare(strict_types=1);

namespace App\Domain\Training\Derive;

use App\Domain\Training\Analytics\HrZone;
use App\Domain\Training\Analytics\PaceZone;
use App\Domain\Training\Analytics\TrainingProfile;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\HrZone as HrZoneRow;
use App\Models\PaceZone as PaceZoneRow;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One user's analytics profile (App\Domain\Training\Analytics\TrainingProfile) as the database
 * holds it: the HR and pace anchors from athlete_profiles, and the zone set in force on an
 * activity's local date.
 *
 * Zone sets are versioned by valid_from; an activity is judged by the latest set dated on or
 * before its local date, and an activity older than every set by the earliest one. Without any
 * set there are no zones (no zone time), never invented ones.
 *
 * Bounds in the database are explicit, with null for "no limit": an HR zone's null max is the
 * open top zone (INF), a pace zone's null fast bound is 0 s/km and a null slow bound is INF.
 *
 * Zone indices are the database's (0-based, slowest first), so the activity_zone_times rows
 * join hr_zones / pace_zones on (valid set, zone_index).
 *
 * Whatever writes a zone set or one of ANCHORS takes lock() first and calls invalidate() in the
 * same transaction, and then queues the derive of what is missing (DeriveQueue): a derive of
 * what is "missing" (Deriver::MISSING) cannot see such a change on its own, and nothing derives
 * on a schedule.
 */
final class TrainingProfiles
{
    /** The athlete_profiles columns the derive reads; a change to any of them changes the metrics. */
    public const ANCHORS = ['max_hr', 'resting_hr', 'lthr', 'threshold_pace_s_per_km', 'pace_use_gap', 'sex'];

    /** First key of the advisory lock on a user's profile (the second is the user id). */
    private const LOCK_CLASS = 7_310_043;

    /** @var array<string, list<HrZone>> valid_from => zones, ascending */
    private array $hrSets = [];

    /** @var array<string, list<PaceZone>> valid_from => zones, ascending */
    private array $paceSets = [];

    /** @var array<string, TrainingProfile> */
    private array $memo = [];

    private function __construct(private readonly ?AthleteProfile $athlete) {}

    /** Load one user's profile and every zone set (three queries; reuse it across activities). */
    public static function for(User|int $user): self
    {
        $profiles = new self(AthleteProfile::forUser($user)->first());

        foreach (HrZoneRow::forUser($user)->orderBy('valid_from')->orderBy('zone_index')->get() as $row) {
            $profiles->hrSets[$row->valid_from->format('Y-m-d')][] = new HrZone(
                index: (int) $row->zone_index,
                name: (string) $row->name,
                lo: (float) $row->min_bpm,
                hi: $row->max_bpm === null ? INF : (float) $row->max_bpm,
            );
        }
        foreach (PaceZoneRow::forUser($user)->orderBy('valid_from')->orderBy('zone_index')->get() as $row) {
            $profiles->paceSets[$row->valid_from->format('Y-m-d')][] = new PaceZone(
                index: (int) $row->zone_index,
                name: (string) $row->name,
                fastSPerKm: $row->fast_s_per_km === null ? 0.0 : (float) $row->fast_s_per_km,
                slowSPerKm: $row->slow_s_per_km === null ? INF : (float) $row->slow_s_per_km,
            );
        }

        return $profiles;
    }

    /**
     * Lock $user's anchors and zone sets until the surrounding transaction ends. A writer holds
     * the lock exclusively from before its first write to its commit; a derive holds it shared
     * while it checks that the profile it computed from is still in force and stores the result
     * (ActivityDeriver), so no profile change can commit between that check and the stamp. An
     * advisory lock, because a user has no athlete_profiles row to lock before the first write.
     *
     * @throws LogicException outside a transaction, where the lock would be released at once
     */
    public static function lock(User|int $user, bool $shared = false): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The profile lock lasts until the transaction ends: take it inside one.');
        }
        $keys = [self::LOCK_CLASS, $user instanceof User ? (int) $user->getKey() : $user];
        $shared
            ? DB::select('select pg_advisory_xact_lock_shared(?::int, ?::int)', $keys)
            : DB::select('select pg_advisory_xact_lock(?::int, ?::int)', $keys);
    }

    /**
     * Mark the live activities of $user for a new derive (derived_at null) after its zones or
     * anchors changed, so the next derive of what is missing (the batch a profile save or a sync
     * queues, or `mp:derive --only-missing` by hand) recomputes their metrics, zone times and the
     * daily load. `$from` narrows it to activities on or after that local date, for a zone set
     * that only judges those; an anchor, or the earliest set, judges every activity.
     *
     * @return int how many activities were marked
     */
    public static function invalidate(User|int $user, ?string $from = null): int
    {
        return Activity::forUser($user)->whereNotNull('derived_at')
            ->when($from !== null, fn ($q) => $q->where('local_date', '>=', $from))
            ->update(['derived_at' => null]);
    }

    /** The profile an activity on this local date ('Y-m-d') is judged by. */
    public function on(string $localDate): TrainingProfile
    {
        $hrFrom = self::setFor($this->hrSets, $localDate);
        $paceFrom = self::setFor($this->paceSets, $localDate);
        $key = ($hrFrom ?? '-').'|'.($paceFrom ?? '-');

        return $this->memo[$key] ??= new TrainingProfile(
            hrMax: self::number($this->athlete?->max_hr),
            hrRest: self::number($this->athlete?->resting_hr),
            hrThreshold: self::number($this->athlete?->lthr),
            sex: $this->athlete?->sex,
            thresholdPaceSPerKm: self::number($this->athlete?->threshold_pace_s_per_km),
            useGap: $this->athlete?->pace_use_gap ?? true,
            hrZones: $hrFrom === null ? [] : $this->hrSets[$hrFrom],
            paceZones: $paceFrom === null ? [] : $this->paceSets[$paceFrom],
        );
    }

    /** The valid_from of the set in force on $date: the latest on or before it, else the earliest. */
    private static function setFor(array $sets, string $date): ?string
    {
        $chosen = null;
        foreach (array_keys($sets) as $from) {
            if ($from <= $date) {
                $chosen = $from;
            }
        }

        return $chosen ?? (array_key_first($sets) === null ? null : (string) array_key_first($sets));
    }

    private static function number(int|float|null $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
