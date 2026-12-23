<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\ZoneSets;
use App\Models\PlanSession;

/**
 * A session's `name`, `rest` and `workout` as the payloads send them:
 * Workout reads the prose, this adds each part's HR zone from the zone set in force on
 * the session's date (the zone its target's midpoint falls in; null without a target) and the
 * workout's totals. Steps only when the prose has a shape Workout knows.
 */
final class WorkoutView
{
    /** @return array{name: ?string, rest: ?string, workout: ?array<string, mixed>} */
    public static function of(PlanSession $m, Context $ctx, ?string $date = null): array
    {
        $read = Workout::read($m->prescription_md, $m->title, $m->duration_min_s, $m->duration_max_s);
        if ($read['steps'] === null || $m->is_rest) {
            return ['name' => $read['name'], 'rest' => $read['rest'], 'workout' => null];
        }
        $zones = $ctx->zoneSets()->on('hr', $date ?? $m->local_date->format('Y-m-d'))['zones'];
        $steps = array_map(function (array $s) use ($zones): array {
            $s['zone_index'] = $s['hr_lo'] !== null && $s['hr_hi'] !== null
                ? ZoneSets::hrZoneOf(($s['hr_lo'] + $s['hr_hi']) / 2, $zones)
                : null;

            return $s;
        }, $read['steps']);
        $known = array_filter($steps, fn ($s) => $s['duration_min_s'] !== null);

        return [
            'name' => $read['name'],
            'rest' => $read['rest'],
            'workout' => [
                'grade_pct' => $read['grade_pct'],
                'total_min_s' => count($known) === count($steps) ? array_sum(array_column($steps, 'duration_min_s')) : null,
                'total_max_s' => count($known) === count($steps) ? array_sum(array_column($steps, 'duration_max_s')) : null,
                'target' => self::target($steps),
                // the bounds the parts' zones come from, for the plot's guides
                'zones' => array_map(fn (array $z) => ['zone_index' => $z['zone_index'], 'lo' => $z['lo'], 'hi' => $z['hi']], $zones),
                'steps' => $steps,
            ],
        ];
    }

    /**
     * The band the session is about: the work parts' (the highest one when they differ), else
     * none. The trace counts minutes against it.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{hr_lo: int, hr_hi: int, zone_index: ?int}|null
     */
    public static function target(array $steps): ?array
    {
        $best = null;
        foreach ($steps as $s) {
            if ($s['kind'] === 'work' && $s['hr_lo'] !== null && $s['hr_hi'] !== null && ($best === null || $s['hr_hi'] > $best['hr_hi'])) {
                $best = ['hr_lo' => $s['hr_lo'], 'hr_hi' => $s['hr_hi'], 'zone_index' => $s['zone_index'] ?? null];
            }
        }

        return $best;
    }
}
