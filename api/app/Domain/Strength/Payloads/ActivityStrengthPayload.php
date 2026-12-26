<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\StrengthSession;

/**
 * GET /strength/activities/{id}: the strength block of an activity (the exercises card on
 * /training/:id). A gym activity with nothing logged still answers: that is the empty state and
 * the one action it offers (`can_log`: its session can be typed, POST /strength/sessions), plus
 * the standalone sessions of that day that could be it (`candidates`: link one with
 * PATCH /strength/sessions/{id} {activity_id}). Only a gym sport carries sets (`is_gym`). The
 * coach's activity tool reads it too, without the session's `cards`.
 */
final class ActivityStrengthPayload
{
    /** @return array<string, mixed> */
    public static function build(Context $ctx, Activity $activity, bool $cards = false): array
    {
        $activity->loadMissing(['metrics', 'sessionRpe']);
        $isGym = in_array($activity->sport_type, Activity::GYM, true);
        /** @var StrengthSession|null $session */
        $session = StrengthSession::query()->where('activity_id', $activity->getKey())->first();
        $index = ExerciseIndex::load($ctx->today);
        $candidates = [];
        if ($isGym && $session === null && $activity->local_date !== null) {
            $standalone = StrengthSession::query()->recorded()->whereNull('activity_id')
                ->where('local_date', $activity->local_date->format('Y-m-d'))->orderBy('time')->orderBy('id')->get();
            $lines = SessionPayload::lines($standalone->modelKeys(), $index);
            foreach ($standalone as $s) {
                $mine = $lines[$s->getKey()] ?? [];
                $movements = [];
                foreach (array_slice($mine, 0, 6) as $l) {
                    $movements[$l['name']] ??= ['name' => $l['name'], 'name_sr' => $l['name_sr']];
                }
                $candidates[] = SessionPayload::header($s) + [
                    'exercises' => $mine === [] ? null : count($mine),
                    'names' => array_values(array_unique(array_map(fn ($l) => $l['name'], array_slice($mine, 0, 6)))),
                    'movements' => array_values($movements),
                ];
            }
        }

        return [
            'activity' => SessionPayload::activityRow($activity, true),
            'is_gym' => $isGym,
            'session' => match (true) {
                $session === null => null,
                $cards => SessionPayload::withCards($ctx, $session, $index),
                default => SessionPayload::build($ctx, $session, $index),
            },
            'candidates' => $candidates,
            'can_log' => $isGym && $session === null,
        ];
    }
}
