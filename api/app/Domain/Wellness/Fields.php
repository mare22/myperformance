<?php

declare(strict_types=1);

namespace App\Domain\Wellness;

use App\Domain\Training\Payloads\Dates;
use App\Models\WellnessCheckin;

/**
 * The morning check-in's fields, declared once: the form,
 * the validator, the baselines and the screens all read this one registry, shipped as data
 * (`registry`). Labels and anchor words are the screen's (sr and en, keyed by field); the scales
 * are fixed here:
 *
 * - Likert items 1-5, uniform polarity: 5 is ALWAYS good (soreness 5 = no soreness), so one ramp
 *   serves every item and a combined chart needs no "invert" box. The five canonical items sum
 *   to the composite, 5..25, only when all five are answered (a partial sum is another scale).
 * - Sleep in seconds (the form accepts 7h20, 7:20, 7,33 h or minutes; parseSleep()).
 * - Resting HR (bpm, lower is better), rMSSD (ms), weight (kg, no polarity).
 *
 * Missing is not zero: an unanswered field is null and stays out of every mean and baseline.
 */
final class Fields
{
    public const HIGHER = 'higher_is_better';

    public const LOWER = 'lower_is_better';

    /** The days before a date a field's baseline is read from. */
    public const BASELINE_DAYS = 30;

    /** Under this many values a baseline is a number, not a baseline: no deviation is drawn from it. */
    public const BASELINE_MIN_N = 14; // mornings

    /** Session RPE: Borg CR10, integers; sRPE = RPE x minutes (Foster). */
    public const RPE = ['scale' => 'cr10', 'min' => 0, 'max' => 10, 'anchors' => [0, 2, 3, 4, 5, 7, 10]];

    /** Fields a session debrief may set; the rest (feeling, vs_plan, tags) are dropped. */
    public const RPE_FIELDS = ['rpe', 'note'];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $likert = fn (string $key, bool $composite, bool $active = true) => [
            'key' => $key, 'type' => 'likert', 'min' => 1, 'max' => 5, 'step' => 1, 'unit' => null,
            'control' => 'segmented', 'polarity' => self::HIGHER, 'group' => 'wellness',
            'active' => $active, 'in_composite' => $composite,
        ];

        return [
            ['key' => 'sleep_s', 'type' => 'duration', 'min' => 60, 'max' => 86400, 'step' => 60, 'unit' => 's',
                'control' => 'duration', 'polarity' => self::HIGHER, 'group' => 'wellness', 'active' => true, 'in_composite' => false],
            $likert('sleep_quality', true),
            $likert('fatigue', true),
            $likert('soreness', true),
            $likert('stress', true),
            $likert('mood', true),
            $likert('motivation', false, false),
            ['key' => 'resting_hr', 'type' => 'int', 'min' => 30, 'max' => 110, 'step' => 1, 'unit' => 'bpm',
                'control' => 'stepper', 'polarity' => self::LOWER, 'group' => 'physiology', 'active' => true, 'in_composite' => false],
            ['key' => 'hrv_rmssd_ms', 'type' => 'float', 'min' => 5, 'max' => 200, 'step' => 0.1, 'unit' => 'ms',
                'control' => 'number', 'polarity' => self::HIGHER, 'group' => 'physiology', 'active' => true, 'in_composite' => false],
            ['key' => 'weight_kg', 'type' => 'float', 'min' => 30, 'max' => 250, 'step' => 0.1, 'unit' => 'kg',
                'control' => 'number', 'polarity' => null, 'group' => 'physiology', 'active' => true, 'in_composite' => false],
        ];
    }

    /** @return list<string> every numeric field key */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    /** @return array<string, mixed> everything a form needs to draw and check itself */
    public static function registry(): array
    {
        return [
            'fields' => self::all(),
            'flags' => WellnessCheckin::FLAGS,
            'soreness_sites' => WellnessCheckin::SORENESS_SITES,
            // the five items' sum: each is 5-is-good, so their sum is too
            'composite' => ['keys' => WellnessCheckin::COMPOSITE, 'min' => 5, 'max' => 25, 'polarity' => self::HIGHER],
            'rpe' => self::RPE,
            'baseline' => ['days' => self::BASELINE_DAYS, 'min_n' => self::BASELINE_MIN_N],
        ];
    }

    /**
     * A sleep duration as a person types it at 07:00, in seconds: "7h20", "7:20" (hours and
     * minutes), "7,33" or "7.33" (hours), a bare number under 24 (hours), 24..999 (minutes),
     * 1000 or more (seconds). Null when it cannot be read.
     */
    public static function parseSleep(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $n = (float) $value;

            return $n <= 0 ? null : (int) round($n < 24 ? $n * 3600 : ($n < 1000 ? $n * 60 : $n));
        }
        if (! is_string($value)) {
            return null;
        }
        $text = str_replace(',', '.', strtolower(trim($value)));
        foreach (['h', ':'] as $sep) {
            if (str_contains($text, $sep)) {
                [$head, $tail] = explode($sep, $text, 2);
                $tail = trim(str_replace(['min', 'm'], '', $tail));
                if (($head !== '' && ! is_numeric($head)) || ($tail !== '' && ! is_numeric($tail))) {
                    return null;
                }
                $total = (float) ($head ?: 0) * 3600 + (float) ($tail ?: 0) * 60;

                return $total > 0 ? (int) round($total) : null;
            }
        }
        if (! is_numeric($text)) {
            return null;
        }
        $n = (float) $text;
        if ($n <= 0) {
            return null;
        }
        if (str_contains($text, '.')) {
            return (int) round($n * 3600);
        }

        return (int) round($n < 24 ? $n * 3600 : ($n < 1000 ? $n * 60 : $n));
    }

    /** The log-transformed HRV people compare day to day (20 x ln rMSSD). */
    public static function hrvScore(?float $rmssd): ?float
    {
        return $rmssd === null || $rmssd <= 0 ? null : round(20.0 * log($rmssd), 1);
    }

    /** Session-RPE load in arbitrary units: RPE x minutes. Null without either. */
    public static function srpe(?int $rpe, ?int $movingTimeS): ?float
    {
        return $rpe === null || ! $movingTimeS ? null : round($rpe * ($movingTimeS / 60), 1);
    }

    /**
     * Trailing mean and SD (population) of every field over the BASELINE_DAYS before $date (the
     * date itself left out), nulls excluded, with the n it was computed from: a mean of three
     * days is not a baseline, and the screen refuses a deviation under BASELINE_MIN_N.
     *
     * @return array<string, array{mean: ?float, sd: ?float, n: int, from: string, to: string}>
     */
    public static function baselines(string $date): array
    {
        $from = Dates::shift($date, -self::BASELINE_DAYS);
        $to = Dates::shift($date, -1);
        $rows = WellnessCheckin::query()->where('local_date', '>=', $from)->where('local_date', '<=', $to)->get();
        $out = [];
        foreach ([...self::keys(), 'composite'] as $key) {
            $values = [];
            foreach ($rows as $r) {
                $v = $key === 'composite' ? $r->composite() : $r->getAttribute($key);
                if ($v !== null) {
                    $values[] = (float) $v;
                }
            }
            $n = count($values);
            $mean = $n === 0 ? null : array_sum($values) / $n;
            $sd = $n < 2 ? null : sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / $n);
            $out[$key] = ['mean' => $mean === null ? null : round($mean, 2), 'sd' => $sd === null ? null : round($sd, 2),
                'n' => $n, 'from' => $from, 'to' => $to];
        }

        return $out;
    }

    /**
     * A stored check-in as every surface shows it (null fields stay null).
     *
     * @return array<string, mixed>
     */
    public static function view(WellnessCheckin $c): array
    {
        $out = ['date' => $c->local_date->format('Y-m-d')];
        foreach (self::keys() as $key) {
            $out[$key] = $c->getAttribute($key);
        }
        $answered = count(array_filter(WellnessCheckin::COMPOSITE, fn ($k) => $c->getAttribute($k) !== null));

        return $out + [
            'flags' => $c->flags,
            'soreness_sites' => $c->soreness_sites,
            'note' => $c->note,
            'composite' => $c->composite(),
            'answered' => $answered,
            'of' => count(WellnessCheckin::COMPOSITE),
            'hrv_score' => self::hrvScore($c->hrv_rmssd_ms),
            'measured' => array_values((array) ($c->measured_keys ?? [])),
            'version' => (int) ($c->version ?? 1),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }
}
