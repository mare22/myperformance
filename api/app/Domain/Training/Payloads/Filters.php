<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Analytics\Num;
use App\Domain\Training\Analytics\Sports;
use App\Models\Activity;
use App\Models\SessionRpe;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The window and every dimension a training report may narrow it by.
 * One contract for the activity list,
 * the calendar, Statistics and the zones, so the screens narrow by the same dimensions the same
 * way, spelled the same in every query string:
 *
 *   range      30d 12w 6m 2y ytd this-week last-week this-month last-month this-year all
 *   start,end  explicit local dates (a lone start runs to today, a lone end covers the 30 days to it)
 *   sport      Strava sport_type verbatim, comma separated; aliases runs, foot, strength, all
 *   workout_type  Strava's integer; 0 also matches null (how Strava stores the default)
 *   min_km max_km min_up max_up min_min max_min min_hr max_hr min_load max_load
 *   min_if max_if min_dcpl max_dcpl     numeric ranges ("," or "." decimal)
 *   has_gps has_rpe                    tri-state flags (1/true/yes/on, 0/false/no/off)
 *   include_commute                    commutes are left out unless 1/true
 *   q                                  text search on the activity name
 *
 * A value that cannot be read is dropped and named in `unreadable`, never a 400: a stale bookmark
 * must not break a screen, and an unfiltered list under a URL that says "filtered" must say so.
 * A sport the query names itself (not one an alias expands to) that matches nothing on file is
 * reported in `unknown_sports` (with a spelling hint), never silently corrected. A missing figure matches no range: absent is not small.
 */
final class Filters
{
    /** Range keys => [dimension, operator, scale to SI, English label]. */
    public const RANGES = [
        'min_km' => ['km', '>=', 1000.0, '%s km and up'],
        'max_km' => ['km', '<=', 1000.0, 'up to %s km'],
        'min_up' => ['up', '>=', 1.0, '%s m of climb and up'],
        'max_up' => ['up', '<=', 1.0, 'up to %s m of climb'],
        'min_min' => ['min', '>=', 60.0, '%s min and longer'],
        'max_min' => ['min', '<=', 60.0, 'up to %s min'],
        'min_hr' => ['hr', '>=', 1.0, 'average HR from %s bpm'],
        'max_hr' => ['hr', '<=', 1.0, 'average HR up to %s bpm'],
        'min_load' => ['load', '>=', 1.0, 'load from %s'],
        'max_load' => ['load', '<=', 1.0, 'load up to %s'],
        'min_if' => ['if', '>=', 1.0, 'intensity factor from %s'],
        'max_if' => ['if', '<=', 1.0, 'intensity factor up to %s'],
        'min_dcpl' => ['dcpl', '>=', 1.0, 'decoupling from %s %%'],
        'max_dcpl' => ['dcpl', '<=', 1.0, 'decoupling up to %s %%'],
    ];

    /** Sport aliases; `all` is no filter. */
    public const ALIASES = ['runs' => Sports::RUNS, 'foot' => Sports::FOOT, 'strength' => Sports::GYM, 'all' => []];

    public const WORKOUT_LABELS = [1 => 'race', 2 => 'long run', 3 => 'workout', 11 => 'race', 12 => 'workout'];

    /** Query keys this contract reads (anything else in a query string is not a filter). */
    public const KEYS = ['range', 'start', 'end', 'sport', 'workout_type', 'include_commute', 'has_gps', 'has_rpe', 'q',
        'min_km', 'max_km', 'min_up', 'max_up', 'min_min', 'max_min', 'min_hr', 'max_hr', 'min_load', 'max_load',
        'min_if', 'max_if', 'min_dcpl', 'max_dcpl'];

    /**
     * @param  list<string>  $sports  concrete sport_type values; empty = every sport
     * @param  array<string, float>  $ranges  key of RANGES => value as typed (km, m, min, bpm...)
     * @param  list<string>  $unreadable  query keys that could not be read and were not applied
     */
    public function __construct(
        public string $start,
        public string $end,
        public string $range = 'custom',
        public array $sports = [],
        public ?string $sportSpec = null,
        public ?int $workoutType = null,
        public bool $excludeCommute = true,
        public array $ranges = [],
        public ?bool $hasGps = null,
        public ?bool $hasRpe = null,
        public ?string $q = null,
        public array $unreadable = [],
        public bool $clamped = false,
    ) {}

    /**
     * Read a query string into the contract.
     *
     * @param  array<string, mixed>  $query
     */
    public static function read(array $query, Context $ctx, string $defaultSport = 'runs', string $defaultRange = '30d'): self
    {
        $unreadable = [];
        $one = static function (string $key) use ($query): ?string {
            $v = $query[$key] ?? null;
            if (is_array($v)) {
                $v = $v === [] ? null : reset($v);
            }

            return is_scalar($v) ? trim((string) $v) : null;
        };

        // the window
        $rangeSpec = $one('range');
        $startRaw = $one('start');
        $endRaw = $one('end');
        $start = null;
        $end = null;
        $range = 'custom';
        if (($startRaw !== null && $startRaw !== '') || ($endRaw !== null && $endRaw !== '')) {
            if ($startRaw !== null && $startRaw !== '' && ! Dates::valid($startRaw)) {
                $unreadable[] = 'start';
            }
            if ($endRaw !== null && $endRaw !== '' && ! Dates::valid($endRaw)) {
                $unreadable[] = 'end';
            }
            if (in_array('start', $unreadable, true) || in_array('end', $unreadable, true)) {
                [$start, $end] = self::parseRange($defaultRange, $ctx);
                $range = $defaultRange;
            } else {
                $end = $endRaw !== null && $endRaw !== '' ? $endRaw : $ctx->today;
                $start = $startRaw !== null && $startRaw !== '' ? $startRaw : Dates::shift($end, -29);
            }
        } else {
            $spec = $rangeSpec === null || $rangeSpec === '' ? $defaultRange : strtolower($rangeSpec);
            $parsed = self::parseRange($spec, $ctx);
            if ($parsed === null) {
                $unreadable[] = 'range';
                $spec = $defaultRange;
                $parsed = self::parseRange($spec, $ctx);
            }
            [$start, $end] = $parsed ?? [Dates::shift($ctx->today, -29), $ctx->today];
            $range = $spec;
        }

        // the sport, verbatim; a list may come as sport=a,b or sport[]=a&sport[]=b
        $sportRaw = $query['sport'] ?? null;
        if (is_array($sportRaw)) {
            $sportRaw = implode(',', array_filter($sportRaw, 'is_scalar'));
        }
        $sportSpec = is_scalar($sportRaw) ? (string) $sportRaw : $defaultSport;

        $num = static function (string $key) use ($one, &$unreadable): ?float {
            $raw = $one($key);
            if ($raw === null || $raw === '') {
                return null;
            }
            $v = Num::toFloat($raw);
            if ($v === null) {
                $unreadable[] = $key;
            }

            return $v;
        };
        $flag = static function (string $key) use ($one, &$unreadable): ?bool {
            $raw = $one($key);
            if ($raw === null || $raw === '') {
                return null;
            }
            $text = strtolower($raw);
            if (in_array($text, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($text, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            $unreadable[] = $key;

            return null;
        };

        $workout = null;
        $wt = $one('workout_type');
        if ($wt !== null && $wt !== '') {
            if (preg_match('/^[+-]?\d{1,4}$/', $wt)) {
                $workout = (int) $wt;
            } else {
                $unreadable[] = 'workout_type';
            }
        }

        $ranges = [];
        foreach (array_keys(self::RANGES) as $key) {
            $v = $num($key);
            if ($v !== null) {
                $ranges[$key] = $v;
            }
        }

        $q = $one('q');
        $q = $q === null || $q === '' ? null : mb_substr($q, 0, 100);
        $commute = $one('include_commute');

        return new self(
            start: $start,
            end: $end,
            range: $range,
            sports: self::resolveSports($sportSpec),
            sportSpec: $sportSpec,
            workoutType: $workout,
            excludeCommute: ! in_array(strtolower((string) $commute), ['1', 'true'], true),
            ranges: $ranges,
            hasGps: $flag('has_gps'),
            hasRpe: $flag('has_rpe'),
            q: $q,
            unreadable: $unreadable,
        );
    }

    /**
     * A range preset into [start, end], or null when the spec cannot be read.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parseRange(string $spec, Context $ctx): ?array
    {
        $today = $ctx->today;
        $spec = strtolower(trim($spec));
        $year = (int) substr($today, 0, 4);
        switch ($spec) {
            case 'ytd':
            case 'this-year':
            case 'year':
                return [sprintf('%04d-01-01', $year), $today];
            case 'this-week':
            case 'week':
                return [$ctx->weekStartOf($today), $today];
            case 'last-week':
                $this_ = $ctx->weekStartOf($today);

                return [Dates::shift($this_, -7), Dates::shift($this_, -1)];
            case 'this-month':
            case 'month':
                return [Dates::firstOfMonth($today), $today];
            case 'last-month':
                $lastPrev = Dates::shift(Dates::firstOfMonth($today), -1);

                return [Dates::firstOfMonth($lastPrev), $lastPrev];
            case 'all':
                // A sentinel; payloads clamp it to the first activity on file.
                return ['2000-01-01', $today];
        }
        if (preg_match('/^(\d{1,4})([dwmy])$/', $spec, $m)) {
            $n = (int) $m[1];
            if ($n < 1) {
                return null;
            }

            return match ($m[2]) {
                'd' => [Dates::shift($today, -($n - 1)), $today],
                'w' => [Dates::shift($today, -7 * $n + 1), $today],
                'm' => [self::backMonths($today, $n), $today],
                'y' => [self::backMonths($today, 12 * $n), $today],
            };
        }
        if (Dates::valid($spec)) {
            return [$spec, $today];
        }

        return null;
    }

    /** Step back whole months, the day clipped to 28 so every month has it. */
    private static function backMonths(string $today, int $months): string
    {
        $day = substr($today, 0, 8).sprintf('%02d', min((int) substr($today, 8, 2), 28));

        return Dates::shiftMonths($day, -$months);
    }

    /**
     * A sport spec into concrete sport_type values (pure string expansion, no lookup).
     *
     * @return list<string>
     */
    public static function resolveSports(?string $spec): array
    {
        if ($spec === null) {
            return Sports::RUNS;
        }
        $out = [];
        foreach (explode(',', $spec) as $item) {
            $key = trim($item);
            if ($key === '') {
                continue;
            }
            $alias = self::ALIASES[strtolower($key)] ?? null;
            if ($alias !== null) {
                array_push($out, ...$alias);
            } elseif ($key === '*') {
                continue;
            } else {
                $out[] = mb_substr($key, 0, 48);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The sports a spec names itself, without what an alias expands to: `runs` names no sport
     * (so a user with no VirtualRun is not told "VirtualRun matches nothing" on the default view),
     * `runs,Swim` names Swim.
     *
     * @return list<string>
     */
    public static function literalSports(?string $spec): array
    {
        if ($spec === null) {
            return [];
        }
        $out = [];
        foreach (explode(',', $spec) as $item) {
            $key = trim($item);
            if ($key !== '' && $key !== '*' && ! array_key_exists(strtolower($key), self::ALIASES)) {
                $out[] = mb_substr($key, 0, 48);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Requested sports that match no activity on file, each with a spelling hint (case first,
     * then the closest name at 60 % similarity or better). Reported, never repaired.
     *
     * @param  list<string>  $known
     * @return list<array{requested: string, did_you_mean: ?string}>
     */
    public static function unknownSports(array $sports, array $known): array
    {
        if ($sports === [] || $known === []) {
            return [];
        }
        $byLower = [];
        foreach ($known as $s) {
            $byLower[strtolower($s)] = $s;
        }
        $out = [];
        foreach ($sports as $sport) {
            if (in_array($sport, $known, true)) {
                continue;
            }
            $hint = $byLower[strtolower($sport)] ?? null;
            if ($hint === null) {
                $best = 0.0;
                foreach ($known as $candidate) {
                    similar_text($sport, $candidate, $pct);
                    if ($pct >= 60.0 && $pct > $best) {
                        $best = $pct;
                        $hint = $candidate;
                    }
                }
            }
            $out[] = ['requested' => $sport, 'did_you_mean' => $hint];
        }

        return $out;
    }

    /** Inclusive day count, floored at zero. */
    public function days(): int
    {
        return Dates::span($this->start, $this->end);
    }

    /** Pull the start forward to the first activity on file (only ever narrows; never inverts). */
    public function clampToData(Context $ctx): self
    {
        $first = $ctx->firstActivityDate();
        if ($first !== null && $this->start < $first && $this->end >= $first) {
            $this->start = $first;
            $this->clamped = true;
        }

        return $this;
    }

    /** The comparison window (prior | last_year | two_years), or null for none. */
    public function shifted(string $mode, string $align = 'weekday'): ?self
    {
        $clone = clone $this;
        if ($mode === 'prior') {
            $length = $this->days();
            $clone->end = Dates::shift($this->start, -1);
            $clone->start = Dates::shift($clone->end, -($length - 1));
        } elseif ($mode === 'last_year' || $mode === 'two_years') {
            $years = $mode === 'last_year' ? 1 : 2;
            if ($align === 'date') {
                $clone->start = Dates::shiftYears($this->start, -$years);
                $clone->end = Dates::shiftYears($this->end, -$years);
            } else {
                $clone->start = Dates::shift($this->start, -364 * $years);
                $clone->end = Dates::shift($this->end, -364 * $years);
            }
        } else {
            return null;
        }
        $clone->range = 'custom';

        return $clone;
    }

    /** The same filter over another window. */
    public function between(string $start, string $end): self
    {
        $clone = clone $this;
        $clone->start = $start;
        $clone->end = $end;
        $clone->range = 'custom';

        return $clone;
    }

    /** This filter with every narrowing but window and sport cleared (for extents). */
    public function wide(): self
    {
        $clone = clone $this;
        $clone->ranges = [];
        $clone->hasGps = null;
        $clone->hasRpe = null;
        $clone->workoutType = null;
        $clone->q = null;

        return $clone;
    }

    /**
     * Narrow a query on activities (with the metrics join `m`, SessionQuery::base()).
     *
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function apply(Builder $query, bool $window = true): Builder
    {
        $a = Sql::A;
        if ($window) {
            $query->where("{$a}.local_date", '>=', $this->start)->where("{$a}.local_date", '<=', $this->end);
        }
        if ($this->sports !== []) {
            $query->whereIn("{$a}.sport_type", $this->sports);
        }
        if ($this->workoutType === 0) {
            $query->where(fn (Builder $w) => $w->where("{$a}.workout_type", 0)->orWhereNull("{$a}.workout_type"));
        } elseif ($this->workoutType !== null) {
            $query->where("{$a}.workout_type", $this->workoutType);
        }
        if ($this->excludeCommute) {
            $query->where(fn (Builder $w) => $w->whereNull("{$a}.commute")->orWhere("{$a}.commute", false));
        }
        foreach ($this->ranges as $key => $value) {
            [$dimension, $op, $scale] = self::RANGES[$key];
            $query->whereRaw(self::expression($dimension)." {$op} ?", [$value * $scale]);
        }
        if ($this->hasGps !== null) {
            $query->whereRaw(($this->hasGps ? '' : 'not ').Sql::hasGps());
        }
        if ($this->hasRpe !== null) {
            $rated = SessionRpe::query()->select(DB::raw('1'))
                ->whereColumn('session_rpes.activity_id', "{$a}.id")
                ->whereNotNull('session_rpes.rpe')
                ->toBase();
            if ($this->hasRpe) {
                $query->where(fn (Builder $w) => $w->whereExists($rated)->orWhereNotNull("{$a}.perceived_exertion"));
            } else {
                $query->whereNotExists($rated)->whereNull("{$a}.perceived_exertion");
            }
        }
        if ($this->q !== null) {
            $needle = '%'.addcslashes(self::fold($this->q), '%_\\').'%';
            $query->whereRaw("translate({$a}.name, 'ČĆŽŠĐčćžšđ', 'CCZSDcczsd') ilike ?", [$needle]);
        }

        return $query;
    }

    /** The SQL a range dimension reads (the same expression the sort and the extent read). */
    public static function expression(string $dimension): string
    {
        return match ($dimension) {
            'km' => Sql::distance(),
            'up' => Sql::climb(),
            'min' => Sql::A.'.moving_time_s',
            'hr' => Sql::A.'.avg_hr',
            'load' => 'm.load',
            'if' => 'm.intensity_factor',
            'dcpl' => Sql::decoupling(),
        };
    }

    /** Serbian diacritics folded the way the SQL side folds them. */
    public static function fold(string $text): string
    {
        return strtr($text, ['Č' => 'C', 'Ć' => 'C', 'Ž' => 'Z', 'Š' => 'S', 'Đ' => 'D',
            'č' => 'c', 'ć' => 'c', 'ž' => 'z', 'š' => 's', 'đ' => 'd']);
    }

    /**
     * What is narrowing the report, as the payload reports it back (key = query spelling).
     *
     * @return list<array{key: string, value: mixed, label: string}>
     */
    public function active(): array
    {
        $out = [];
        if ($this->workoutType !== null) {
            $out[] = ['key' => 'workout_type', 'value' => $this->workoutType,
                'label' => self::WORKOUT_LABELS[$this->workoutType] ?? ($this->workoutType === 0 ? 'default workout type' : "workout type {$this->workoutType}")];
        }
        foreach (self::RANGES as $key => [, , , $template]) {
            if (array_key_exists($key, $this->ranges)) {
                $out[] = ['key' => $key, 'value' => $this->ranges[$key], 'label' => sprintf($template, self::g($this->ranges[$key]))];
            }
        }
        if ($this->hasGps !== null) {
            $out[] = ['key' => 'has_gps', 'value' => $this->hasGps, 'label' => $this->hasGps ? 'with a GPS track' : 'without a GPS track'];
        }
        if ($this->hasRpe !== null) {
            $out[] = ['key' => 'has_rpe', 'value' => $this->hasRpe, 'label' => $this->hasRpe ? 'rated' : 'not yet rated'];
        }
        if (! $this->excludeCommute) {
            $out[] = ['key' => 'include_commute', 'value' => true, 'label' => 'commutes included'];
        }
        if ($this->q !== null) {
            $out[] = ['key' => 'q', 'value' => $this->q, 'label' => "name contains \"{$this->q}\""];
        }

        return $out;
    }

    /**
     * The filter as a payload reports it back, with its own misses attached.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function block(Context $ctx, array $extra = []): array
    {
        return [
            'start' => $this->start,
            'end' => $this->end,
            'days' => $this->days(),
            'range' => $this->range,
            'clamped_to_first_activity' => $this->clamped,
            'sport' => $this->sportSpec,
            'sports' => $this->sports === [] ? ['*'] : $this->sports,
            'unknown_sports' => self::unknownSports(self::literalSports($this->sportSpec), $ctx->knownSports()),
            'active' => $this->active(),
            'unreadable' => array_values(array_unique($this->unreadable)),
        ] + $extra;
    }

    private static function g(float $v): string
    {
        return rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
    }
}
