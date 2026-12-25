<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\Cards;
use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;

/**
 * GET /strength/exercises?q=&limit=: the exercises a session can be given. Without a query the ones
 * the user has trained, most recent first; with one every exercise it matches, in the book and
 * the catalogue (ExerciseIndex::search). A row says what an empty card of it starts as: what its
 * sets are counted in and whether they are per side, as most of them were the last time.
 */
final class ExercisePickerPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, array $query): array
    {
        [$q, $limit] = ExerciseSearchPayload::asked($query);
        // without a query the trained ones stand first, so the limit takes none of them for the
        // rest of the book, which is left out
        $hits = array_values(array_filter(ExerciseIndex::load($ctx->today)->search($q, $limit),
            fn (array $m) => $m['matched'] !== null || $m['sessions'] > 0));
        $last = ExerciseSearchPayload::lastSets($hits);

        return ['q' => $q, 'limit' => $limit, 'exercises' => array_map(fn (array $m) => self::row($m, $last[$m['ref']]['sets'] ?? []), $hits)];
    }

    /**
     * @param  array<string, mixed>  $m  a movement of the index
     * @param  list<array<string, mixed>>  $sets  its latest session's
     * @return array<string, mixed>
     */
    private static function row(array $m, array $sets): array
    {
        $usual = null;
        foreach (Cards::group([['id' => 0, 'ref' => $m['ref'], 'metric' => $m['metric'], 'sets' => $sets]]) as $card) {
            $usual = $usual === null || count($card['sets']) > count($usual['sets']) ? $card : $usual;
        }
        $muscle = $m['primary'][0] ?? null;
        $side = $usual['per_side'] ?? false;
        $addedLoad = Rules::addedLoad($m['equipment'], $m['slug']);

        return [
            'user_exercise_id' => $m['user_exercise_id'],
            'exercise_id' => $m['slug'],
            'name' => $m['name'],
            'name_sr' => $m['name_sr'],
            'muscle' => $muscle,
            'limb' => Cards::limb($muscle, $m['equipment'], $side),
            'count' => $usual['count'] ?? Cards::countOf($m['metric'], []),
            'per_side' => $side,
            'added_load' => $addedLoad,
            'load' => Cards::load([], $m['equipment'], $addedLoad),
            'last_date' => $m['last_date'],
        ];
    }
}
