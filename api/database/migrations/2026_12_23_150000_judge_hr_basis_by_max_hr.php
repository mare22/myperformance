<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Heart-rate zones are suggested from the maximum heart rate alone: zones 2 to 5 start at 59, 78,
 * 87 and 97 % of it. `athlete_profiles.hr_basis` says what the bounds of the set in force came
 * from, and a row written while the suggestion was computed another way may name a basis its
 * bounds do not have. So the word is judged again for every profile that has a heart-rate set:
 * `max_hr` when the bounds in force today are exactly what the maximum on file gives, otherwise
 * `explicit`.
 *
 * Only that one word changes. Zone bounds are the athlete's own and are never touched here, and
 * `updated_at` stays, so a profile open on a screen can still be saved. The shares are written
 * out because a migration judges by the scheme of its own day, whatever the code says later.
 */
return new class extends Migration
{
    /** Where zones 2 to 5 start, as shares of the maximum heart rate. */
    private const SHARES = [0.59, 0.78, 0.87, 0.97];

    public function up(): void
    {
        $profiles = DB::table('athlete_profiles')
            ->join('users', 'users.id', '=', 'athlete_profiles.user_id')
            ->whereExists(fn ($zones) => $zones->from('hr_zones')->whereColumn('hr_zones.user_id', 'athlete_profiles.user_id'))
            ->orderBy('athlete_profiles.id')
            ->get(['athlete_profiles.id', 'athlete_profiles.user_id', 'athlete_profiles.max_hr', 'athlete_profiles.hr_basis', 'users.timezone']);

        foreach ($profiles as $profile) {
            $computed = $this->computed($profile->max_hr === null ? null : (int) $profile->max_hr);
            $basis = $computed === $this->inForce((int) $profile->user_id, (string) $profile->timezone) ? 'max_hr' : 'explicit';
            if ($basis !== $profile->hr_basis) {
                DB::table('athlete_profiles')->where('id', $profile->id)->update(['hr_basis' => $basis]);
            }
        }
    }

    /** What a profile's basis said before is not kept anywhere, and the new word is true of its bounds: nothing to undo. */
    public function down(): void {}

    /**
     * The bounds the maximum heart rate gives, as [from, to) pairs with an open top zone; null
     * without a maximum.
     *
     * @return list<array{int, ?int}>|null
     */
    private function computed(?int $max): ?array
    {
        if ($max === null) {
            return null;
        }
        $starts = [0, ...array_map(fn (float $share) => (int) round($max * $share), self::SHARES)];

        return array_map(fn (int $from, int $i) => [$from, $starts[$i + 1] ?? null], $starts, array_keys($starts));
    }

    /**
     * The bounds of the user's set in force today in their own time zone: the latest set dated on
     * or before today, else the earliest one (the rule every reader of the zones uses).
     *
     * @return list<array{int, ?int}>
     */
    private function inForce(int $userId, string $timezone): array
    {
        $today = CarbonImmutable::now(in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC')->format('Y-m-d');
        $dates = DB::table('hr_zones')->where('user_id', $userId)->distinct()->orderBy('valid_from')->pluck('valid_from')
            ->map(fn ($date) => substr((string) $date, 0, 10))->all();
        $from = $dates[0];
        foreach ($dates as $date) {
            if ($date <= $today) {
                $from = $date;
            }
        }

        return DB::table('hr_zones')->where('user_id', $userId)->where('valid_from', $from)->orderBy('zone_index')->get(['min_bpm', 'max_bpm'])
            ->map(fn ($zone) => [(int) $zone->min_bpm, $zone->max_bpm === null ? null : (int) $zone->max_bpm])->all();
    }
};
