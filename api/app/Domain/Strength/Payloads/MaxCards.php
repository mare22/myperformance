<?php

declare(strict_types=1);

namespace App\Domain\Strength\Payloads;

use App\Domain\Strength\ExerciseIndex;
use App\Domain\Strength\Rules;
use App\Domain\Strength\SetMath;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\StrengthMax;
use App\Models\StrengthSet;

/**
 * The max card of a movement: what answers a gym board's "3 x 12 at 55-60 % of max". Nothing on
 * it is a model.
 *
 * - **The heaviest weight wins, not the rep count.** The one-rep max (`one_rm`) is the heaviest
 *   single on file: a max with reps 1 (`strength_maxes`; tested, or a logged single) or a logged
 *   working set of one repetition. At the same weight a test wins over a logged single, then the
 *   newer date.
 * - **No single, no one-rep max.** `one_rm` is then null, the card carries only the heaviest set
 *   and its reps ("5 x 70 kg") with the caveat `no_single`, and `percentages` is empty: a table
 *   off a five-rep set would rest on an estimated one-rep max, and a card holds only what was
 *   lifted (the estimate is the Strength page's progress line and nothing else, SetMath::estimate).
 * - `heaviest` is the heaviest set ever; `heaviest_differs` when it is not the single, and the
 *   caveat `heavier_set` when it is heavier than the single (the max is at least that, the
 *   percentages run low).
 * - Percentages of the one-rep max, 40-100 % in 5 % steps, rounded to the nearest 2,5 kg (exact
 *   kilograms beside), plates per side of a 20 kg bar on a barbell lift.
 * - `heavy`: the last set at 80 % of the max or more, and the heaviest since when that was more
 *   than a week ago (one heavy set a week holds strength).
 *
 * Warm-ups, bodyweight sets (null kg) and anything but weight-and-reps lines never enter a card.
 */
final class MaxCards
{
    /** @var array<string, list<array<string, mixed>>> logged working sets by movement ref */
    private array $logged = [];

    /** @var array<string, list<array<string, mixed>>> maxes on file by movement ref */
    private array $tested = [];

    private ?float $bodyMass;

    public function __construct(private readonly Context $ctx, private readonly ExerciseIndex $index)
    {
        $metricOf = [];
        $rows = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->join('strength_session_exercises as l', function ($join) {
                $join->on('l.id', '=', 'strength_sets.strength_session_exercise_id')->on('l.user_id', '=', 'strength_sets.user_id');
            })
            ->whereNotNull('strength_sets.weight_kg')
            ->whereNotNull('strength_sets.user_exercise_id')
            ->where('strength_sets.reps', '>=', 1)
            ->where('strength_sets.kind', '!=', 'warmup')
            ->where('s.local_date', '<=', $ctx->today)
            ->select(['strength_sets.user_exercise_id as ue', 'strength_sets.weight_kg', 'strength_sets.reps', 'strength_sets.per_side',
                's.local_date', 's.id as session_id', 'l.metric'])
            ->toBase()->get();
        foreach ($rows as $row) {
            $movement = $index->forBook((int) $row->ue);
            if ($movement === null) {
                continue;
            }
            $metric = $row->metric ?? $movement['metric'];
            if ($metric !== 'weight_reps') {
                continue;
            }
            $this->logged[$movement['ref']][] = [
                'weight_kg' => round((float) $row->weight_kg, 2),
                'reps' => (int) $row->reps,
                'per_side' => (bool) $row->per_side,
                'local_date' => substr((string) $row->local_date, 0, 10),
                'source' => 'logged',
                'session_id' => (int) $row->session_id,
                'max_id' => null,
                'body_mass_kg' => null,
            ];
        }
        foreach (StrengthMax::query()->where('local_date', '<=', $ctx->today)->orderBy('local_date')->orderBy('id')->get() as $max) {
            $movement = $index->forBook((int) $max->user_exercise_id);
            if ($movement === null) {
                continue;
            }
            $this->tested[$movement['ref']][] = [
                'weight_kg' => round((float) $max->weight_kg, 2),
                'reps' => (int) $max->reps,
                'per_side' => false,
                'local_date' => $max->local_date->format('Y-m-d'),
                'source' => $max->tested ? 'tested' : 'logged',
                'session_id' => null,
                'max_id' => (int) $max->getKey(),
                'body_mass_kg' => $max->body_mass_kg,
                'note' => $max->note,
                'version' => (int) ($max->version ?? 1),
            ];
        }
        $mass = $ctx->user->athleteProfile?->weight_kg;
        $this->bodyMass = $mass !== null && $mass > 0 ? (float) $mass : null;
    }

    public function bodyMass(): ?float
    {
        return $this->bodyMass;
    }

    /** @return list<string> refs of every movement with a max on file */
    public function testedRefs(): array
    {
        return array_keys($this->tested);
    }

    /** @return list<array<string, mixed>> the maxes on file of a movement, oldest first */
    public function maxesOf(string $ref): array
    {
        return array_map(fn ($m) => [
            'id' => $m['max_id'], 'version' => $m['version'], 'local_date' => $m['local_date'], 'weight_kg' => $m['weight_kg'],
            'reps' => $m['reps'], 'tested' => $m['source'] === 'tested', 'body_mass_kg' => $m['body_mass_kg'], 'note' => $m['note'],
        ], $this->tested[$ref] ?? []);
    }

    /** @return list<array<string, mixed>> logged working sets and maxes, for the record table */
    public function candidates(string $ref): array
    {
        return [...($this->logged[$ref] ?? []), ...($this->tested[$ref] ?? [])];
    }

    /** @return array<string, mixed>|null the card, or null without a weighed set or a max */
    public function card(string $ref): ?array
    {
        $movement = $this->index->get($ref);
        $logged = $this->logged[$ref] ?? [];
        $tested = $this->tested[$ref] ?? [];
        $pool = [...$logged, ...$tested];
        if ($movement === null || $pool === []) {
            return null;
        }
        $singles = array_values(array_filter($pool, fn ($c) => $c['reps'] === 1));
        $oneRm = null;
        foreach ($singles as $c) {
            if ($oneRm === null || [$c['weight_kg'], $c['source'] === 'tested', $c['local_date']] > [$oneRm['weight_kg'], $oneRm['source'] === 'tested', $oneRm['local_date']]) {
                $oneRm = $c;
            }
        }
        $sorted = $pool;
        usort($sorted, fn ($a, $b) => [-$a['weight_kg'], -$a['reps'], $a['local_date']] <=> [-$b['weight_kg'], -$b['reps'], $b['local_date']]);
        $heaviest = $sorted[0];
        $differs = $oneRm === null || ! ($heaviest['weight_kg'] == $oneRm['weight_kg'] && $heaviest['reps'] === 1);

        $latest = null;
        foreach ($tested as $m) {
            if ($m['source'] === 'tested' && ($latest === null || [$m['local_date'], $m['weight_kg']] > [$latest['local_date'], $latest['weight_kg']])) {
                $latest = $m;
            }
        }
        $latestDiffers = $latest !== null && ! ($oneRm !== null && $oneRm['source'] === 'tested'
            && $oneRm['weight_kg'] == $latest['weight_kg'] && $oneRm['local_date'] === $latest['local_date']);

        $caveats = [];
        if ($oneRm === null) {
            $caveats[] = ['code' => 'no_single', 'text' => 'no single and no test on file: no one-rep max and no percentages; this is the heaviest set, not a max'];
        } else {
            if ($oneRm['source'] === 'logged') {
                $caveats[] = ['code' => 'logged_single', 'text' => 'the one-rep max is a single from training, not a test: if it was not all-out, the real max is higher'];
            }
            if ($heaviest['weight_kg'] > $oneRm['weight_kg']) {
                $caveats[] = ['code' => 'heavier_set', 'weight_kg' => $heaviest['weight_kg'], 'reps' => $heaviest['reps'],
                    'local_date' => $heaviest['local_date'],
                    'text' => 'a heavier set than this single is on file: the max is at least that, the percentages run low'];
            }
        }
        $dates = null;
        if ($oneRm !== null) {
            $same = array_filter($singles, fn ($c) => $c['weight_kg'] == $oneRm['weight_kg']);
            $dates = [
                'tested' => array_values(array_unique(array_map(fn ($c) => $c['local_date'], array_filter($same, fn ($c) => $c['source'] === 'tested')))),
                'logged' => array_values(array_unique(array_map(fn ($c) => $c['local_date'], array_filter($same, fn ($c) => $c['source'] === 'logged')))),
            ];
            sort($dates['tested']);
            sort($dates['logged']);
        }
        $barbell = ($movement['equipment'] ?? null) === 'barbell';

        return [
            'ref' => $ref,
            'user_exercise_id' => $movement['user_exercise_id'],
            'exercise_id' => $movement['slug'],
            'name' => $movement['name'],
            'name_sr' => $movement['name_sr'],
            'pattern' => $movement['pattern'],
            'equipment' => $movement['equipment'],
            'key_lift' => $movement['key_lift'],
            'last_date' => $movement['last_date'],
            'sessions' => $movement['sessions'],
            'one_rm' => $oneRm === null ? null : self::point($oneRm),
            'one_rm_dates' => $dates,
            'bodyweight_ratio' => $oneRm !== null && $this->bodyMass !== null ? round($oneRm['weight_kg'] / $this->bodyMass, 2) : null,
            'heaviest' => self::point($heaviest),
            'heaviest_differs' => $differs,
            'latest_test' => $latest === null ? null : self::point($latest),
            'latest_test_differs' => $latestDiffers,
            'heavy' => $oneRm === null ? null : $this->heavy($oneRm, $logged, $tested),
            'percentages' => $oneRm === null ? [] : SetMath::percentages($oneRm['weight_kg'], $barbell),
            'caveats' => $caveats,
        ];
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private static function point(array $c): array
    {
        return [
            'weight_kg' => $c['weight_kg'],
            'reps' => $c['reps'],
            'per_side' => $c['per_side'],
            'local_date' => $c['local_date'],
            'source' => $c['source'],
            'session_id' => $c['session_id'],
            'max_id' => $c['max_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $oneRm
     * @param  list<array<string, mixed>>  $logged
     * @param  list<array<string, mixed>>  $tested
     * @return array<string, mixed>
     */
    private function heavy(array $oneRm, array $logged, array $tested): array
    {
        $threshold = round($oneRm['weight_kg'] * Rules::HEAVY_PCT / 100.0, 2);
        $last = null;
        foreach ([...$logged, ...$tested] as $c) {
            if ($c['weight_kg'] >= $threshold - 1e-9 && ($last === null || [$c['local_date'], $c['weight_kg']] > [$last['local_date'], $last['weight_kg']])) {
                $last = $c;
            }
        }
        $days = $last === null ? null : Dates::diff($last['local_date'], $this->ctx->today);
        $since = null;
        $sessionsSince = null;
        if ($last !== null) {
            $after = array_values(array_filter($logged, fn ($c) => $c['local_date'] > $last['local_date']));
            $sessionsSince = count(array_unique(array_map(fn ($c) => $c['session_id'], $after)));
            if ($days !== null && $days > Rules::MAINTENANCE_DAYS && $after !== []) {
                usort($after, fn ($a, $b) => [-$a['weight_kg'], -$a['reps'], $a['local_date']] <=> [-$b['weight_kg'], -$b['reps'], $b['local_date']]);
                $top = $after[0];
                $since = ['weight_kg' => $top['weight_kg'], 'reps' => $top['reps'], 'local_date' => $top['local_date'],
                    'pct' => (int) round($top['weight_kg'] / $oneRm['weight_kg'] * 100)];
            }
        }

        return [
            'pct' => Rules::HEAVY_PCT,
            'threshold_kg' => $threshold,
            'last' => $last === null ? null : self::point($last) + ['days_ago' => $days],
            'within_window' => $days !== null && $days <= Rules::MAINTENANCE_DAYS,
            'window_days' => Rules::MAINTENANCE_DAYS,
            'since' => $since,
            'weighed_sessions_since' => $sessionsSince,
        ];
    }
}
