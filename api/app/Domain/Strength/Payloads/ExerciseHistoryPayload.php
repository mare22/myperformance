<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\SetMath;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\StrengthSession;
use App\Models\StrengthSet;
use App\Models\UserExercise;

/**
 * GET /strength/exercises/{id}: one movement (a book entry, and every entry wrapping the same
 * catalogue row), its history and its records.
 *
 * - `sessions`: rows of the actual sets per session, newest first, a page at a time (`limit`
 *   1-50, default 10, `offset`). Never one blended number: 4 x 5 one week and 3 x 12 the next are
 *   two facts and each row says its whole.
 * - `series`: over the whole history, oldest first, one point per session: `top` = the heaviest
 *   working set in the chart's unit (kg when at least half the working sets are weighed, else
 *   reps, seconds, metres), `reps` = working repetitions (a per-side set counts both sides),
 *   `volume` = tonnage with `partial` (a weighted movement only; never a headline).
 * - `card`: the movement's max card (the same object as GET /strength/maxes), so the chart's
 *   reference lines (one-rep max, heavy line) and the tile are one number; `maxes` the ones on file.
 * - `records`: the heaviest weight at every rep count (sets and maxes; no formula).
 */
final class ExerciseHistoryPayload
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function build(Context $ctx, UserExercise $entry, array $query): array
    {
        $limit = max(1, min(50, (int) ($query['limit'] ?? 10) ?: 10));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $index = ExerciseIndex::load($ctx->today);
        $movement = $index->forBook((int) $entry->getKey());
        $ids = $movement['ids'];

        $sets = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->join('strength_session_exercises as l', function ($join) {
                $join->on('l.id', '=', 'strength_sets.strength_session_exercise_id')->on('l.user_id', '=', 'strength_sets.user_id');
            })
            ->whereIn('strength_sets.user_exercise_id', $ids)
            ->orderBy('s.local_date')->orderBy('s.id')->orderBy('l.position')->orderBy('strength_sets.set_index')
            ->select(['strength_sets.*', 'l.metric as line_metric', 'l.basis as line_basis', 's.local_date as session_date'])
            ->get();
        $sessions = StrengthSession::query()->whereIn('id', $sets->pluck('strength_session_id')->unique()->all())->get()->keyBy('id');

        $bySession = [];
        foreach ($sets as $set) {
            $sid = (int) $set->strength_session_id;
            $row = &$bySession[$sid];
            $row ??= ['sets' => [], 'metrics' => [], 'bases' => []];
            $metric = $set->line_metric ?? $movement['metric'];
            $row['sets'][] = [
                'id' => (int) $set->getKey(),
                'reps' => $set->reps,
                'weight_kg' => $set->weight_kg,
                'seconds' => $set->seconds,
                'distance_m' => $set->distance_m,
                'per_side' => (bool) $set->per_side,
                'kind' => $set->kind?->value ?? 'normal',
                'metric' => $metric,
            ];
            $row['metrics'][$metric] = true;
            if ($set->line_basis !== null) {
                $row['bases'][] = $set->line_basis;
            }
            unset($row);
        }

        $all = array_merge(...array_values(array_map(fn ($r) => $r['sets'], $bySession ?: [['sets' => []]])));
        $unit = SetMath::plotUnit($all);
        $cards = new MaxCards($ctx, $index);
        $card = $cards->card($movement['ref']);
        $oneRm = $card['one_rm']['weight_kg'] ?? null;

        $rows = [];
        $series = ['top' => [], 'reps' => [], 'volume' => []];
        $unplotted = 0;
        $best = null;
        foreach ($bySession as $sid => $r) {
            $s = $sessions->get($sid);
            $weighed = array_filter($r['sets'], fn ($x) => $x['weight_kg'] !== null) !== [];
            $metric = $weighed ? 'weight_reps' : (array_key_first($r['metrics']) ?? $movement['metric']);
            $topIndex = null;
            $topValue = null;
            foreach ($r['sets'] as $i => $one) {
                if (! SetMath::isWorking($one)) {
                    continue;
                }
                $value = SetMath::plotValue($one, $unit);
                if ($value === null) {
                    $unplotted++;

                    continue;
                }
                if ($topValue === null || $value > $topValue || ($value == $topValue && (int) $one['reps'] > (int) $r['sets'][$topIndex]['reps'])) {
                    [$topIndex, $topValue] = [$i, $value];
                }
            }
            $lead = $topIndex === null ? null : $r['sets'][$topIndex];
            $working = array_values(array_filter($r['sets'], [SetMath::class, 'isWorking']));
            $totals = SetMath::totals([['metric' => $metric, 'sets' => $r['sets']]]);
            $workingTotals = SetMath::totals([['metric' => $metric, 'sets' => $working]]);
            $date = $s?->local_date?->format('Y-m-d');
            $bases = array_unique($r['bases']);
            $rank = ['estimate' => 0, 'text' => 1, 'photo' => 2, 'athlete' => 3];
            usort($bases, fn ($a, $b) => ($rank[$a] ?? 9) <=> ($rank[$b] ?? 9));
            $rows[] = [
                'session_id' => $sid,
                'local_date' => $date,
                'time' => $s?->time === null ? null : substr((string) $s->time, 0, 5),
                'days_ago' => $date === null ? null : Dates::diff($date, $ctx->today),
                'activity_id' => $s?->activity_id,
                'status' => $s?->status->value,
                'source' => $s?->source->value,
                'basis' => $bases[0] ?? null,
                'metric' => $metric,
                'sets' => $r['sets'],
                'groups' => SetMath::groups($r['sets'], $topIndex),
                'top_set' => $lead === null ? null : ['index' => $topIndex] + $lead,
                'pct_of_max' => $lead !== null && $unit === 'kg' && $oneRm && $lead['weight_kg'] !== null
                    ? (int) round($lead['weight_kg'] / $oneRm * 100) : null,
            ];
            $series['top'][] = ['session_id' => $sid, 'local_date' => $date, 'value' => $topValue,
                'reps' => $lead['reps'] ?? null, 'weight_kg' => $lead['weight_kg'] ?? null, 'seconds' => $lead['seconds'] ?? null,
                'distance_m' => $lead['distance_m'] ?? null, 'per_side' => $lead['per_side'] ?? false];
            $series['reps'][] = ['session_id' => $sid, 'local_date' => $date, 'value' => $workingTotals['reps'], 'sets' => count($working)];
            $series['volume'][] = ['session_id' => $sid, 'local_date' => $date, 'value' => $totals['tonnage_kg'], 'partial' => $totals['tonnage_partial']];
            if ($topValue !== null && ($best === null || $topValue > $best['value'])) {
                $best = ['value' => $topValue, 'local_date' => $date, 'session_id' => $sid, 'reps' => $lead['reps'],
                    'weight_kg' => $lead['weight_kg'], 'seconds' => $lead['seconds'], 'distance_m' => $lead['distance_m']];
            }
        }
        $newest = array_reverse($rows);
        $records = SetMath::records(array_map(fn ($c) => [
            'reps' => $c['reps'], 'weight_kg' => $c['weight_kg'], 'local_date' => $c['local_date'],
            'session_id' => $c['session_id'], 'tested' => $c['source'] === 'tested',
        ], $cards->candidates($movement['ref'])));

        $caveats = [];
        if ($rows === []) {
            $caveats[] = ['code' => 'no_sets', 'text' => 'no set of this movement on file yet: no trend and no records'];
        } elseif (count($rows) < 3) {
            $caveats[] = ['code' => 'few_points', 'n' => count($rows), 'text' => 'fewer than three sessions: a list of measurements, not a trend'];
        }
        if ($unplotted > 0) {
            $caveats[] = ['code' => 'unplotted', 'n' => $unplotted, 'unit' => $unit, 'text' => 'working sets without a value in the chart\'s unit are in the history, not on the chart'];
        }
        if ($rows !== [] && $unit === 'kg' && $card !== null && $card['one_rm'] === null) {
            $caveats[] = ['code' => 'no_single', 'text' => 'no single and no test on file: no one-rep max line and no percentages'];
        }

        return [
            'exercise' => ExerciseIndex::shape($movement) + [
                'book' => ['key' => $movement['key'], 'aliases' => $movement['book_aliases'], 'note' => $movement['note'],
                    'version' => $movement['version'], 'source' => $movement['source'], 'own' => $movement['exercise_id'] === null],
            ],
            'card' => $card,
            'maxes' => $cards->maxesOf($movement['ref']),
            'total' => count($rows),
            'offset' => $offset,
            'limit' => $limit,
            'has_more' => $offset + $limit < count($rows),
            'sessions' => array_slice($newest, $offset, $limit),
            'series' => $series,
            'plot' => [
                'unit' => $unit,
                'unplotted_sets' => $unplotted,
                'one_rm_kg' => $unit === 'kg' ? $oneRm : null,
                'heavy_kg' => $unit === 'kg' ? ($card['heavy']['threshold_kg'] ?? null) : null,
                'best' => $best,
            ],
            'records' => $records,
            'totals' => [
                'sessions' => count($rows),
                'sets' => count($all),
                'working_sets' => count(array_filter($all, [SetMath::class, 'isWorking'])),
                'first_date' => $rows[0]['local_date'] ?? null,
                'last_date' => $newest[0]['local_date'] ?? null,
            ],
            'caveats' => $caveats,
        ];
    }
}
