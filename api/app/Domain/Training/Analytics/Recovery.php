<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Morning recovery against the athlete's own recent baseline:
 * sleep, rMSSD and resting HR, each today's check-in value against
 * the mean of the 28 days before today - today excluded, nulls excluded, and no delta below
 * seven logged days. No verdict and no z-score: the field's polarity travels for the reader.
 */
final class Recovery
{
    /** The three check-in fields this block reads, in display order. */
    public const KEYS = ['sleep_secs', 'hrv_rmssd', 'resting_hr'];

    public const BASELINE_DAYS = 28;

    public const LANE_DAYS = 42;

    public const MIN_BASELINE_N = 7;

    /** The label, unit and polarity of the three check-in fields read here. */
    public const FIELDS = [
        'sleep_secs' => ['label' => 'Sleep', 'label_sr' => 'San', 'unit' => 'h:mm', 'polarity' => 'higherIsBetter'],
        'hrv_rmssd' => ['label' => 'HRV (rMSSD)', 'label_sr' => 'HRV (rMSSD)', 'unit' => 'ms', 'polarity' => 'higherIsBetter'],
        'resting_hr' => ['label' => 'Resting HR', 'label_sr' => 'Puls u mirovanju', 'unit' => 'bpm', 'polarity' => 'lowerIsBetter'],
    ];

    /**
     * Today's value, the baseline and a LANE_DAYS series per field. `$records` are wellness
     * records ({date: Y-m-d, sleep_secs?, hrv_rmssd?, resting_hr?, ...}); a later record for the
     * same date wins, a record without a date is ignored. The series walks every calendar day,
     * so a day without a check-in is a null in its place.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    public static function recovery(array $records, string $today): array
    {
        $today = substr($today, 0, 10);
        $byDay = [];
        foreach ($records as $r) {
            if (Num::truthy($r['date'] ?? null)) {
                $byDay[(string) $r['date']] = $r;
            }
        }
        $baseFrom = self::shift($today, -self::BASELINE_DAYS);
        $laneFrom = self::shift($today, -(self::LANE_DAYS - 1));
        $yesterday = self::shift($today, -1);

        $out = [];
        foreach (self::KEYS as $key) {
            $meta = self::FIELDS[$key];
            $value = $byDay[$today][$key] ?? null;
            $values = [];
            for ($day = $baseFrom; $day < $today; $day = self::shift($day, 1)) {
                $v = $byDay[$day][$key] ?? null;
                if ($v !== null) {
                    $values[] = (float) $v;
                }
            }
            $n = count($values);
            $mean = $n ? Num::round(Num::pySum($values) / $n, 1) : null;
            $delta = $value !== null && $mean !== null && $n >= self::MIN_BASELINE_N
                ? Num::round((float) $value - $mean, 1) : null;
            $series = [];
            for ($day = $laneFrom; $day <= $today; $day = self::shift($day, 1)) {
                $series[] = ['date' => $day, 'value' => $byDay[$day][$key] ?? null];
            }
            $out[] = [
                'key' => $key,
                'label' => $meta['label'],
                'label_sr' => $meta['label_sr'],
                'unit' => $key === 'sleep_secs' ? 's' : $meta['unit'],
                'polarity' => $meta['polarity'],
                'today' => $value,
                'baseline' => [
                    'mean' => $mean, 'n' => $n, 'days' => self::BASELINE_DAYS,
                    'from' => $baseFrom, 'to' => $yesterday,
                ],
                'delta' => $delta,
                'lane_logged' => count(array_filter($series, static fn (array $p) => $p['value'] !== null)),
                'series' => $series,
            ];
        }

        return [
            'date' => $today,
            'checked_in' => isset($byDay[$today]),
            'min_baseline_n' => self::MIN_BASELINE_N,
            'lane_days' => self::LANE_DAYS,
            'fields' => $out,
            'basis' => 'today\'s morning check-in against the mean of the '.self::BASELINE_DAYS.' days '
                .'before it, days without a value left out (n says how many were used); '
                .'no delta below '.self::MIN_BASELINE_N.' logged days',
        ];
    }

    private static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("{$days} days")->format('Y-m-d');
    }
}
