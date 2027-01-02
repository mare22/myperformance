<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Domain\Training\Payloads\Dates;

/**
 * One exercise as the Strength page reads it: its sessions, what it is measured in, the top set of
 * a session, its direction and trend, whether it is regular, its records and the line of its
 * chart. Pure: the sessions, the maxes on file and "today" are handed in, nothing is read here.
 *
 * - **Sessions** are the exercise's sets grouped per gym session, oldest first. A session's top
 *   set is the best working set of the exercise's measure (Measure::top), or, when the session
 *   has none in it, of the measure most of that session's own working sets have. Warm-ups are
 *   shown and nothing else: they lead nothing, count nowhere and set no record.
 * - **A max on file** (strength_maxes) is a set on its date for the estimate and the records,
 *   never a session: it is in no session count and no list, but a day that holds only a max is a
 *   point of the estimate line.
 * - **Windows** are counted in days with today as day 1: the last window is days 1 to
 *   Rules::WINDOW_DAYS, the one before it the next WINDOW_DAYS.
 * - **The estimate line** (a weighed measure of up to Rules::EST_MAX_REPS repetitions, never an
 *   added-load exercise): at each day with an estimate, the highest estimate of the WINDOW_DAYS
 *   days ending there. A gap of more than WINDOW_DAYS days between two such days breaks the line,
 *   and its last value is the headline until that day is more than WINDOW_DAYS days old. Every
 *   other exercise is drawn as each day's top set in its own unit, with no estimate.
 */
final class Progress
{
    /** @var list<array<string, mixed>> sessions with a set of the exercise, oldest first */
    private array $sessions;

    /** @var array<string, list<array<string, mixed>>> maxes on file as sets, by local date */
    private array $maxes = [];

    private Measure $measure;

    /** @var array{0: string|null, 1: Measure|null}|null the direction and the series it was read in */
    private ?array $read = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $line = null;

    /** @var array<string, list<array<string, mixed>>> the exercise day by day, by the key of the series read */
    private array $days = [];

    /**
     * @param  list<array<string, mixed>>  $sessions  {session_id, client_id, activity_id, local_date, time, sets: [{reps, weight_kg, seconds, distance_m, per_side, kind, rpe}]}
     * @param  list<array{local_date: string, weight_kg: float, reps: int}>  $maxes
     * @param  string  $metric  the movement's own metric: its measure while it has no working set
     * @param  bool  $trains  whether its sets can count for its muscles at all (Rules::trainsMuscles)
     */
    public function __construct(
        array $sessions,
        array $maxes,
        string $metric,
        public readonly bool $addedLoad,
        public readonly bool $band,
        public readonly string $today,
        public readonly bool $trains = true,
    ) {
        $sessions = array_values(array_filter($sessions, fn (array $s) => $s['local_date'] <= $today && $s['sets'] !== []));
        usort($sessions, fn (array $a, array $b) => self::order($a) <=> self::order($b));
        $this->sessions = $sessions;
        foreach ($maxes as $max) {
            if ($max['local_date'] <= $today) {
                $this->maxes[$max['local_date']][] = ['reps' => (int) $max['reps'], 'weight_kg' => (float) $max['weight_kg'],
                    'seconds' => null, 'distance_m' => null, 'per_side' => false, 'kind' => 'normal', 'rpe' => null];
            }
        }
        ksort($this->maxes);
        $this->measure = Measure::ofExercise($this->sessions, $addedLoad, $today) ?? Measure::of($metric);
    }

    /**
     * Sessions in the order they happened: the date, the time (one without sorts first), the id.
     *
     * @param  array<string, mixed>  $session
     * @return list<mixed>
     */
    public static function order(array $session): array
    {
        return [$session['local_date'], (string) ($session['time'] ?? ''), (int) ($session['session_id'] ?? 0)];
    }

    public function measure(): Measure
    {
        return $this->measure;
    }

    /** @return list<array<string, mixed>> oldest first */
    public function sessions(): array
    {
        return $this->sessions;
    }

    /** @return array<string, mixed>|null the latest session */
    public function last(): ?array
    {
        return $this->sessions === [] ? null : $this->sessions[count($this->sessions) - 1];
    }

    /**
     * A session's sets as a screen draws them: its top set (null when it has no working set) and,
     * per set, whether it is tinted as the heaviest (Measure::leads).
     *
     * @param  list<array<string, mixed>>  $sets
     * @return array{top: array<string, mixed>|null, leads: list<bool>}
     */
    public function reading(array $sets): array
    {
        $measure = $this->measure;
        $top = $measure->top($sets);
        if ($top === null) {
            [$own] = Measure::commonest($sets, $this->addedLoad);
            $measure = $own ?? $measure;
            $top = $measure->top($sets);
        }

        return ['top' => $top === null ? null : $top['set'], 'leads' => $measure->leads($sets)];
    }

    /** @return list<int> hard sets per session, in the order of sessions() */
    public function hardSets(): array
    {
        return HardSets::count($this->sessions, $this->addedLoad, $this->band, $this->trains);
    }

    /** Regular: REGULAR_SESSIONS sessions in the last HISTORY_DAYS days, or REGULAR_RECENT_SESSIONS in the last REGULAR_RECENT_DAYS. */
    public function regular(): bool
    {
        return count($this->window(1, Rules::HISTORY_DAYS)) >= Rules::REGULAR_SESSIONS
            || count($this->window(1, Rules::REGULAR_RECENT_DAYS)) >= Rules::REGULAR_RECENT_SESSIONS;
    }

    /**
     * Up, level or down (Direction), or null: too few sessions, or a band exercise. An added-load
     * exercise is read in both its series, loaded and unloaded.
     */
    public function direction(): ?string
    {
        return $this->read()[0];
    }

    /**
     * The small line beside a direction: one value per day trained in the last two windows,
     * oldest first, the day's estimate for an estimated measure and its top set's value in the
     * measure's unit otherwise. It is drawn from the series the direction was read in, so the two
     * never contradict each other: for an added-load exercise that is its loaded sets (kg) or its
     * unloaded ones (repetitions), whichever said so. Null without a direction or without two
     * values to join.
     *
     * @return list<float>|null
     */
    public function trend(): ?array
    {
        [$direction, $series] = $this->read();
        if ($direction === null || $series === null) {
            return null;
        }
        $values = [];
        foreach ($this->days($series) as $day) {
            if ($this->day($day['local_date']) <= 2 * Rules::WINDOW_DAYS) {
                $values[] = round($day['value'], 2);
            }
        }

        return count($values) < 2 ? null : $values;
    }

    /**
     * The records (Records), from the second session on: one session is a first time, not a
     * record.
     *
     * @return list<array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}>
     */
    public function records(): array
    {
        if (count($this->sessions) < 2) {
            return [];
        }

        return Records::of($this->measure, [...self::candidates($this->sessions), ...$this->maxesUpTo($this->today)], $this->addedLoad);
    }

    /**
     * The one set of a session that was a record on its own day: of the records (Records) the
     * exercise had once that session was done, those set in it, the heaviest, then the one with
     * the most repetitions (seconds, metres). What came later takes nothing away: a record beaten
     * since was still one that day. A first time beats nothing, so there is none in the first
     * session with such sets, and none for a set that only drops the added weight
     * (`onlyUnloaded`).
     *
     * @param  array<string, mixed>  $session  {session_id, local_date, time}
     * @param  list<array<string, mixed>>  $sets  the sets of it to choose from, in order
     * @param  Measure  $measure  the kind of set they are
     * @return int|null 0-based into $sets
     */
    public function medal(array $session, array $sets, Measure $measure): ?int
    {
        $before = self::candidates(array_filter($this->sessions, fn (array $s) => self::order($s) < self::order($session)));
        if (Records::of($measure, $before, $this->addedLoad) === []) {
            return null;
        }
        $own = array_map(fn (array $set, int $i) => ['index' => $i] + $set, $sets, array_keys($sets));
        $maxes = $this->maxesUpTo($session['local_date']);
        $done = [...$before, ...self::candidates([['sets' => $own] + $session]), ...$maxes];
        $best = null;
        foreach (Records::of($measure, $done, $this->addedLoad) as ['set' => $set]) {
            if (! isset($set['index']) || $this->onlyUnloaded($set, [...$before, ...$maxes], $measure->perSide)) {
                continue;
            }
            $rank = [(float) ($set['weight_kg'] ?? 0.0), (float) ($set['distance_m'] ?? $set['seconds'] ?? $set['reps'] ?? 0.0)];
            if ($best === null || $rank > $best[0]) {
                $best = [$rank, $set['index']];
            }
        }

        return $best[1] ?? null;
    }

    /**
     * Whether a set of an added-load exercise is the first with the body alone and no step
     * forward either: a set with weight on it had as many repetitions before.
     *
     * @param  array<string, mixed>  $set
     * @param  list<array{set: array<string, mixed>, local_date: string}>  $before
     */
    private function onlyUnloaded(array $set, array $before, bool $perSide): bool
    {
        $unloaded = Measure::of('reps', $perSide);
        $loaded = Measure::of('weight_reps', $perSide);
        if (! $this->addedLoad || ! $unloaded->holds($set)) {
            return false;
        }
        $beaten = false;
        foreach ($before as ['set' => $earlier]) {
            if ($unloaded->holds($earlier)) {
                return false;
            }
            $beaten = $beaten || ($loaded->holds($earlier) && (int) $earlier['reps'] >= (int) $set['reps']);
        }

        return $beaten;
    }

    /**
     * The working sets of some sessions as Records reads them, in order, each with the activity
     * of its session.
     *
     * @param  array<array<string, mixed>>  $sessions
     * @return list<array{set: array<string, mixed>, local_date: string, activity_id: int|null}>
     */
    private static function candidates(array $sessions): array
    {
        $out = [];
        foreach ($sessions as $session) {
            foreach (array_filter($session['sets'], [SetMath::class, 'isWorking']) as $set) {
                $out[] = ['set' => $set, 'local_date' => $session['local_date'], 'activity_id' => $session['activity_id'] ?? null];
            }
        }

        return $out;
    }

    /** @return list<array{set: array<string, mixed>, local_date: string}> the maxes on file up to a date, as sets */
    private function maxesUpTo(string $date): array
    {
        $out = [];
        foreach ($this->maxes as $day => $sets) {
            foreach ($day <= $date ? $sets : [] as $set) {
                $out[] = ['set' => $set, 'local_date' => $day];
            }
        }

        return $out;
    }

    /**
     * The record of the last WINDOW_DAYS days to announce. A record dated on the day of the first
     * session, or before it (a max on file), beat nothing, so it is in the table and is not news.
     *
     * @return array{reps: int|null, set: array<string, mixed>, local_date: string, activity_id: int|null}|null
     */
    public function newRecord(): ?array
    {
        $first = $this->sessions[0]['local_date'] ?? null;
        $beaten = array_values(array_filter($this->records(), fn (array $record) => $first !== null && $record['local_date'] > $first));

        return Records::newest($beaten, $this->today);
    }

    /** Whether the exercise is drawn as an estimate (and has a headline) or as its top sets. */
    public function estimated(): bool
    {
        return $this->measure->metric === 'weight_reps' && $this->measure->estimated;
    }

    /**
     * The chart's line over the whole history, oldest first, a point per day trained:
     * {local_date, value, breaks_before, top} where `top` is the best real set of that day (its
     * maxes on file included for an estimate). An estimated measure: the rolling best estimate;
     * any other: the day's top set in the measure's unit.
     *
     * @return list<array{local_date: string, value: float, breaks_before: bool, top: array<string, mixed>}>
     */
    public function line(): array
    {
        if ($this->line !== null) {
            return $this->line;
        }
        $points = $this->days();
        if ($this->estimated()) {
            $days = $points;
            foreach ($days as $i => $day) {
                $from = Dates::shift($day['local_date'], -(Rules::WINDOW_DAYS - 1));
                for ($j = $i - 1; $j >= 0 && $days[$j]['local_date'] >= $from; $j--) {
                    $points[$i]['value'] = max($points[$i]['value'], $days[$j]['value']);
                }
            }
        }
        $previous = null;
        foreach ($points as &$point) {
            $point['breaks_before'] = $previous !== null && Dates::diff($previous, $point['local_date']) > Rules::WINDOW_DAYS;
            $previous = $point['local_date'];
        }
        unset($point);

        return $this->line = $points;
    }

    /**
     * The chart's points: the line's last $days days (today is day 1).
     *
     * @return list<array{local_date: string, value: float, breaks_before: bool, top: array<string, mixed>}>
     */
    public function points(int $days = Rules::CHART_DAYS): array
    {
        return array_values(array_filter($this->line(), fn (array $point) => $this->day($point['local_date']) <= $days));
    }

    /**
     * The headline "≈ N kg": the estimate line's last value, null for an exercise that is not
     * estimated and once that day is more than WINDOW_DAYS days old.
     */
    public function estimate(): ?float
    {
        $line = $this->estimated() ? $this->line() : [];
        $last = $line === [] ? null : $line[count($line) - 1];

        return $last === null || Dates::diff($last['local_date'], $this->today) > Rules::WINDOW_DAYS ? null : $last['value'];
    }

    /**
     * The direction and the series it was read in. An added-load exercise has two series, its
     * loaded and its unloaded sets: each is read on its own and Direction::either joins the two
     * answers, which is always the answer of one of them. That one is the series of the trend;
     * when both say the same it is the one the exercise is measured in.
     *
     * @return array{0: string|null, 1: Measure|null}
     */
    private function read(): array
    {
        if ($this->read !== null) {
            return $this->read;
        }
        $own = $this->measure;
        if ($this->band && $own->metric === 'reps') {
            return $this->read = [null, null];
        }
        if (! $this->addedLoad || ! in_array($own->metric, ['weight_reps', 'reps'], true)) {
            $direction = $this->directionIn($own);

            return $this->read = [$direction, $direction === null ? null : $own];
        }
        $series = [Measure::of($own->metric, $own->perSide), Measure::of($own->metric === 'reps' ? 'weight_reps' : 'reps', $own->perSide)];
        $answers = [$this->directionIn($series[0]), $this->directionIn($series[1])];
        $direction = Direction::either(...$answers);
        if ($direction === null) {
            return $this->read = [null, null];
        }

        return $this->read = [$direction, $answers[0] === $direction ? $series[0] : $series[1]];
    }

    private function directionIn(Measure $measure): ?string
    {
        $series = fn (array $sessions) => array_map(
            fn (array $session) => array_values(array_filter($session['sets'], fn (array $set) => $measure->holds($set))), $sessions);
        $maxes = function (int $first, int $last) use ($measure): array {
            $out = [];
            foreach ($measure->estimated && ! $measure->perSide ? $this->maxes : [] as $date => $sets) {
                $out = $this->day($date) >= $first && $this->day($date) <= $last ? [...$out, ...$sets] : $out;
            }

            return $out;
        };
        $window = Rules::WINDOW_DAYS;

        return Direction::of(
            $measure,
            $series($this->window($window + 1, 2 * $window)),
            $series($this->window(1, $window)),
            $maxes($window + 1, 2 * $window),
            $maxes(1, $window),
        );
    }

    /**
     * The exercise day by day, oldest first: the day's value (the best estimate of its sets of
     * up to EST_MAX_REPS repetitions for an estimated measure, its top set in the measure's unit
     * for any other) and its best real set. Two sessions of one day are one day. A max on file
     * is a set of its day for an estimate, so a day that holds only a max is one too; a day
     * without a value (only sets of more repetitions, only another series) is left out.
     *
     * @return list<array{local_date: string, value: float, top: array<string, mixed>}>
     */
    private function days(?Measure $series = null): array
    {
        $measure = $series ?? $this->measure;
        if (isset($this->days[$measure->key()])) {
            return $this->days[$measure->key()];
        }
        $estimated = $measure->metric === 'weight_reps' && $measure->estimated;
        $byDate = [];
        foreach ($this->sessions as $session) {
            foreach ($session['sets'] as $set) {
                if ($measure->holds($set)) {
                    $byDate[$session['local_date']][] = $set;
                }
            }
        }
        foreach ($estimated && ! $measure->perSide ? $this->maxes : [] as $date => $sets) {
            $byDate[$date] = [...($byDate[$date] ?? []), ...$sets];
        }
        ksort($byDate);
        $out = [];
        foreach ($byDate as $date => $sets) {
            $top = $sets[0];
            $value = null;
            foreach ($sets as $set) {
                $top = $measure->rank($set) > $measure->rank($top) ? $set : $top;
                $e = $estimated ? SetMath::estimate((float) $set['weight_kg'], (int) $set['reps']) : null;
                $value = $e === null ? $value : max($value ?? $e, $e);
            }
            $value = $estimated ? $value : $measure->value($top);
            if ($value !== null) {
                $out[] = ['local_date' => (string) $date, 'value' => $value, 'top' => $top];
            }
        }

        return $this->days[$measure->key()] = $out;
    }

    /** The day number of a date: today is 1, yesterday 2. */
    private function day(string $date): int
    {
        return Dates::diff($date, $this->today) + 1;
    }

    /**
     * The sessions of days $first to $last (today is day 1), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function window(int $first, int $last): array
    {
        return array_values(array_filter($this->sessions, function (array $session) use ($first, $last): bool {
            $day = $this->day($session['local_date']);

            return $day >= $first && $day <= $last;
        }));
    }
}
