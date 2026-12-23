<?php

declare(strict_types=1);

namespace App\Domain\Plans;

use App\Domain\Import\ImportException;
use App\Domain\Import\Training\RawStore;
use App\Domain\Training\ActivityEdits;
use App\Domain\Training\Analytics\StreamSet;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\PlanSession;

/**
 * What the heart did in a done session, for its card: the activity's
 * HR as one mean per elapsed minute (null where the minute has no sample) and the moving seconds
 * below, inside and above the session's target band (WorkoutView::target). Counts, never a
 * percentage; no HR stream or no target is said as null, never as zero.
 */
final class WorkoutTrace
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx, PlanSession $session, Activity $activity): array
    {
        $view = WorkoutView::of($session, $ctx);
        $target = $view['workout']['target'] ?? null;
        $out = [
            'session_id' => (int) $session->getKey(),
            'activity_id' => (int) $activity->getKey(),
            'target' => $target,
            'hr_per_min' => null,
            'moving_s' => null,
            'below_s' => null,
            'in_s' => null,
            'above_s' => null,
        ];
        try {
            $raw = ActivityEdits::streams($activity, RawStore::streams($activity));
        } catch (ImportException) {
            return $out;
        }
        $set = StreamSet::build($raw);
        if ($set === null || ! $set->hasHr()) {
            return $out;
        }

        $sum = [];
        $count = [];
        $moving = 0.0;
        $below = $in = $above = 0.0;
        for ($i = 0; $i < $set->n; $i++) {
            $bpm = $set->hr[$i];
            if (! is_finite($bpm) || $bpm <= 0) {
                continue;
            }
            $m = (int) floor($set->time[$i] / 60);
            $sum[$m] = ($sum[$m] ?? 0.0) + $bpm;
            $count[$m] = ($count[$m] ?? 0) + 1;
            if (! $set->moving[$i] || $set->dt[$i] <= 0) {
                continue;
            }
            $moving += $set->dt[$i];
            if ($target !== null) {
                if ($bpm < $target['hr_lo']) {
                    $below += $set->dt[$i];
                } elseif ($bpm <= $target['hr_hi']) {
                    $in += $set->dt[$i];
                } else {
                    $above += $set->dt[$i];
                }
            }
        }
        $last = $sum === [] ? -1 : max(array_keys($sum));
        $perMin = [];
        for ($m = 0; $m <= $last; $m++) {
            $perMin[] = isset($sum[$m]) ? (int) round($sum[$m] / $count[$m]) : null;
        }

        return [
            'hr_per_min' => $perMin,
            'moving_s' => (int) round($moving),
            'below_s' => $target === null ? null : (int) round($below),
            'in_s' => $target === null ? null : (int) round($in),
            'above_s' => $target === null ? null : (int) round($above),
        ] + $out;
    }
}
