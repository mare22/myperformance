<?php

declare(strict_types=1);

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Random\Randomizer;

/**
 * Simulates one synthetic activity the way a watch records it and Strava stores it: the
 * {summary, detail, fetched} record of raw/activities/<id>.json (laps, metric splits, best
 * efforts) and the {streams, fetched, empty} payload of raw/streams/<id>.json.gz.
 *
 * A session is a list of segments (a distance or a duration at a speed, optionally a lap of its
 * own and an intensity), run along a DemoRoute or on a treadmill. Speed drifts a little (AR(1)),
 * slows on climbs (grade-adjusted), heart rate follows effort with lag, cardiac drift and a
 * day-to-day offset, and GPS has a few metres of correlated noise. Pure: no database, no clock;
 * every random number comes from the Randomizer passed in.
 */
final class DemoActivity
{
    /** Strava's best-effort distances (metres) for runs. */
    private const EFFORTS = [
        '400m' => 400, '1/2 mile' => 805, '1K' => 1000, '1 mile' => 1609, '2 mile' => 3219,
        '5K' => 5000, '10K' => 10000, '15K' => 15000, '10 mile' => 16090, '20K' => 20000,
        'Half-Marathon' => 21097,
    ];

    /** @var array<string, list<int>> best elapsed seconds so far per effort name (for pr_rank) */
    private array $bests = [];

    public function __construct(
        private readonly Randomizer $rng,
        /** HR anchors: resting, max, threshold */
        private readonly int $hrRest,
        private readonly int $hrMax,
    ) {}

    /**
     * @param  array{
     *   id: int, sport: string, name: string, start_local: CarbonImmutable, segments: list<array<string, mixed>>,
     *   route?: ?DemoRoute, route_start?: float, direction?: int, trainer?: bool, workout_type?: ?int,
     *   threshold_speed: float, laps?: string, hr_offset?: float, stops?: int, description?: ?string,
     *   perceived_exertion?: ?float, dt?: int, weight_kg?: float, device?: string
     * }  $spec
     * @return array{record: array<string, mixed>, streams: array<string, mixed>, distance_m: float, moving_s: int}
     */
    public function simulate(array $spec): array
    {
        $sport = $spec['sport'];
        $foot = in_array($sport, ['Run', 'TrailRun', 'VirtualRun', 'Walk', 'Hike'], true);
        $dt = $spec['dt'] ?? ($sport === 'Ride' ? 4 : 3);
        $route = $spec['route'] ?? null;
        $trainer = (bool) ($spec['trainer'] ?? false);
        $gym = $sport === 'WeightTraining';

        $planned = $this->plannedDistance($spec['segments']);
        $program = $route === null ? null : $this->program($route, $planned, (float) ($spec['route_start'] ?? 0.0), (int) ($spec['direction'] ?? 1));

        $t = 0;
        $d = 0.0;
        $hr = (float) $this->rng->getInt(88, 104);
        $speedNoise = 0.0;
        $gpsN = 0.0;
        $gpsE = 0.0;
        $baro = 0.0;
        $hrOffset = (float) ($spec['hr_offset'] ?? 0.0);
        $vThreshold = (float) $spec['threshold_speed'];
        $stopsLeft = (int) ($spec['stops'] ?? 0);
        $stopAt = $stopsLeft > 0 ? $this->rng->getFloat(0.3, 0.8) * $planned : INF;

        $S = ['time' => [], 'distance' => [], 'latlng' => [], 'altitude' => [], 'velocity_smooth' => [],
            'heartrate' => [], 'cadence' => [], 'moving' => [], 'grade_smooth' => []];
        $lapStarts = [0];

        foreach ($spec['segments'] as $si => $seg) {
            if (($seg['lap'] ?? false) && count($S['time']) > 0 && end($lapStarts) !== count($S['time'])) {
                $lapStarts[] = count($S['time']);
            }
            $segStartD = $d;
            $segStartT = $t;
            $targetSpeed = (float) $seg['speed'];
            $moving = (bool) ($seg['moving'] ?? true);
            while (true) {
                if (isset($seg['dist']) && $d - $segStartD >= (float) $seg['dist']) {
                    break;
                }
                if (isset($seg['dur']) && $t - $segStartT >= (int) $seg['dur']) {
                    break;
                }
                if (! isset($seg['dist']) && ! isset($seg['dur'])) {
                    break;
                }
                // one stop (a crossing, a shoelace): 15-45 s standing, not moving
                $standing = ! $moving;
                if ($stopsLeft > 0 && $d >= $stopAt && ! $gym) {
                    $stopsLeft--;
                    $stopAt = $stopsLeft > 0 ? $d + $this->rng->getFloat(0.2, 0.4) * $planned : INF;
                    $len = $this->rng->getInt(15, 45);
                    for ($k = 0; $k < $len; $k += $dt) {
                        $hr += ($this->hrAt(0.3, $t, $hrOffset) - $hr) * (1 - exp(-$dt / 40));
                        $this->push($S, $t, $d, $program, $route, $gpsN, $gpsE, $baro, 0.0, $hr, 0, false, 0.0);
                        $t += $dt;
                    }
                }

                $grade = $program === null ? 0.0 : $this->grade($program, $route, $d);
                $speedNoise = 0.92 * $speedNoise + $this->gauss() * 0.012;
                $v = $standing ? 0.0 : max(0.3, $targetSpeed * (1 + $speedNoise));
                if ($foot && ! $standing) {
                    $v /= $this->gapFactor($grade);
                    if ($sport === 'TrailRun' && $grade > 0.14) {
                        $v = min($v, 1.45); // power-hiking the steep bits
                    }
                } elseif ($sport === 'Ride' && ! $standing) {
                    $v *= max(0.45, 1 - 6.0 * $grade);
                }

                if (isset($seg['intensity'])) {
                    $intensity = (float) $seg['intensity'];
                    if ($sport === 'Hike' || $sport === 'Walk') {
                        $intensity += 3.0 * max(0.0, $grade);
                    }
                } else {
                    $intensity = $standing ? 0.3 : ($v * $this->gapFactor($grade)) / $vThreshold;
                }
                $target = $this->hrAt($intensity, $t, $hrOffset);
                $tau = $target > $hr ? 22.0 : 38.0;
                $hr += ($target - $hr) * (1 - exp(-$dt / $tau)) + $this->gauss() * 0.6;
                $hr = min($hr, $this->hrMax - 1.0);

                $cad = $standing ? 0 : $this->cadence($sport, $v, $vThreshold);
                $this->push($S, $t, $d, $program, $route, $gpsN, $gpsE, $baro, $v, $hr, $cad, ! $standing, $grade);
                $d += $v * $dt;
                $t += $dt;
            }
        }

        $n = count($S['time']);
        // smooth velocity as Strava does (a short moving average)
        $S['velocity_smooth'] = $this->smooth($S['velocity_smooth'], 3);
        if ($gym) {
            $S = ['time' => $S['time'], 'heartrate' => $S['heartrate']];
        } elseif ($program === null) {
            unset($S['latlng'], $S['altitude'], $S['grade_smooth']);
        }
        foreach ($S as $k => $vals) {
            $S[$k] = array_map(fn ($x) => match ($k) {
                'time', 'heartrate', 'cadence' => (int) round($x),
                'distance' => round($x, 1),
                'velocity_smooth' => round($x, 3),
                'altitude', 'grade_smooth' => round($x, 1),
                'latlng' => [round($x[0], 6), round($x[1], 6)],
                default => $x,
            }, $vals);
        }

        $distance = $gym ? 0.0 : (float) end($S['distance']);
        $moving = $gym ? (int) end($S['time']) : (int) (array_sum(array_map(fn ($m) => $m ? 1 : 0, $S['moving'])) * $dt);
        $elapsed = (int) end($S['time']) + $dt;
        $hrs = $S['heartrate'];
        $avgHr = round(array_sum($hrs) / max(1, count($hrs)), 1);
        $alt = $S['altitude'] ?? null;
        $gain = $alt === null ? 0.0 : $this->gain($alt);

        $start = $spec['start_local'];
        $startUtc = $start->utc();
        $offset = $start->getOffset();
        $id = (int) $spec['id'];
        $latlng = $S['latlng'] ?? [];
        $polyline = $latlng === [] ? '' : DemoRoutes::encodePolyline($this->downsample($latlng, 160));
        $weight = (float) ($spec['weight_kg'] ?? 72.5);

        $summary = [
            'resource_state' => 2,
            'athlete' => ['id' => 900001, 'resource_state' => 1],
            'name' => $spec['name'],
            'distance' => round($distance, 1),
            'moving_time' => $moving,
            'elapsed_time' => $elapsed,
            'total_elevation_gain' => round($gain, 1),
            'type' => $sport === 'TrailRun' ? 'Run' : $sport,
            'sport_type' => $sport,
            'workout_type' => $spec['workout_type'] ?? null,
            'id' => $id,
            'id_str' => (string) $id,
            'start_date' => $startUtc->format('Y-m-d\TH:i:s\Z'),
            'start_date_local' => $start->format('Y-m-d\TH:i:s\Z'),
            'timezone' => '(GMT+01:00) Europe/Belgrade',
            'utc_offset' => (float) $offset,
            'kudos_count' => $this->rng->getInt(0, 9),
            'map' => ['id' => 'a'.$id, 'summary_polyline' => $polyline, 'resource_state' => 2],
            'trainer' => $trainer,
            'commute' => false,
            'manual' => false,
            'private' => false,
            'visibility' => 'followers_only',
            'flagged' => false,
            'gear_id' => null,
            'start_latlng' => $latlng === [] ? [] : $latlng[0],
            'end_latlng' => $latlng === [] ? [] : $latlng[count($latlng) - 1],
            'average_speed' => $moving > 0 && $distance > 0 ? round($distance / $moving, 3) : 0.0,
            'max_speed' => $distance > 0 ? round(max($S['velocity_smooth']), 3) : 0.0,
            'has_heartrate' => true,
            'heartrate_opt_out' => false,
            'pr_count' => 0,
            'achievement_count' => 0,
            'upload_id' => 9_100_000_000 + $id % 1_000_000_000,
            'external_id' => 'demo-'.$id.'.fit',
            'device_name' => $spec['device'] ?? 'Demo Watch',
            'average_heartrate' => $avgHr,
            'max_heartrate' => (float) max($hrs),
        ];
        if (isset($S['cadence']) && ! $gym) {
            $moved = array_values(array_filter($S['cadence'], fn ($c) => $c > 0));
            $summary['average_cadence'] = $moved === [] ? null : round(array_sum($moved) / count($moved), 1);
        }
        if ($alt !== null) {
            $summary['elev_high'] = max($alt);
            $summary['elev_low'] = min($alt);
        }
        $summary['suffer_score'] = (float) round($this->sufferScore($hrs, $dt));

        $detail = $summary + [];
        $detail['resource_state'] = 3;
        $detail['description'] = $spec['description'] ?? null;
        $detail['calories'] = round($this->calories($sport, $distance, $moving, $avgHr, $weight), 1);
        $detail['perceived_exertion'] = $spec['perceived_exertion'] ?? null;
        $detail['laps'] = $this->laps($id, $S, $lapStarts, $spec['laps'] ?? 'km', $dt, $start, $gym);
        $detail['splits_metric'] = $foot && $distance > 0 ? $this->splits($S, $dt) : [];
        $detail['best_efforts'] = in_array($sport, ['Run', 'VirtualRun'], true) && $distance > 0 ? $this->bestEfforts($id, $S, $start) : [];
        $detail['segment_efforts'] = [];
        $prs = count(array_filter($detail['best_efforts'], fn ($e) => $e['pr_rank'] === 1));
        $summary['pr_count'] = $detail['pr_count'] = $prs;
        $summary['achievement_count'] = $detail['achievement_count'] = $prs;

        $end = $startUtc->addSeconds($elapsed);
        $record = [
            'summary' => $summary,
            'detail' => $detail,
            'fetched' => [
                'summary' => $end->addMinutes(9)->format('Y-m-d\TH:i:sP'),
                'detail' => $end->addMinutes(11)->format('Y-m-d\TH:i:sP'),
            ],
        ];

        $streams = [];
        foreach ($S as $key => $data) {
            $streams[$key] = ['data' => $data, 'series_type' => 'distance', 'original_size' => $n, 'resolution' => 'high'];
        }

        return [
            'record' => $record,
            'streams' => ['streams' => $streams, 'fetched' => $end->addMinutes(12)->format('Y-m-d\TH:i:sP'), 'empty' => false],
            'distance_m' => $distance,
            'moving_s' => $moving,
        ];
    }

    /* ---- the path ----------------------------------------------------------------------------- */

    /** @param list<array<string, mixed>> $segments */
    private function plannedDistance(array $segments): float
    {
        $sum = 0.0;
        foreach ($segments as $seg) {
            $sum += isset($seg['dist']) ? (float) $seg['dist'] : (float) ($seg['dur'] ?? 0) * (float) $seg['speed'];
        }

        return $sum;
    }

    /**
     * Where along the ring the athlete is after $d metres: whole loops first, then the rest as an
     * out-and-back from the start, so every outdoor session ends where it began.
     *
     * @return array{start: float, dir: int, loops: float, half: float}
     */
    private function program(DemoRoute $route, float $planned, float $start, int $dir): array
    {
        $loops = floor($planned / $route->length) * $route->length;
        if ($planned - $loops < 0.15 * $route->length && $loops > 0) {
            // a short remainder: stretch the loops instead of a tiny out-and-back
            $loops = $planned;
        }

        return ['start' => $start, 'dir' => $dir >= 0 ? 1 : -1, 'loops' => $loops, 'half' => max(0.0, ($planned - $loops) / 2)];
    }

    private function along(array $p, float $d): float
    {
        if ($d <= $p['loops']) {
            return $p['start'] + $p['dir'] * $d;
        }
        $x = $d - $p['loops'];
        $out = $x <= $p['half'] ? $x : max(0.0, 2 * $p['half'] - $x);

        return $p['start'] + $p['dir'] * ($p['loops'] + $out);
    }

    private function grade(array $p, DemoRoute $route, float $d): float
    {
        return ($route->altitudeAt($this->along($p, $d + 15)) - $route->altitudeAt($this->along($p, max(0.0, $d - 15)))) / 30.0;
    }

    /** @param array<string, list<mixed>> $S */
    private function push(array &$S, int $t, float $d, ?array $program, ?DemoRoute $route, float &$gpsN, float &$gpsE, float &$baro, float $v, float $hr, int $cad, bool $moving, float $grade): void
    {
        $S['time'][] = $t;
        $S['distance'][] = $d;
        if ($program !== null && $route !== null) {
            $along = $this->along($program, $d);
            [$lat, $lon] = $route->at($along);
            $gpsN = 0.9 * $gpsN + $this->gauss() * 0.9;
            $gpsE = 0.9 * $gpsE + $this->gauss() * 0.9;
            $baro = 0.95 * $baro + $this->gauss() * 0.25;
            $S['latlng'][] = [$lat + $gpsN / 110540.0, $lon + $gpsE / (111320.0 * cos(deg2rad($lat)))];
            $S['altitude'][] = $route->altitudeAt($along) + $baro;
            $S['grade_smooth'][] = $grade * 100;
        }
        $S['velocity_smooth'][] = $v;
        $S['heartrate'][] = $hr;
        $S['cadence'][] = $cad;
        $S['moving'][] = $moving;
    }

    /* ---- physiology ------------------------------------------------------------------------- */

    /** Energy cost of running on a grade relative to flat (Minetti-like, clamped). */
    private function gapFactor(float $grade): float
    {
        $g = max(-0.3, min(0.3, $grade));

        return max(0.75, 1 + 3.3 * $g + 10.0 * $g * $g * ($g < 0 ? 1 : 0.4));
    }

    /** Steady-state heart rate for a relative intensity (1.0 = threshold), with drift. */
    private function hrAt(float $intensity, int $t, float $offset): float
    {
        $f = max(0.18, min(0.985, -0.041 + 0.912 * $intensity));
        $drift = 0.05 * ($t / 60.0) * max(0.0, $intensity - 0.5);

        return $this->hrRest + ($this->hrMax - $this->hrRest) * $f + $drift + $offset;
    }

    private function cadence(string $sport, float $v, float $vThreshold): int
    {
        return match ($sport) {
            'Ride' => (int) round(84 + $this->gauss() * 3),
            'Walk', 'Hike' => (int) round(55 + $this->gauss() * 1.5),
            default => (int) round(82 + 6.0 * min(1.3, $v / $vThreshold) + $this->gauss() * 1.2),
        };
    }

    private function calories(string $sport, float $distance, int $moving, float $avgHr, float $weight): float
    {
        return match ($sport) {
            'Run', 'TrailRun', 'VirtualRun' => 1.02 * $weight * $distance / 1000,
            'Walk', 'Hike' => 0.55 * $weight * $distance / 1000 + ($sport === 'Hike' ? 80 : 0),
            'Ride' => 9.5 * $moving / 60,
            default => max(150.0, ($avgHr - 60) * 0.075 * $moving / 60),
        };
    }

    /** A Strava-like relative effort: minutes weighted by heart-rate reserve. */
    private function sufferScore(array $hrs, int $dt): float
    {
        $sum = 0.0;
        foreach ($hrs as $hr) {
            $r = max(0.0, ($hr - $this->hrRest) / ($this->hrMax - $this->hrRest));
            $sum += $dt / 60 * $r * exp(1.92 * $r) * 0.35;
        }

        return $sum;
    }

    /* ---- what Strava derives from the samples --------------------------------------------- */

    /** @param list<float> $alt */
    private function gain(array $alt): float
    {
        $sm = $this->smooth($alt, 5);
        $gain = 0.0;
        $ref = $sm[0];
        foreach ($sm as $a) {
            if ($a - $ref > 1.5) {
                $gain += $a - $ref;
                $ref = $a;
            } elseif ($a < $ref) {
                $ref = $a;
            }
        }

        return $gain;
    }

    /**
     * @param  array<string, list<mixed>>  $S
     * @param  list<int>  $structured  sample indexes where a structured lap begins
     * @return list<array<string, mixed>>
     */
    private function laps(int $id, array $S, array $structured, string $mode, int $dt, CarbonImmutable $start, bool $gym): array
    {
        $n = count($S['time']);
        if ($gym) {
            $starts = [0];
        } elseif ($mode === 'structured' && count($structured) > 1) {
            $starts = $structured;
        } else {
            $every = $mode === '5km' ? 5000.0 : 1000.0;
            $starts = [0];
            $next = $every;
            foreach ($S['distance'] as $i => $dd) {
                if ($dd >= $next) {
                    $starts[] = $i;
                    $next += $every;
                }
            }
        }
        $laps = [];
        foreach ($starts as $k => $a) {
            $b = ($starts[$k + 1] ?? $n) - 1;
            if ($b <= $a) {
                continue;
            }
            $hr = array_slice($S['heartrate'], $a, $b - $a + 1);
            $lap = [
                'id' => $id * 100 + $k + 1,
                'resource_state' => 2,
                'name' => 'Lap '.($k + 1),
                'lap_index' => $k + 1,
                'split' => $k + 1,
                'elapsed_time' => $S['time'][$b] - $S['time'][$a] + $dt,
                'start_index' => $a,
                'end_index' => $b,
                'start_date_local' => $start->addSeconds($S['time'][$a])->format('Y-m-d\TH:i:s\Z'),
                'average_heartrate' => round(array_sum($hr) / count($hr), 1),
                'max_heartrate' => (float) max($hr),
            ];
            if ($gym) {
                $lap += ['distance' => 0.0, 'moving_time' => $lap['elapsed_time'], 'average_speed' => 0.0, 'max_speed' => 0.0, 'total_elevation_gain' => 0];
            } else {
                $dist = $S['distance'][$b] - $S['distance'][$a] + $S['velocity_smooth'][$b] * $dt;
                $moving = 0;
                for ($i = $a; $i <= $b; $i++) {
                    $moving += $S['moving'][$i] ? $dt : 0;
                }
                $cad = array_values(array_filter(array_slice($S['cadence'], $a, $b - $a + 1), fn ($c) => $c > 0));
                $lap += [
                    'distance' => round($dist, 1),
                    'moving_time' => $moving,
                    'average_speed' => $moving > 0 ? round($dist / $moving, 3) : 0.0,
                    'max_speed' => round(max(array_slice($S['velocity_smooth'], $a, $b - $a + 1)), 3),
                    'average_cadence' => $cad === [] ? null : round(array_sum($cad) / count($cad), 1),
                    'total_elevation_gain' => isset($S['altitude']) ? round($this->gain(array_slice($S['altitude'], $a, $b - $a + 1)), 1) : 0,
                ];
            }
            $laps[] = $lap;
        }

        return $laps;
    }

    /**
     * Strava's splits_metric: one per kilometre, the last one partial.
     *
     * @param  array<string, list<mixed>>  $S
     * @return list<array<string, mixed>>
     */
    private function splits(array $S, int $dt): array
    {
        $splits = [];
        $n = count($S['time']);
        $a = 0;
        $k = 1;
        for ($i = 1; $i <= $n; $i++) {
            $last = $i === $n;
            if (! $last && $S['distance'][$i] < $k * 1000.0) {
                continue;
            }
            $b = $last ? $n - 1 : $i;
            $dist = $S['distance'][$b] - $S['distance'][$a];
            if ($dist < 50 && $last) {
                break;
            }
            $moving = 0;
            $gapTime = 0.0;
            for ($j = $a; $j < $b; $j++) {
                if ($S['moving'][$j]) {
                    $moving += $dt;
                    $g = ($S['grade_smooth'][$j] ?? 0.0) / 100;
                    $gapTime += $dt / $this->gapFactor($g);
                }
            }
            $hr = array_slice($S['heartrate'], $a, max(1, $b - $a));
            $altDiff = isset($S['altitude']) ? $S['altitude'][$b] - $S['altitude'][$a] : 0.0;
            $splits[] = [
                'distance' => round($dist, 1),
                'elapsed_time' => $S['time'][$b] - $S['time'][$a],
                'elevation_difference' => round($altDiff, 1),
                'moving_time' => $moving,
                'split' => $k,
                'average_speed' => $moving > 0 ? round($dist / $moving, 3) : 0.0,
                'average_grade_adjusted_speed' => $gapTime > 0 ? round($dist / $gapTime, 3) : null,
                'average_heartrate' => round(array_sum($hr) / count($hr), 1),
                'pace_zone' => 0,
            ];
            $a = $b;
            $k++;
        }

        return $splits;
    }

    /**
     * The fastest stretch of each standard distance in this run, ranked against earlier runs of
     * this season (pr_rank 1-3, else null).
     *
     * @param  array<string, list<mixed>>  $S
     * @return list<array<string, mixed>>
     */
    private function bestEfforts(int $id, array $S, CarbonImmutable $start): array
    {
        $dist = $S['distance'];
        $time = $S['time'];
        $n = count($dist);
        $total = $dist[$n - 1];
        $out = [];
        $k = 0;
        foreach (self::EFFORTS as $name => $target) {
            if ($target > $total) {
                break;
            }
            $best = INF;
            $bi = 0;
            $bj = 0;
            $j = 0;
            for ($i = 0; $i < $n; $i++) {
                while ($j < $n && $target > $dist[$j] - $dist[$i]) {
                    $j++;
                }
                if ($j >= $n) {
                    break;
                }
                $el = $time[$j] - $time[$i];
                if ($el < $best) {
                    [$best, $bi, $bj] = [$el, $i, $j];
                }
            }
            if (! is_finite($best)) {
                continue;
            }
            $prev = $this->bests[$name] ?? [];
            $rank = 1 + count(array_filter($prev, fn ($s) => $s <= $best));
            $this->bests[$name][] = (int) $best;
            $out[] = [
                'id' => $id * 100 + 50 + (++$k),
                'resource_state' => 2,
                'name' => $name,
                'elapsed_time' => (int) $best,
                'moving_time' => (int) $best,
                'start_date_local' => $start->addSeconds($time[$bi])->format('Y-m-d\TH:i:s\Z'),
                'distance' => $target,
                'pr_rank' => $rank <= 3 ? $rank : null,
                'start_index' => $bi,
                'end_index' => $bj,
            ];
        }

        return $out;
    }

    /* ---- small helpers ------------------------------------------------------------------- */

    private function gauss(): float
    {
        $u = max(1e-12, $this->rng->getFloat(0, 1));
        $v = $this->rng->getFloat(0, 1);

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    /**
     * @param  list<float>  $x
     * @return list<float>
     */
    private function smooth(array $x, int $k): array
    {
        $n = count($x);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $lo = max(0, $i - $k);
            $hi = min($n - 1, $i + $k);
            $out[] = array_sum(array_slice($x, $lo, $hi - $lo + 1)) / ($hi - $lo + 1);
        }

        return $out;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private function downsample(array $points, int $max): array
    {
        $n = count($points);
        if ($n <= $max) {
            return $points;
        }
        $out = [];
        for ($i = 0; $i < $max - 1; $i++) {
            $out[] = $points[(int) floor($i * ($n - 1) / ($max - 1))];
        }
        $out[] = $points[$n - 1];

        return $out;
    }
}
