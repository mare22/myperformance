<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Predict;

/**
 * Every best effort of one standard distance over time (Rekordi -> one distance): each effort's
 * time and pace, Strava's PR rank at the time, its rank today among all of them, and whether it
 * set a new best when it was run. An unknown name is answered, not refused: an empty history
 * with the names on file and a spelling hint.
 */
final class EffortHistoryPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        $name = is_scalar($query['name'] ?? null) ? trim((string) $query['name']) : '';
        $rows = RecordsPayload::effortRows();
        $known = array_values(array_unique(array_map(static fn ($r) => $r['name'], $rows)));
        $standard = array_keys(Predict::EFFORT_DISTANCES);
        usort($known, static fn ($a, $b) => (Predict::EFFORT_DISTANCES[$a] ?? PHP_INT_MAX) <=> (Predict::EFFORT_DISTANCES[$b] ?? PHP_INT_MAX));

        $mine = array_values(array_filter($rows, static fn ($r) => $r['name'] === $name));
        $hint = null;
        if ($mine === [] && $name !== '') {
            foreach ($known as $k) {
                if (strcasecmp($k, $name) === 0) {
                    $hint = $k;
                }
            }
        }
        usort($mine, static fn ($a, $b) => [$a['local_date'], $a['elapsed_time_s']] <=> [$b['local_date'], $b['elapsed_time_s']]);

        $times = array_column($mine, 'elapsed_time_s');
        $best = null;
        $efforts = [];
        foreach ($mine as $r) {
            $t = $r['elapsed_time_s'];
            $wasBest = $best === null || $t < $best;
            $best = $best === null ? $t : min($best, $t);
            $efforts[] = [
                'activity_id' => $r['activity_id'],
                'local_date' => $r['local_date'],
                'activity_name' => $r['activity_name'],
                'sport_type' => $r['sport_type'],
                'elapsed_time_s' => $t,
                'pace_s_per_km' => round($t / ($r['distance_m'] / 1000), 1),
                'pr_rank' => $r['pr_rank'],
                'rank' => count(array_filter($times, static fn ($x) => $x < $t)) + 1,
                'set_best' => $wasBest,
                'avg_hr' => $r['average_heartrate'],
            ];
        }

        return [
            'name' => $name,
            'known' => $mine !== [],
            'distance_m' => $mine[0]['distance_m'] ?? (isset(Predict::EFFORT_DISTANCES[$name]) ? (float) Predict::EFFORT_DISTANCES[$name] : null),
            'names' => $known,
            'standard_names' => $standard,
            'did_you_mean' => $hint,
            'count' => count($efforts),
            'best_s' => $best,
            'first_date' => $efforts[0]['local_date'] ?? null,
            'last_date' => $efforts === [] ? null : $efforts[count($efforts) - 1]['local_date'],
            'efforts' => $efforts,
            'coverage' => RecordsPayload::coverage($ctx),
        ];
    }
}
