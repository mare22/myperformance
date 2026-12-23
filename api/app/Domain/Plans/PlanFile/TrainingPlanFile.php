<?php

namespace App\Domain\Plans\PlanFile;

use App\Domain\Plans\PlanFile\PlanText as T;

/**
 * The training plan grammar: a plan file's frontmatter, weeks, sessions and prose.
 *
 * A plan is Markdown. Only the ```plan fence is structure - one per week, six columns by position
 * (date, sport, dose, load, tags, session); the header words are decoration. Everything outside
 * the fences is prose and is never parsed: it travels verbatim (week notes, plan sections).
 *
 * A dash is not a zero: load "-" is null (the author declined to cost it), a ceiling dose ("<=8km")
 * has no floor. A fence that cannot be read lands in parse_notes with its line and the other weeks
 * still parse. Pure: no database, no clock.
 */
final class TrainingPlanFile
{
    public const REST = 'Rest';

    public const KINDS = ['build', 'deload', 'peak', 'taper', 'race', 'recovery', 'ceiling'];

    public const SKIP_REASONS = ['travel', 'illness', 'injury', 'work', 'choice', 'weather', 'other'];

    public const DEFAULT_FLEX_DAYS = 2;

    public const COLUMNS = ['date', 'sport', 'dose', 'load', 'tags', 'session'];

    /** Sports that carry no distance, so a missing dose on them is not a missing estimate. */
    public const DISTANCELESS_SPORTS = ['WeightTraining', 'Workout', 'Yoga', 'Crossfit', 'Pilates'];

    public const ARCHIVE_SUFFIX = '_archive';

    /*
     * Every pattern here is written to be read in one pass: nothing in it can make the engine
     * retry a long run of characters (possessive quantifiers, no unbounded quantifier next to
     * another that matches the same characters). A plan is someone's typing, not trusted input.
     */
    private const FENCE_OPEN = '/^\s*```plan(?P<info>\s[^\n`]*+)?\s*$/u';

    private const FENCE_CLOSE = '/^\s*```\s*$/u';

    private const INFO_PAIR = '/(?<![a-z_])(?P<key>[a-z_]+)=(?P<value>\S+)/u';

    private const ISO = '/^\d{4}-\d{2}-\d{2}$/u';

    private const DATE_RANGE = '/^(?P<start>\d{4}-\d{2}-\d{2})\.\.(?P<end>\d{4}-\d{2}-\d{2})$/u';

    /** Only spaces, colons, dashes and pipes, with a pipe after the first character. */
    private const TABLE_SEP = '/^(?=.[^|]*+\|)[\s:|-]++$/su';

    private const DOSE = '/^(?P<ceiling><=|≤)?\s*(?P<lo>\d+(?:\.\d+)?)(?:\s*[-–]\s*(?P<hi>\d+(?:\.\d+)?))?\s*(?P<unit>km|m|min|h)$/iu';

    private const LOAD = '/^(?P<est>~)?(?P<value>\d+(?:\.\d+)?)$/u';

    private const LOAD_TARGET = '/^(?P<lo>\d+(?:\.\d+)?)\s*[-–]\s*(?P<hi>\d+(?:\.\d+)?)$/u';

    private const SECTION = '/^(#{1,2})\s++(|.*\S)\s*+$/u';

    private const CODE_FENCE = '/^\s*```/u';

    private const RULE_LINE = '/^[ \t]*(?:-{3,}|\*{3,}|_{3,})[ \t]*$/D';

    /**
     * The week's purpose is the first sentence of a blockquote, looked for in its first this many
     * characters. A sentence that does not end there is cut at the last whole word before them,
     * and the cut is a parse note.
     */
    public const LEDE_CHARS = 2000;

    private const LAZY_STOP = '/^(?:#{1,6}(?:\s|$)|```|~~~|(?:[-*_][ \t]*){3,}$|[-*+][ \t]|\d{1,9}[.)][ \t]|<|\|)/u';

    private const FRONTMATTER = '/^---\s*\n(.*?)\n---\s*\n/su';

    private const MARKUP_TAIL = ['*', '~', '`', ')', '"', "\u{201d}", "\u{00bb}", "\u{2019}"];

    /**
     * The whole file: frontmatter, weeks (each with its sessions, heading, purpose line and prose),
     * the prose sections that are not weeks, and the parse notes.
     *
     * @return array{meta: array<string, ?string>, weeks: list<array<string, mixed>>, sessions: list<array<string, mixed>>, sections: list<array<string, mixed>>, parse_notes: list<array<string, mixed>>}
     */
    public static function parse(string $text, string $planId, string $file = ''): array
    {
        $parsed = self::parseText($text, $planId, $file);
        // the text is split and its headings found once; weeks under one heading share its prose
        // and the blockquote that says its purpose
        $lines = T::lines($text);
        $heads = self::sectionHeads($lines);
        $prose = [];
        $quotes = [];
        foreach ($parsed['weeks'] as $i => $week) {
            $fenceLine = $week['line'] ?? null;
            $bounds = self::weekBounds($lines, $heads, $fenceLine);
            $heading = self::weekHeading($lines, $bounds);
            $parsed['weeks'][$i]['heading'] = $heading;
            $parsed['weeks'][$i]['title'] = self::weekTitle($heading);
            $parsed['weeks'][$i]['lede'] = null;
            $parsed['weeks'][$i]['prose'] = '';
            if ($bounds === null) {
                continue;
            }
            $parsed['weeks'][$i]['prose'] = $prose[$bounds[0]] ??= self::weekProse($lines, $bounds);
            if (! array_key_exists($bounds[0], $quotes)) {
                $quotes[$bounds[0]] = self::sectionLede($lines, $bounds);
                if ($quotes[$bounds[0]] !== null && $quotes[$bounds[0]]['cut']) {
                    $parsed['parse_notes'][] = ['file' => $file, 'line' => $quotes[$bounds[0]]['index'] + 1,
                        'note' => 'the purpose quote has no sentence end in its first '.self::LEDE_CHARS.' characters; cut there'];
                }
            }
            // the quote is the week's when it stands above the week's own fence
            $quote = $quotes[$bounds[0]];
            if ($quote !== null && $quote['index'] < $fenceLine - 1) {
                $parsed['weeks'][$i]['lede'] = $quote['lede'];
            }
        }

        return [
            'meta' => self::frontmatter($text),
            'weeks' => $parsed['weeks'],
            'sessions' => $parsed['sessions'],
            'sections' => self::sections($text),
            'parse_notes' => $parsed['parse_notes'],
        ];
    }

    /**
     * context._parse_frontmatter: flat `key: value` pairs; null/none/empty -> null.
     *
     * @return array<string, ?string>
     */
    public static function frontmatter(string $text): array
    {
        if (! preg_match(self::FRONTMATTER, $text, $m)) {
            return [];
        }
        $out = [];
        foreach (T::lines($m[1]) as $line) {
            $line = T::strip($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, ':')) {
                continue;
            }
            [$key, , $value] = T::partition($line, ':');
            $value = T::stripChars(T::stripChars(T::strip($value), '"'), "'");
            $out[T::strip($key)] = in_array(strtolower($value), ['null', 'none', ''], true) ? null : $value;
        }

        return $out;
    }

    /**
     * planfile.parse_plan_text: every ```plan fence in document order. Each week carries the
     * index of its sessions (`session_keys`) so a caller can keep a session under its own fence.
     *
     * @return array{weeks: list<array<string, mixed>>, sessions: list<array<string, mixed>>, parse_notes: list<array<string, mixed>>}
     */
    public static function parseText(string $text, string $planId, string $file = ''): array
    {
        $weeks = [];
        $sessions = [];
        $notes = [];
        $lines = T::lines($text);
        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            if (! preg_match(self::FENCE_OPEN, $lines[$i], $opener)) {
                $i++;

                continue;
            }
            $fenceLine = $i + 1;
            $body = [];
            $j = $i + 1;
            $closed = false;
            while ($j < $count) {
                if (preg_match(self::FENCE_CLOSE, $lines[$j])) {
                    $closed = true;
                    break;
                }
                $body[] = [$j + 1, $lines[$j]];
                $j++;
            }
            if (! $closed) {
                $notes[] = ['file' => $file, 'line' => $fenceLine, 'note' => '```plan fence is never closed'];
                $i = $j;

                continue;
            }
            try {
                [$week, $fenceNotes, $fenceSessions] = self::parseFence($opener['info'] ?? '', $body, $planId, $file);
            } catch (PlanFormatError $e) {
                $notes[] = ['file' => $file, 'line' => $fenceLine, 'note' => $e->getMessage()];
                $i = $j + 1;

                continue;
            }
            foreach ($fenceNotes as $k => $note) {
                if ($note['line'] === null) {
                    $fenceNotes[$k]['line'] = $fenceLine;
                }
            }
            $week['line'] = $fenceLine;
            $week['session_ids'] = array_column($fenceSessions, 'id');
            $weeks[] = $week;
            array_push($sessions, ...$fenceSessions);
            array_push($notes, ...$fenceNotes);
            $i = $j + 1;
        }

        // weeks.sort(key=start_date) is stable; usort is stable since PHP 8.0
        usort($weeks, fn (array $a, array $b) => strcmp($a['start_date'], $b['start_date']));
        foreach ($weeks as $n => $week) {
            if ($week['week_index'] === null) {
                $weeks[$n]['week_index'] = $n + 1;
            }
        }

        return ['weeks' => $weeks, 'sessions' => $sessions, 'parse_notes' => $notes];
    }

    /**
     * @param  list<array{0: int, 1: string}>  $lines
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private static function parseFence(string $info, array $lines, string $planId, string $file): array
    {
        $notes = [];
        $attrs = [];
        preg_match_all(self::INFO_PAIR, $info, $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            $attrs[$pair['key']] = $pair['value'];
        }

        if (! array_key_exists('dates', $attrs)) {
            throw new PlanFormatError('the fence has no dates=ISO..ISO');
        }
        [$start, $end] = self::parseDates($attrs['dates']);

        $weekIndex = null;
        if (array_key_exists('week', $attrs)) {
            if (preg_match('/^[+-]?\d+$/', $attrs['week'])) {
                $weekIndex = (int) $attrs['week'];
            } else {
                $notes[] = ['file' => $file, 'line' => null, 'note' => "week={$attrs['week']} is not a number"];
            }
        }

        $kind = mb_strtolower($attrs['kind'] ?? '');
        $kind = $kind === '' ? null : $kind;
        if ($kind !== null && ! in_array($kind, self::KINDS, true)) {
            $sorted = self::KINDS;
            sort($sorted);
            $notes[] = ['file' => $file, 'line' => null, 'note' => "kind={$kind} is not one of ".implode(', ', $sorted)];
        }

        $loadTargetMin = $loadTargetMax = null;
        if (array_key_exists('load_target', $attrs)) {
            if (preg_match(self::LOAD_TARGET, $attrs['load_target'], $m)) {
                $loadTargetMin = (float) $m['lo'];
                $loadTargetMax = (float) $m['hi'];
            } else {
                $notes[] = ['file' => $file, 'line' => null, 'note' => "load_target={$attrs['load_target']} is not min-max"];
            }
        }

        $sessions = [];
        $seqByDate = [];
        $seenHeader = false;
        $headerLine = null;

        foreach ($lines as [$lineno, $raw]) {
            if (T::strip($raw) === '' || preg_match(self::TABLE_SEP, $raw)) {
                continue;
            }
            $cells = T::splitRow($raw);
            if (count($cells) < count(self::COLUMNS)) {
                $notes[] = ['file' => $file, 'line' => $lineno,
                    'note' => sprintf('row has %d columns, the grammar has %d', count($cells), count(self::COLUMNS))];

                continue;
            }
            // The header is whatever the first non-ISO row is; its words do not matter.
            if (! $seenHeader && ! preg_match(self::ISO, $cells[0]) && ! preg_match(self::DATE_RANGE, $cells[0])) {
                $seenHeader = true;
                $headerLine = $lineno;

                continue;
            }

            try {
                [$dayStart, $dayEnd] = self::parseDates($cells[0]);
            } catch (PlanFormatError) {
                $notes[] = ['file' => $file, 'line' => $lineno, 'note' => "date '{$cells[0]}' is not ISO or ISO..ISO"];

                continue;
            }

            $sport = T::strip($cells[1]);
            $sport = $sport === '' ? self::REST : $sport;
            [$dose, $doseProblem] = self::parseDose($cells[2]);
            if ($doseProblem !== null) {
                $notes[] = ['file' => $file, 'line' => $lineno, 'note' => $doseProblem];
            }
            [$load, $loadEstimated, $loadProblem] = self::parseLoad($cells[3]);
            if ($loadProblem !== null) {
                $notes[] = ['file' => $file, 'line' => $lineno, 'note' => $loadProblem];
            }
            [$tags, $tagProblems] = self::parseTags($cells[4]);
            foreach ($tagProblems as $problem) {
                $notes[] = ['file' => $file, 'line' => $lineno, 'note' => $problem];
            }

            // The last column is everything the athlete wrote, pipes inside it joined back.
            $sessionMd = T::strip(implode('|', array_slice($cells, 5)));

            $seqByDate[$dayStart] = ($seqByDate[$dayStart] ?? 0) + 1;
            $isRest = in_array(mb_strtolower($sport), ['rest', 'odmor'], true);
            $flex = $tags['flex_days'] ?? ($tags['is_key'] ? 0 : self::DEFAULT_FLEX_DAYS);
            [$title, $detail] = self::sessionTitle($sessionMd);

            $sessions[] = [
                'id' => "{$planId}:{$dayStart}:{$seqByDate[$dayStart]}",
                'date' => $dayStart,
                'date_end' => $dayEnd !== $dayStart ? $dayEnd : null,
                'seq' => $seqByDate[$dayStart],
                'line' => $lineno,
                'sport_type' => $isRest ? self::REST : $sport,
                'is_rest' => $isRest,
                'session_md' => $sessionMd,
                'title_md' => $title,
                'detail_md' => $detail,
                'is_key' => $tags['is_key'],
                'is_ceiling' => $dose['is_ceiling'] || $tags['is_ceiling'],
                'flex_days' => $flex,
                'flex_days_written' => $tags['flex_days'],
                'start_time' => $tags['start_time'],
                'strength' => $tags['strength'],
                'explicit_activity_id' => $tags['explicit_activity_id'],
                'skip_reason' => $tags['skip_reason'],
                'labels' => $tags['labels'],
                'load_planned' => $load,
                'load_estimated' => $loadEstimated,
                'dose_text' => $dose['dose_text'],
                'distance_min_m' => $dose['distance_min_m'],
                'distance_max_m' => $dose['distance_max_m'],
                'duration_min_s' => $dose['duration_min_s'],
                'duration_max_s' => $dose['duration_max_s'],
            ];
        }

        $loads = array_values(array_filter(array_column($sessions, 'load_planned'), fn ($v) => $v !== null));
        $week = [
            'week_index' => $weekIndex,
            'start_date' => $start,
            'end_date' => $end,
            'kind' => $kind,
            'load_target_min' => $loadTargetMin,
            'load_target_max' => $loadTargetMax,
            'planned_load' => $loads ? round(array_sum($loads), 1) : null,
            'planned_load_partial' => self::any($sessions, fn ($s) => $s['load_planned'] === null && ! $s['is_rest']),
            'planned_load_estimated' => self::any($sessions, fn ($s) => $s['load_estimated'] && $s['load_planned'] !== null),
            'planned_distance_min_m' => self::sumOrNull(array_column($sessions, 'distance_min_m')),
            'planned_distance_max_m' => self::sumOrNull(array_column($sessions, 'distance_max_m')),
            'planned_distance_partial' => self::any($sessions, fn ($s) => $s['distance_max_m'] === null
                && $s['duration_max_s'] === null && ! $s['is_rest']
                && ! in_array($s['sport_type'], self::DISTANCELESS_SPORTS, true)),
            'session_count' => count($sessions),
            'header_line' => $headerLine,
            'line' => $lines ? $lines[0][0] - 1 : null,
        ];

        return [$week, $notes, $sessions];
    }

    /** @return array{0: string, 1: string} */
    private static function parseDates(string $value): array
    {
        if (preg_match(self::DATE_RANGE, $value, $m)) {
            if (! T::isDate($m['start']) || ! T::isDate($m['end'])) {
                throw new PlanFormatError("dates={$value} is not a real date");
            }
            if ($m['end'] < $m['start']) {
                throw new PlanFormatError("dates={$value} ends before it starts");
            }

            return [$m['start'], $m['end']];
        }
        if (preg_match(self::ISO, $value)) {
            if (! T::isDate($value)) {
                throw new PlanFormatError("dates={$value} is not a real date");
            }

            return [$value, $value];
        }
        throw new PlanFormatError("dates={$value} is not ISO..ISO");
    }

    /**
     * `13km` a fixed 13 km, `6-8km` a band, `<=8km` a ceiling (no floor).
     *
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    public static function parseDose(string $cell): array
    {
        $blank = ['dose_text' => null, 'distance_min_m' => null, 'distance_max_m' => null,
            'duration_min_s' => null, 'duration_max_s' => null, 'is_ceiling' => false];
        $cell = T::strip($cell);
        if (in_array($cell, ['', '-', '—', '–'], true)) {
            return [$blank, null];
        }
        if (! preg_match(self::DOSE, str_replace(' ', '', $cell), $m)) {
            return [$blank, "dose '{$cell}' is not a number with km/m/min/h"];
        }
        $unit = strtolower($m['unit']);
        $lo = (float) $m['lo'];
        $hi = ($m['hi'] ?? '') !== '' ? (float) $m['hi'] : $lo;
        $ceiling = ($m['ceiling'] ?? '') !== '';
        $out = array_merge($blank, ['dose_text' => $cell, 'is_ceiling' => $ceiling]);
        match ($unit) {
            'km' => [$out['distance_min_m'], $out['distance_max_m']] = [$lo * 1000, $hi * 1000],
            'm' => [$out['distance_min_m'], $out['distance_max_m']] = [$lo, $hi],
            'min' => [$out['duration_min_s'], $out['duration_max_s']] = [$lo * 60, $hi * 60],
            default => [$out['duration_min_s'], $out['duration_max_s']] = [$lo * 3600, $hi * 3600],
        };
        if ($ceiling) {
            $out['distance_min_m'] = null;
            $out['duration_min_s'] = null;
        }

        return [$out, null];
    }

    /**
     * `90` a number, `~90` an estimate, `-` a refusal (null), `0` a zero.
     *
     * @return array{0: ?float, 1: bool, 2: ?string}
     */
    public static function parseLoad(string $cell): array
    {
        $cell = T::strip($cell);
        if (in_array($cell, ['', '-', '—', '–'], true)) {
            return [null, false, null];
        }
        if (! preg_match(self::LOAD, $cell, $m)) {
            return [null, false, "load '{$cell}' is not a number (use `90`, `~90` or `-`)"];
        }

        return [(float) $m['value'], ($m['est'] ?? '') !== '', null];
    }

    /**
     * A flat set of tags; unknown ones are reported, never dropped silently.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function parseTags(string $cell): array
    {
        $out = ['is_key' => false, 'is_ceiling' => false, 'flex_days' => null, 'start_time' => null,
            'strength' => null, 'explicit_activity_id' => null, 'skip_reason' => null, 'labels' => []];
        $problems = [];
        $cell = T::strip($cell);
        if (in_array($cell, ['', '-', '—', '–'], true)) {
            return [$out, $problems];
        }
        foreach (explode(',', $cell) as $raw) {
            $tag = T::strip($raw);
            if ($tag === '') {
                continue;
            }
            $out['labels'][] = $tag;
            [$key, , $value] = T::partition($tag, ':');
            $key = mb_strtolower($key);
            if ($key === 'key' && $value === '') {
                $out['is_key'] = true;
            } elseif ($key === 'ceiling' && $value === '') {
                $out['is_ceiling'] = true;
            } elseif ($key === 'flex') {
                if (preg_match('/^\s*[+-]?\d+\s*$/', $value)) {
                    $out['flex_days'] = max(0, (int) T::strip($value));
                } else {
                    $problems[] = "flex:{$value} is not a whole number of days";
                }
            } elseif ($key === 'start') {
                if (preg_match('/^\d{1,2}:\d{2}$/', $value)) {
                    $out['start_time'] = $value;
                } else {
                    $problems[] = "start:{$value} is not HH:MM";
                }
            } elseif ($key === 'strength') {
                $out['strength'] = mb_strtoupper($value);
            } elseif ($key === 'strava') {
                if (preg_match('/^\s*[+-]?\d+\s*$/', $value)) {
                    $out['explicit_activity_id'] = (int) T::strip($value);
                } else {
                    $problems[] = "strava:{$value} is not an activity id";
                }
            } elseif ($key === 'skip') {
                $out['skip_reason'] = $value !== '' ? $value : 'other';
                if ($value !== '' && ! in_array($value, self::SKIP_REASONS, true)) {
                    $sorted = self::SKIP_REASONS;
                    sort($sorted);
                    $problems[] = "skip:{$value} is not one of ".implode(', ', $sorted);
                }
            } else {
                $problems[] = "unknown tag '{$tag}'";
            }
        }

        return [$out, $problems];
    }

    /**
     * planfile.session_title: the first sentence (verbatim, markup and all) and the rest. A period
     * ends a sentence only outside a decimal, before the end or an upper-case letter, and once the
     * bold or code span around it is closed.
     *
     * One pass: how many `**` and backticks the text holds up to each character is counted once,
     * and a candidate full stop looks only at the characters after it, so a long line of short
     * "sentences" costs what its length is.
     *
     * @return array{0: string, 1: string}
     */
    public static function sessionTitle(?string $sessionMd): array
    {
        $text = T::strip((string) $sessionMd);
        if ($text === '') {
            return ['', ''];
        }
        $chars = mb_str_split($text);
        $n = count($chars);

        // $bold[$k] and $code[$k]: the `**` pairs and the backticks in the first $k characters
        $bold = [0];
        $code = [0];
        $pairs = 0;
        $ticks = 0;
        $open = false;
        foreach ($chars as $ch) {
            if ($ch === '*') {
                if ($open) {
                    $pairs++;
                }
                $open = ! $open;
            } else {
                $open = false;
                if ($ch === '`') {
                    $ticks++;
                }
            }
            $bold[] = $pairs;
            $code[] = $ticks;
        }

        for ($i = 0; $i < $n; $i++) {
            $ch = $chars[$i];
            if ($ch !== '.' && $ch !== '!' && $ch !== '?') {
                continue;
            }
            if ($ch === '.' && $i > 0 && T::isDigit($chars[$i - 1]) && T::isDigit($chars[$i + 1] ?? '')) {
                continue; // a decimal, not a full stop
            }
            $end = $i + 1;
            while ($end < $n && in_array($chars[$end], self::MARKUP_TAIL, true)) {
                $end++;
            }
            if ($bold[$end] % 2 || $code[$end] % 2) {
                continue;
            }
            // the rest starts at the first character that is not whitespace
            $at = $end;
            while ($at < $n && preg_match('/^\s\z/u', $chars[$at])) {
                $at++;
            }
            if ($at < $n) {
                $first = $chars[$at];
                if ($first === '*') {
                    // behind its asterisks the rest must start with an upper-case letter (or be only asterisks)
                    $probe = $at;
                    while ($probe < $n && $chars[$probe] === '*') {
                        $probe++;
                    }
                    if ($probe < $n && ! T::isUpper($chars[$probe])) {
                        continue;
                    }
                } elseif (! T::isUpper($first) && $first !== "\u{1F3AF}") {
                    continue;
                }
            }

            return [T::strip(implode('', array_slice($chars, 0, $end))), implode('', array_slice($chars, $at))];
        }

        return [$text, ''];
    }

    /** @return list<int> indices of level-1/2 headings outside code blocks */
    private static function sectionHeads(array $lines): array
    {
        $heads = [];
        $inCode = false;
        foreach ($lines as $i => $line) {
            if (preg_match(self::CODE_FENCE, $line)) {
                $inCode = ! $inCode;

                continue;
            }
            if (! $inCode && preg_match(self::SECTION, $line)) {
                $heads[] = $i;
            }
        }

        return $heads;
    }

    /** The text without the horizontal rules (and the blank space) it ends with. */
    private static function trimRules(string $md): string
    {
        $lines = explode("\n", T::strip($md));
        $keep = count($lines);
        while ($keep > 0 && preg_match(self::RULE_LINE, $lines[$keep - 1])) {
            $keep--;
        }

        return T::strip(implode("\n", array_slice($lines, 0, $keep)));
    }

    private static function frontmatterEnd(array $lines): int
    {
        if ($lines && T::strip($lines[0]) === '---') {
            for ($i = 1, $n = count($lines); $i < $n; $i++) {
                if (T::strip($lines[$i]) === '---') {
                    return $i + 1;
                }
            }
        }

        return 0;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<int>  $heads  sectionHeads($lines)
     * @return array{0: int, 1: int}|null the owning heading's index and the section's end
     */
    private static function weekBounds(array $lines, array $heads, ?int $fenceLine): ?array
    {
        if (! $fenceLine) {
            return null;
        }
        $fenceIndex = $fenceLine - 1;
        // the last heading above the fence, and the first one after that heading
        $start = null;
        $end = count($lines);
        foreach ($heads as $h) {
            if ($h < $fenceIndex) {
                $start = $h;
            } else {
                $end = $h;
                break;
            }
        }

        return $start === null ? null : [$start, $end];
    }

    /**
     * The Markdown between the week's heading and the next one, fence removed, trailing rule dropped.
     *
     * @param  list<string>  $lines
     * @param  array{0: int, 1: int}  $bounds
     */
    private static function weekProse(array $lines, array $bounds): string
    {
        [$start, $end] = $bounds;
        $out = [];
        $skipping = false;
        for ($i = $start + 1; $i < $end; $i++) {
            $line = $lines[$i];
            if (preg_match(self::FENCE_OPEN, $line)) {
                $skipping = true;

                continue;
            }
            if ($skipping) {
                if (preg_match(self::FENCE_CLOSE, $line)) {
                    $skipping = false;
                }

                continue;
            }
            $out[] = $line;
        }

        return self::trimRules(implode("\n", $out));
    }

    /**
     * The first `>` blockquote under a heading and its first sentence, verbatim: the purpose of
     * the weeks whose fence stands below it. Null when the section has no blockquote.
     *
     * @param  list<string>  $lines
     * @param  array{0: int, 1: int}  $bounds
     * @return array{index: int, lede: ?string, cut: bool}|null `index` is the quote's first line
     */
    private static function sectionLede(array $lines, array $bounds): ?array
    {
        [$start, $end] = $bounds;
        $quote = [];
        $first = null;
        $length = 0;
        for ($i = $start + 1; $i < $end && $length <= self::LEDE_CHARS; $i++) {
            $stripped = T::lstrip($lines[$i]);
            if (str_starts_with($stripped, '>')) {
                $body = T::strip(substr($stripped, 1));
                if ($body === '') {
                    if ($quote) {
                        break;
                    }

                    continue;
                }
                $first ??= $i;
                $quote[] = $body;
                $length += mb_strlen($body) + 1;
            } elseif ($quote && $stripped !== '' && ! preg_match(self::LAZY_STOP, $stripped)) {
                $quote[] = T::strip($stripped);
                $length += mb_strlen($stripped) + 1;
            } elseif ($quote) {
                break;
            }
        }
        if ($first === null) {
            return null;
        }

        $text = implode(' ', $quote);
        if (mb_strlen($text) <= self::LEDE_CHARS) {
            $lede = self::sessionTitle($text)[0];

            return ['index' => $first, 'lede' => $lede === '' ? null : $lede, 'cut' => false];
        }
        // longer than is looked at: the sentence must end in the part that is read, or it is cut
        // at the last whole word of that part
        $head = mb_substr($text, 0, self::LEDE_CHARS);
        $space = mb_strrpos($head, ' ');
        $head = $space === false || $space === 0 ? $head : mb_substr($head, 0, $space);
        [$lede, $rest] = self::sessionTitle($head);

        return ['index' => $first, 'lede' => $lede === '' ? null : $lede, 'cut' => $rest === ''];
    }

    /**
     * Every section that is not a week, in document order, verbatim: {id, title, level, where,
     * line, md, words}. Text above the first heading is level 0 with no title.
     *
     * @return list<array<string, mixed>>
     */
    public static function sections(string $text): array
    {
        $lines = T::lines($text);
        $first = self::frontmatterEnd($lines);
        $heads = array_values(array_filter(self::sectionHeads($lines), fn ($h) => $h >= $first));
        $out = [];
        $seenWeek = false;

        $add = function (?string $title, int $level, int $line, array $body) use (&$out, &$seenWeek): void {
            $md = self::trimRules(implode("\n", $body));
            if ($md === '') {
                return;
            }
            $out[] = [
                'id' => count($out) + 1,
                'title' => $title,
                'level' => $level,
                'where' => $seenWeek ? 'after' : 'before',
                'line' => $line,
                'md' => $md,
                'words' => preg_match_all('/\w+/u', $md),
            ];
        };

        $preamble = $heads ? array_slice($lines, $first, $heads[0] - $first) : array_slice($lines, $first);
        if (! self::any($preamble, fn ($l) => preg_match(self::FENCE_OPEN, $l) === 1)) {
            $add(null, 0, $first + 1, $preamble);
        }
        foreach ($heads as $n => $h) {
            $end = $heads[$n + 1] ?? count($lines);
            $body = array_slice($lines, $h + 1, $end - $h - 1);
            if (self::any($body, fn ($b) => preg_match(self::FENCE_OPEN, $b) === 1)) {
                $seenWeek = true;

                continue;
            }
            preg_match(self::SECTION, $lines[$h], $m);
            $add(T::strip($m[2]), strlen($m[1]), $h + 1, $body);
        }

        return $out;
    }

    /**
     * @param  list<string>  $lines
     * @param  array{0: int, 1: int}|null  $bounds
     */
    private static function weekHeading(array $lines, ?array $bounds): ?string
    {
        if ($bounds === null) {
            return null;
        }

        return preg_match(self::SECTION, $lines[$bounds[0]], $m) ? T::strip($m[2]) : null;
    }

    /** The week's name with the hand-written dates and volume taken out (the heading stays verbatim). */
    public static function weekTitle(?string $heading): ?string
    {
        if ($heading === null || $heading === '') {
            return null;
        }
        $text = preg_replace('/^\s*NEDELJA\s+\d+\s*[—–-]\s*/iu', '', $heading) ?? $heading;
        $keep = [];
        foreach (explode('·', $text) as $segment) {
            $piece = T::strip($segment);
            if ($piece === '') {
                continue;
            }
            if (preg_match('/^[\d.\s–—-]+$/u', $piece)) {
                continue;
            }
            if (preg_match('/^[≤<=~\s]*\d+(?:[.,]\d+)?\s*km$/iu', $piece)) {
                continue;
            }
            $keep[] = $piece;
        }

        return $keep ? implode(' · ', $keep) : null;
    }

    /** True when the file name says the plan was archived (`<stem>_archive.md`). */
    public static function isArchived(string $stem): bool
    {
        return str_contains($stem, self::ARCHIVE_SUFFIX);
    }

    /** The plan's identity across the archive rename: the stem without `_archive`. */
    public static function slugOf(string $stem): string
    {
        return str_replace(self::ARCHIVE_SUFFIX, '', $stem);
    }

    private static function any(array $items, callable $test): bool
    {
        foreach ($items as $item) {
            if ($test($item)) {
                return true;
            }
        }

        return false;
    }

    private static function sumOrNull(array $values): ?float
    {
        $present = array_filter($values, fn ($v) => $v !== null);

        return $present ? round(array_sum($present), 1) : null;
    }
}
