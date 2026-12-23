<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * The fastest time over each standard distance within one activity, from its stream, for sources
 * that do not send best efforts (Garmin). Names and distances are Predict::EFFORT_DISTANCES', the
 * names Strava's best efforts carry, so the records screen reads both sources alike.
 *
 * An effort is the shortest elapsed time (pauses included, as Strava counts it) between a point
 * where the distance stream reads x and the first sample where it reads x + the distance, with the
 * start interpolated between samples. Rows have the shape of ActivityMapper::bestEfforts
 * (pr_rank, the Strava effort id and the start's wall clock are the caller's: null here).
 *
 * Pure. Empty when the stream has no distance or is shorter than the shortest distance.
 */
final class BestEfforts
{
    /** Two stretches closer than this in time are equally fast. */
    private const TIE_S = 1e-6;

    /**
     * @param  array<string, int|float>  $distances  name => metres
     * @return array<int, array<string, mixed>> keyed by position, from 1
     */
    public static function fromStreams(StreamSet $s, array $distances = Predict::EFFORT_DISTANCES): array
    {
        if ($s->distance === null) {
            return [];
        }
        // the samples with a distance: [stream index, metres, seconds]
        $pts = [];
        foreach ($s->distance as $i => $d) {
            if (is_finite($d) && is_finite($s->time[$i])) {
                $pts[] = [$i, $d, $s->time[$i]];
            }
        }
        $m = count($pts);
        if ($m < 2) {
            return [];
        }
        $total = $pts[$m - 1][1] - $pts[0][1];

        $rows = [];
        foreach ($distances as $name => $metres) {
            $metres = (float) $metres;
            if ($metres <= 0 || $metres > $total) {
                continue;
            }
            $best = null;
            $a = 0;
            for ($j = 1; $j < $m; $j++) {
                // the latest start that still leaves the whole distance to sample j
                while ($a + 1 < $j && $pts[$j][1] - $pts[$a + 1][1] >= $metres) {
                    $a++;
                }
                if ($pts[$j][1] - $pts[$a][1] < $metres) {
                    continue;
                }
                $startAt = $pts[$j][1] - $metres; // the distance where the effort starts
                $t0 = $pts[$a][2];
                if ($a + 1 <= $j && $pts[$a + 1][1] > $pts[$a][1]) {
                    $f = ($startAt - $pts[$a][1]) / ($pts[$a + 1][1] - $pts[$a][1]);
                    $t0 = $pts[$a][2] + max(0.0, min(1.0, $f)) * ($pts[$a + 1][2] - $pts[$a][2]);
                }
                $elapsed = $pts[$j][2] - $t0;
                // a tie (within float noise) keeps the earlier stretch
                if ($elapsed > 0 && ($best === null || $elapsed < $best[0] - self::TIE_S)) {
                    $best = [$elapsed, $pts[$a][0], $pts[$j][0]];
                }
            }
            if ($best === null) {
                continue;
            }
            [$elapsed, $from, $to] = $best;
            $moving = 0.0;
            for ($i = $from + 1; $i <= $to; $i++) {
                if ($s->moving[$i]) {
                    $moving += $s->dt[$i];
                }
            }
            $rows[] = [
                'strava_effort_id' => null,
                'name' => $name,
                'distance_m' => $metres,
                'elapsed_time_s' => (int) round($elapsed),
                'moving_time_s' => (int) round($moving),
                'pr_rank' => null,
                'start_index' => $from,
                'end_index' => $to,
                'start_local' => null,
            ];
        }

        $out = [];
        foreach ($rows as $k => $row) {
            $out[$k + 1] = $row;
        }

        return $out;
    }
}
