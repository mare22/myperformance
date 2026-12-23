<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * One session against the biggest of the 30 days before it:
 * the one load comparison with strong evidence behind it (Frandsen et
 * al., BJSM 2025). The study measured running distance; the same rule on time or descent is a
 * description and says so in `basis`.
 *
 * A session is compared with the sessions of the 30 calendar days before its own day (its own
 * day excluded); no predecessor, no ratio. A missing figure is named in `coverage`, never
 * counted as zero. Pure: rows in, array out.
 */
final class Spike
{
    public const LOOKBACK_DAYS = 30;

    /** The study's bands as ratios of the 30-day biggest, with its hazard ratios. */
    public const BANDS = [
        ['key' => 'over_100', 'label' => 'more than double', 'low' => 2.0, 'high' => null, 'hr' => 2.28],
        ['key' => '30_100', 'label' => '+30-100 %', 'low' => 1.3, 'high' => 2.0, 'hr' => 1.52],
        ['key' => '10_30', 'label' => '+10-30 %', 'low' => 1.1, 'high' => 1.3, 'hr' => 1.64],
    ];

    public const SOURCE = 'Frandsen et al., BJSM 2025: 5,205 runners, 18 months; the comparison is one '
        .'run against the longest run of the previous 30 days. Week-to-week change '
        .'showed no association.';

    public const MEASURES = [
        'distance' => [
            'unit' => 'm', 'sports' => Sports::FOOT, 'studied' => true,
            'basis' => 'distance on foot (runs, walks, hikes); the study measured running '
                .'distance, and hikes in the pool are the athlete\'s choice',
        ],
        'time' => [
            'unit' => 's', 'sports' => Sports::FOOT, 'studied' => false,
            'basis' => 'moving time on foot (runs, walks, hikes); the study measured distance, '
                .'so this is a description',
        ],
        'descent' => [
            'unit' => 'm', 'sports' => Sports::FOOT, 'studied' => false,
            'basis' => 'descent on foot (runs, walks, hikes) from the altitude stream; '
                .'untested by the study, a description',
        ],
    ];

    /**
     * The study's band a ratio falls in, or null (within +10 %, or unknown).
     *
     * @return array{key: string, label: string, low: float, high: ?float, hr: float}|null
     */
    public static function band(?float $ratio): ?array
    {
        if ($ratio === null) {
            return null;
        }
        foreach (self::BANDS as $b) {
            if ($ratio > $b['low'] && ($b['high'] === null || $ratio <= $b['high'])) {
                return $b;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    public static function value(string $measure, array $row): int|float|null
    {
        return match ($measure) {
            'distance' => Num::truthy($row['distance_m'] ?? null) ? (float) $row['distance_m'] : null,
            'time' => Num::truthy($row['moving_time_s'] ?? null) ? (float) $row['moving_time_s'] : null,
            'descent' => Figures::descentM($row),
        };
    }

    /** @param array<string, mixed> $row */
    private static function whyMissing(array $row, string $measure): string
    {
        if ($measure === 'descent') {
            if (Num::truthy($row['trainer'] ?? null) || Num::truthy($row['manual'] ?? null)) {
                return 'indoor_or_manual';
            }
            if (! Num::truthy($row['streams_synced_at'] ?? null)) {
                return 'no_stream';
            }

            return 'no_altitude';
        }

        return 'not_recorded';
    }

    /**
     * Every session from `$start` to `$end` against its own 30-day biggest.
     *
     * `$rows` must reach back LOOKBACK_DAYS before `$start` (those rows are only the baseline)
     * and carry id, local_date, sport_type, name, distance_m, moving_time_s and what
     * Figures::descentM reads (plus trainer, manual, streams_synced_at for the reasons).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function sessionSpikes(array $rows, string $start, string $end): array
    {
        $start = substr($start, 0, 10);
        $end = substr($end, 0, 10);
        $pools = array_fill_keys(array_keys(self::MEASURES), []);
        foreach ($rows as $r) {
            $day = substr((string) $r['local_date'], 0, 10);
            foreach (self::MEASURES as $m => $spec) {
                if (in_array($r['sport_type'] ?? null, $spec['sports'], true)) {
                    $v = self::value($m, $r);
                    if ($v !== null) {
                        $pools[$m][] = [$day, $v];
                    }
                }
            }
        }

        $sessions = [];
        $coverage = [];
        foreach (self::MEASURES as $m => $_) {
            $coverage[$m] = ['sessions' => 0, 'missing' => 0, 'no_baseline' => 0, 'missing_sessions' => []];
        }
        foreach ($rows as $r) {
            $day = substr((string) $r['local_date'], 0, 10);
            if ($day < $start || $day > $end) {
                continue;
            }
            $figures = [];
            foreach (self::MEASURES as $m => $spec) {
                if (! in_array($r['sport_type'] ?? null, $spec['sports'], true)) {
                    continue;
                }
                $coverage[$m]['sessions']++;
                $value = self::value($m, $r);
                if ($value === null) {
                    $coverage[$m]['missing']++;
                    $coverage[$m]['missing_sessions'][] = [
                        'id' => $r['id'], 'local_date' => $r['local_date'], 'name' => $r['name'] ?? null,
                        'sport_type' => $r['sport_type'] ?? null, 'reason' => self::whyMissing($r, $m),
                    ];
                    $figures[$m] = ['value' => null, 'max30' => null, 'max30_date' => null, 'ratio' => null, 'band' => null];

                    continue;
                }
                $floor = self::shift($day, -self::LOOKBACK_DAYS);
                $best = null;
                foreach ($pools[$m] as [$d, $v]) {
                    if ($d >= $floor && $d < $day
                        && ($best === null || $v > $best[1] || ($v == $best[1] && $d > $best[0]))) {
                        $best = [$d, $v];
                    }
                }
                if ($best === null) {
                    $coverage[$m]['no_baseline']++;
                    $figures[$m] = ['value' => $value, 'max30' => null, 'max30_date' => null, 'ratio' => null, 'band' => null];

                    continue;
                }
                $ratio = $best[1] > 0 ? Num::round($value / $best[1], 3) : null;
                $figures[$m] = [
                    'value' => $value, 'max30' => $best[1], 'max30_date' => $best[0],
                    'ratio' => $ratio, 'band' => self::band($ratio),
                ];
            }
            if ($figures !== []) {
                $sessions[] = [
                    'id' => $r['id'], 'local_date' => $r['local_date'], 'name' => $r['name'] ?? null,
                    'sport_type' => $r['sport_type'] ?? null,
                ] + $figures;
            }
        }
        usort($sessions, static fn (array $a, array $b) => [$b['local_date'], $b['id']] <=> [$a['local_date'], $a['id']]);

        $measures = [];
        foreach (self::MEASURES as $m => $s) {
            $measures[$m] = ['unit' => $s['unit'], 'sports' => $s['sports'], 'studied' => $s['studied'], 'basis' => $s['basis']];
        }

        return [
            'start' => $start,
            'end' => $end,
            'lookback_days' => self::LOOKBACK_DAYS,
            'measures' => $measures,
            'bands' => self::BANDS,
            'source' => self::SOURCE,
            'sessions' => $sessions,
            'coverage' => $coverage,
        ];
    }

    private static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("{$days} days")->format('Y-m-d');
    }
}
