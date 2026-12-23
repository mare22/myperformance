<?php

namespace Tests\Feature\Derive;

use App\Domain\Import\Training\RawStore;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\PaceZone;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Unit\Analytics\Golden;

/**
 * Synthetic data for the mp:derive tests, built from the analytics golden fixtures
 * (tests/Fixtures/analytics): the stream cases with the reference outputs for them, the
 * route cases with their reference tracks, and the profile "A". Nothing here is real data.
 */
final class DeriveFixture
{
    /** @return array<string, array<string, mixed>> golden stream cases by name */
    public static function cases(): array
    {
        $cases = [];
        foreach (Golden::load('streams')['cases'] as $case) {
            $cases[$case['name']] = $case;
        }

        return $cases;
    }

    /** @return array<string, mixed> the profile.json shape the importer reads */
    public static function profileJson(string $name = 'A'): array
    {
        return Golden::load('streams')['profiles'][$name];
    }

    /** @return array<string, array<string, mixed>> golden route->track cases by name */
    public static function tracks(): array
    {
        $cases = [];
        foreach (Golden::load('route')['track'] as $case) {
            $cases[$case['name']] = $case;
        }

        return $cases;
    }

    /** The profile's anchors in athlete_profiles and its zones as one set from $validFrom. */
    public static function profile(User $user, array $json, string $validFrom): void
    {
        $profile = new AthleteProfile;
        $profile->forceFill([
            'user_id' => $user->getKey(),
            // The first letter, upper case: "female" is F.
            'sex' => isset($json['sex']) ? strtoupper(substr((string) $json['sex'], 0, 1)) : null,
            'max_hr' => $json['hr']['max'] ?? null,
            'resting_hr' => $json['hr']['resting'] ?? null,
            'lthr' => $json['hr']['threshold'] ?? null,
            'threshold_pace_s_per_km' => $json['pace']['threshold_s_per_km'] ?? null,
            'pace_use_gap' => $json['pace']['use_gap'] ?? true,
        ])->save();
        self::zoneSet($user, $json, $validFrom);
    }

    /** One zone set as the import stores it: 0-based, null for "no limit". */
    public static function zoneSet(User $user, array $json, string $validFrom): void
    {
        foreach (array_values($json['hr']['zones'] ?? []) as $i => $z) {
            (new HrZone)->forceFill([
                'user_id' => $user->getKey(), 'valid_from' => $validFrom, 'zone_index' => $i,
                'name' => $z['name'] ?? 'Z'.($i + 1), 'label' => $z['label'] ?? null,
                'min_bpm' => $z['min'], 'max_bpm' => ($z['max'] ?? null) ?: null, // 0 on the top zone means open
            ])->save();
        }
        foreach (array_values($json['pace']['zones'] ?? []) as $i => $z) {
            $fast = (float) ($z['fast_s_per_km'] ?? 0);
            $slow = (float) ($z['slow_s_per_km'] ?? 99999);
            (new PaceZone)->forceFill([
                'user_id' => $user->getKey(), 'valid_from' => $validFrom, 'zone_index' => $i,
                'name' => $z['name'] ?? 'P'.($i + 1), 'label' => $z['label'] ?? null,
                'fast_s_per_km' => $fast > 0 ? $fast : null,
                'slow_s_per_km' => $slow < 99000 ? $slow : null,
            ])->save();
        }
    }

    /**
     * An activity shaped like a golden stream case on $date, with its raw stream file (none when
     * the case has no streams at all). Strava's 0.0 distance is stored as null, as the import does.
     *
     * @param  array<string, mixed>  $case
     * @param  list<array{0: float, 1: float}>|null  $latlng  a GPS stream added to the file
     * @param  array<string, mixed>  $attributes
     */
    public static function activity(User $user, array $case, string $date, ?array $latlng = null, array $attributes = []): Activity
    {
        $start = CarbonImmutable::parse($date.' 07:00:00', 'Europe/Belgrade');
        $distance = $case['distance_m'] ?? null;
        $activity = Activity::factory()->for($user)->create($attributes + [
            'sport_type' => $case['sport_type'],
            'distance_m' => $distance ? (float) $distance : null,
            'moving_time_s' => $case['moving_time_s'],
            'start_utc' => $start->utc(),
            'start_local' => $start->format('Y-m-d H:i:s'),
            'local_date' => $date,
            'summary_polyline' => null,
        ]);

        $raw = $case['raw'];
        if ($raw !== null || $latlng !== null) {
            $raw = is_array($raw) ? $raw : [];
            if ($latlng !== null) {
                $raw['latlng'] = $latlng;
            }
            self::writeStreams($user, (int) $activity->strava_id, $raw);
        }

        return $activity;
    }

    /** raw/{user}/streams/{strava id}.json.gz in Strava's key_by_type shape. */
    public static function writeStreams(User $user, int $stravaId, array $flat): void
    {
        $streams = [];
        foreach ($flat as $key => $values) {
            $streams[$key] = ['data' => $values, 'series_type' => 'time', 'original_size' => count($values), 'resolution' => 'high'];
        }
        self::writeRaw($user, $stravaId, (string) gzencode((string) json_encode(['streams' => $streams, 'fetched' => '2026-03-01T08:00:00+00:00'])));
    }

    public static function writeRaw(User $user, int $stravaId, string $bytes): void
    {
        $path = RawStore::path($user, "streams/{$stravaId}.json.gz");
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o750, true);
        }
        file_put_contents($path, $bytes);
    }
}
