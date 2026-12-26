<?php

declare(strict_types=1);

namespace App\Domain\Profile;

use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\ZoneSets;
use App\Models\AthleteProfile;
use App\Models\JournalEntry;
use App\Models\WellnessCheckin;

/**
 * GET /api/v1/profile/training: what Settings -> Profile and zones edits. The anchors as they
 * are on file (null where nothing is), the heart-rate and pace zone sets in force today with
 * every set's date and a suggestion from the anchors, the limits the writes enforce, the last
 * weight the athlete logged, and an estimate of the maximum heart rate from the athlete's age
 * (`max_hr_estimate`: something to offer while none is on file, never a value of the profile).
 *
 * The profile weight is the one the calculations use (the energy estimate and the macro goals
 * per kilogram in Nutrition\Goals, the bodyweight ratio of the strength maxes, the coach's
 * athlete_profile tool). Weights logged in the morning check-in and the journal are a series of
 * their own and never replace it; the last one is sent here so the screen can show both.
 */
final class TrainingSettings
{
    /** @return array<string, mixed> */
    public static function show(Context $ctx): array
    {
        $profile = AthleteProfile::query()->first();
        $sets = ZoneSets::load();

        return [
            'today' => $ctx->today,
            'timezone' => $ctx->timezone,
            'anchors' => Anchors::view($profile),
            'logged_weight' => self::loggedWeight($ctx),
            'max_hr_estimate' => ZoneSuggestion::maxHrEstimate($profile, $ctx->today),
            'zones' => [
                'hr' => Zones::view($ctx, 'hr', $sets, $profile),
                'pace' => Zones::view($ctx, 'pace', $sets, $profile),
            ],
            'limits' => Anchors::LIMITS + [
                'birthdate' => [Anchors::BIRTHDATE_MIN, $ctx->today],
                'zone_count' => [Zones::MIN_ZONES, Zones::MAX_ZONES],
                'zone_bpm' => [0, Zones::HR_MAX_BPM],
                'zone_pace_s_per_km' => [Zones::PACE_MIN, Zones::PACE_MAX],
            ],
        ];
    }

    /**
     * The latest weight logged up to today: a journal weigh-in or a check-in's weight (the
     * journal's on a day that has both, as the nutrition statistics read them).
     *
     * @return array{kg: float, date: string, source: string}|null
     */
    private static function loggedWeight(Context $ctx): ?array
    {
        $checkin = WellnessCheckin::query()->where('local_date', '<=', $ctx->today)->whereNotNull('weight_kg')
            ->orderByDesc('local_date')->first(['local_date', 'weight_kg']);
        $journal = JournalEntry::query()->where('type', 'weight')->where('local_date', '<=', $ctx->today)->whereNotNull('value')
            ->orderByDesc('local_date')->orderByDesc('id')->first(['local_date', 'value']);

        $found = null;
        if ($checkin !== null) {
            $found = ['kg' => (float) $checkin->weight_kg, 'date' => $checkin->local_date->format('Y-m-d'), 'source' => 'checkin'];
        }
        if ($journal !== null && ($found === null || $journal->local_date->format('Y-m-d') >= $found['date'])) {
            $found = ['kg' => (float) $journal->value, 'date' => $journal->local_date->format('Y-m-d'), 'source' => 'journal'];
        }

        return $found;
    }
}
