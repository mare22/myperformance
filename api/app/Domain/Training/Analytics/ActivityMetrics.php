<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * Every derived number for one activity, without touching
 * the database: the metrics row and the time-in-zone rows `mp:derive` stores.
 *
 * Pace-derived metrics (GAP, VAM, decoupling, EF, pace zones, rTSS) need a distance of at
 * least 500 m on the activity: a gym session has a heart rate but no pace, and those figures
 * stay null rather than describing a treadmill nobody was on.
 *
 * GAP (speed and distance), decoupling and EF also need a sport on foot (Sports::FOOT): GAP is
 * a running model of what a slope costs and the other two are GAP speed against heart rate, so
 * a ride, a swim or a tennis match has none of them: they are stored as null, so a reader cannot
 * forget to blank them.
 */
final class ActivityMetrics
{
    /** Below this many metres an activity has no pace-derived metrics. */
    public const MIN_DISTANCE_M = 500.0;

    /**
     * @param  array<string, mixed>|null  $streams  streams as {type: values} (RawStore::streams())
     * @param  bool  $paceLoad  false: no rTSS even on a run (a corrected treadmill session, ActivityEdits)
     * @return array{metrics: array<string, mixed>, zone_time: list<array{model: string, zone_index: int, zone_name: string, seconds: float}>}
     */
    public static function derive(
        ?array $streams,
        string $sportType,
        int|float|null $distanceM,
        int|float|null $movingTimeS,
        TrainingProfile $profile,
        bool $paceLoad = true,
    ): array {
        $isRun = Sports::isRun($sportType);
        $stream = StreamSet::build($streams);

        $metrics = [
            'elevation_loss_m' => null,
            'elevation_gain_m_computed' => null,
            'gap_average_speed' => null,
            'gap_distance_m' => null,
            'normalized_grade_pct' => null,
            'vam_m_per_h' => null,
            'decoupling_pct' => null,
            'efficiency_factor' => null,
            'hr_reserve_avg_pct' => null,
            'hrtss' => null,
            'trimp' => null,
            'rtss' => null,
            'intensity_factor' => null,
            'load' => null,
            'load_source' => 'none',
            'hr_sample_seconds' => null,
            'moving_sample_seconds' => null,
        ];

        $hasDistance = ($distanceM ?: 0) >= self::MIN_DISTANCE_M;
        $onFoot = Sports::isFoot($sportType);

        if ($stream !== null) {
            [$gain, $loss] = Streams::elevationChange($stream);
            $metrics['elevation_gain_m_computed'] = $gain;
            $metrics['elevation_loss_m'] = $loss;
            if ($hasDistance) {
                $metrics['vam_m_per_h'] = Streams::vam($stream);
                $gap = Streams::gapSummary($stream);
                $metrics['normalized_grade_pct'] = $gap['normalized_grade_pct'];
                if ($onFoot) {
                    $metrics['gap_average_speed'] = $gap['gap_average_speed'];
                    $metrics['gap_distance_m'] = $gap['gap_distance_m'];
                    $metrics['decoupling_pct'] = Streams::decoupling($stream);
                    $metrics['efficiency_factor'] = Streams::efficiencyFactor($stream);
                }
            }
            if ($profile->hrMax) {
                $metrics['hr_reserve_avg_pct'] = Streams::hrReserveAvg(
                    $stream, $profile->hrRest ?: Load::DEFAULT_HR_REST, $profile->hrMax);
            }
            $metrics['moving_sample_seconds'] = Num::round($stream->movingTimeS(), 1);
            if ($stream->hasHr()) {
                $metrics['hr_sample_seconds'] = Streams::hrSampleSeconds($stream);
            }
        }

        $load = Load::compute($stream, $profile, $sportType, $movingTimeS, $isRun && $hasDistance && $paceLoad);
        $metrics['hrtss'] = $load->hrtss;
        $metrics['trimp'] = $load->trimp;
        $metrics['rtss'] = $load->rtss;
        $metrics['intensity_factor'] = $load->intensityFactor;
        $metrics['load'] = $load->load;
        $metrics['load_source'] = $load->loadSource;

        $zoneTime = [];
        if ($stream !== null) {
            foreach (Streams::hrZoneTime($stream, $profile->hrZones) as $index => $seconds) {
                $zoneTime[] = [
                    'model' => 'hr',
                    'zone_index' => $index,
                    'zone_name' => self::zoneName($profile->hrZones, $index, 'Z'),
                    'seconds' => $seconds,
                ];
            }
            if ($profile->paceZones !== [] && $isRun && $hasDistance) {
                $model = $profile->useGap ? 'gap' : 'pace';
                foreach (Streams::paceZoneTime($stream, $profile->paceZones, $profile->useGap) as $index => $seconds) {
                    $zoneTime[] = [
                        'model' => $model,
                        'zone_index' => $index,
                        'zone_name' => self::zoneName($profile->paceZones, $index, 'P'),
                        'seconds' => $seconds,
                    ];
                }
            }
        }

        return ['metrics' => $metrics, 'zone_time' => $zoneTime];
    }

    /** @param list<HrZone|PaceZone> $zones */
    private static function zoneName(array $zones, int $index, string $prefix): string
    {
        foreach ($zones as $zone) {
            if ($zone->index === $index) {
                return $zone->name;
            }
        }

        return $prefix.$index;
    }
}
