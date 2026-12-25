<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Training\Payloads\Context;
use App\Models\StrengthSession;
use App\Models\StrengthSet;

/**
 * The coach's strength tool: the search of the user's exercise book and the catalogue (`q`,
 * `limit`) and the exact resolution of a typed name. See ExerciseIndex for the matching rules. A
 * result that the user has trained carries `last`: the sets of the latest session with it.
 */
final class ExerciseSearchPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function search(Context $ctx, array $query): array
    {
        [$q, $limit] = self::asked($query);
        $index = ExerciseIndex::load($ctx->today);
        $hits = $index->search($q, $limit);
        $last = self::lastSets($hits);

        return [
            'q' => $q,
            'limit' => $limit,
            'results' => array_map(fn (array $m) => ExerciseIndex::shape($m) + [
                'matched' => $m['matched'] === null ? null : ['field' => $m['matched']['field'], 'text' => $m['matched']['text'], 'exact' => $m['matched']['tier'] === 0],
                'last' => $last[$m['ref']] ?? null,
            ], $hits),
        ];
    }

    /**
     * What a search asks for: the words (80 characters at most) and 1 to 50 rows, 20 unless said.
     *
     * @param  array<string, mixed>  $query
     * @return array{0: string, 1: int}
     */
    public static function asked(array $query): array
    {
        $limit = is_numeric($query['limit'] ?? null) ? (int) $query['limit'] : 0;

        return [is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 80) : '', max(1, min(50, $limit ?: 20))];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function resolve(Context $ctx, array $query): array
    {
        $name = is_string($query['name'] ?? null) ? mb_substr(trim($query['name']), 0, 120) : '';
        $index = ExerciseIndex::load($ctx->today);
        $found = $index->resolve($name);
        $last = $found['movement'] !== null ? self::lastSets([$found['movement']]) : [];

        return [
            'name' => $name,
            'state' => $found['state'],
            'exercise' => $found['movement'] === null ? null
                : ExerciseIndex::shape($found['movement']) + ['last' => $last[$found['movement']['ref']] ?? null],
            'candidates' => array_map([ExerciseIndex::class, 'shape'], $found['candidates']),
        ];
    }

    /**
     * The latest session's sets per trained movement among $movements.
     *
     * @param  list<array<string, mixed>>  $movements
     * @return array<string, array<string, mixed>> by ref
     */
    public static function lastSets(array $movements): array
    {
        $owner = [];
        foreach ($movements as $m) {
            if ($m['sessions'] > 0) {
                foreach ($m['ids'] as $id) {
                    $owner[$id] = $m['ref'];
                }
            }
        }
        if ($owner === []) {
            return [];
        }
        $marks = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->whereIn('strength_sets.user_exercise_id', array_keys($owner))
            ->groupBy('strength_sets.user_exercise_id')
            ->selectRaw("strength_sets.user_exercise_id as ue, max(to_char(s.local_date, 'YYYY-MM-DD') || '|' || lpad(s.id::text, 19, '0')) as mark")
            ->toBase()->get();
        $best = [];
        foreach ($marks as $row) {
            $ref = $owner[(int) $row->ue];
            if (! isset($best[$ref]) || $row->mark > $best[$ref]) {
                $best[$ref] = $row->mark;
            }
        }
        $sessionIds = array_values(array_unique(array_map(fn ($m) => (int) explode('|', $m)[1], $best)));
        $sessions = StrengthSession::query()->whereIn('id', $sessionIds)->get(['id', 'local_date'])->keyBy('id');
        $sets = StrengthSet::query()->whereIn('strength_session_id', $sessionIds)->whereIn('user_exercise_id', array_keys($owner))
            ->orderBy('position')->orderBy('set_index')->orderBy('id')->get();
        $out = [];
        foreach ($best as $ref => $mark) {
            $sid = (int) explode('|', $mark)[1];
            $mine = $sets->filter(fn (StrengthSet $s) => (int) $s->strength_session_id === $sid && ($owner[(int) $s->user_exercise_id] ?? null) === $ref);
            $out[$ref] = [
                'session_id' => $sid,
                'local_date' => $sessions->get($sid)?->local_date?->format('Y-m-d'),
                'sets' => $mine->map(fn (StrengthSet $s) => [
                    'reps' => $s->reps, 'weight_kg' => $s->weight_kg, 'seconds' => $s->seconds, 'distance_m' => $s->distance_m,
                    'per_side' => (bool) $s->per_side, 'kind' => $s->kind?->value ?? 'normal',
                ])->values()->all(),
            ];
        }

        return $out;
    }
}
