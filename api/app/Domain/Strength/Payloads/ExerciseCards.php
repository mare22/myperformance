<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\Cards;
use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Logbook;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;
use App\Models\StrengthSession;

/**
 * `cards` of a session: its sets grouped as the exercises card of the activity screen draws them
 * (the rules are in Cards), each with its headline, its totals and its medal, the set that was a
 * record on the day of the session (Progress::medal). The history the medals need is read once
 * for all the session's movements, whatever their number.
 */
final class ExerciseCards
{
    /**
     * @param  list<array<string, mixed>>  $lines  the session's lines, as SessionPayload ships them
     * @return list<array<string, mixed>>
     */
    public static function build(Context $ctx, StrengthSession $session, array $lines, ExerciseIndex $index): array
    {
        $cards = Cards::group($lines);
        $ids = [];
        foreach ($cards as $card) {
            $ids = [...$ids, ...($card['line']['ref'] === null ? [] : $index->get($card['line']['ref'])['ids'] ?? [])];
        }
        $log = $ids === [] ? null : Logbook::load($ctx, $index, array_values(array_unique($ids)));
        $header = SessionPayload::header($session);
        $when = ['session_id' => $header['id'], 'local_date' => $header['local_date'], 'time' => $header['time']];

        return array_map(fn (array $card) => self::card($card, $log, $when), $cards);
    }

    /**
     * @param  array{key: string, line: array<string, mixed>, line_ids: list<int>, count: string, per_side: bool, sets: list<array<string, mixed>>}  $card
     * @param  array{session_id: int, local_date: string|null, time: string|null}  $when
     * @return array<string, mixed>
     */
    private static function card(array $card, ?Logbook $log, array $when): array
    {
        ['line' => $line, 'count' => $count, 'per_side' => $side, 'sets' => $sets] = $card;
        $muscle = $line['primary_muscles'][0] ?? null;
        $addedLoad = Rules::addedLoad($line['equipment'], $line['exercise_id']);
        $medal = $log === null || $line['ref'] === null || $when['local_date'] === null ? null
            : $log->progress($line['ref'])->medal($when, $sets, Cards::measure($count, $side, $sets));

        return [
            'key' => $card['key'],
            'line_ids' => $card['line_ids'],
            'ref' => $line['ref'],
            'user_exercise_id' => $line['user_exercise_id'],
            'exercise_id' => $line['exercise_id'],
            'name' => $line['name'],
            'name_sr' => $line['name_sr'],
            'muscle' => $muscle,
            'limb' => Cards::limb($muscle, $line['equipment'], $side),
            'count' => $count,
            'per_side' => $side,
            'added_load' => $addedLoad,
            'load' => Cards::load($sets, $line['equipment'], $addedLoad),
            'totals' => Cards::totals($sets),
            'headline' => Cards::headline($count, $sets, $medal),
            'sets' => array_map(fn (array $set, int $i) => [
                'reps' => $set['reps'],
                'weight_kg' => $set['weight_kg'],
                'seconds' => $set['seconds'],
                'distance_m' => $set['distance_m'],
                'kind' => $set['kind'],
                'rpe' => $set['rpe'],
                'record' => $i === $medal,
            ], $sets, array_keys($sets)),
        ];
    }
}
