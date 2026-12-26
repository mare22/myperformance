<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Plans\Writes\PlanImport;
use App\Domain\Training\Payloads\Context;
use App\Domain\Training\Payloads\Dates;
use App\Models\Enums\PlanWeekKind;
use App\Models\PlanProposal;
use App\Models\Race;

/**
 * A whole training plan the coach drafted, waiting in a proposal (payload.draft) until the athlete
 * accepts it. The draft is plain data: a title, dates, a goal race and weeks with their sessions.
 * It becomes a plan in one way only: written out as a plan file (text()) and brought in by
 * PlanImport, the writer a pasted plan goes through. So the grammar, its limits and its checks are
 * the same for a plan the athlete wrote and one the coach wrote, and the coach's plan has a text
 * the athlete can take out and bring back.
 *
 * Weeks are the athlete's own calendar weeks (their week start), clipped to the plan's first and
 * last day, with none left out. A day with no session is a rest day: the draft leaves it out and
 * text() writes it as one. A session is known by its `key` (its day and its place in that day). A
 * stored draft never changes: what the athlete wants different they say in the chat, and the coach
 * sends a new version, where `changed` marks a week that is not as it was in the one before.
 */
final class PlanDraft
{
    public const MAX_WEEKS = 53;

    public const MAX_DAY_SESSIONS = 3;

    /** A dose as the plan grammar reads it: 8km, 6-8km, <=8km, 90min, 1.5h. */
    public const DOSE = '^(<=)?\d{1,5}(\.\d{1,3})?(-\d{1,5}(\.\d{1,3})?)?(km|m|min|h)$';

    public const SPORT = '^[A-Za-z]{2,48}$';

    public const TIME = '^([01]\d|2[0-3]):[0-5]\d$';

    /** The words of one session, name and description together. */
    public const MAX_TEXT = 600;

    /** Whether a proposal holds a whole plan rather than changes to one on file. */
    public static function in(PlanProposal $p): bool
    {
        return is_array($p->payload) && is_array($p->payload['draft'] ?? null);
    }

    /**
     * The draft a tool call describes. With $base, an earlier draft: what the call leaves out stays
     * as it was, and a week it sends replaces the base's week of the same dates.
     *
     * @param  array<string, mixed>  $args  checked against ProposeTrainingPlanTool's schema
     * @param  array<string, mixed>|null  $base
     * @return array<string, mixed>
     *
     * @throws ToolError invalid_arguments, day_is_over, not_found
     */
    public static function make(Context $ctx, array $args, ?array $base = null): array
    {
        $pick = fn (string $key) => $args[$key] ?? $base[$key] ?? null;
        $start = self::day($pick('start_date'), 'start_date');
        $end = self::day($pick('end_date'), 'end_date');
        if ($end < $start) {
            throw ToolError::of('invalid_arguments', 'end_date is before start_date.');
        }
        // a new version of a draft may keep its first day after that day has passed, but not after
        // its week has: accepting it would be refused (isPast)
        if ($start < $ctx->today && ($start !== ($base['start_date'] ?? null) || self::isPast($ctx, ['start_date' => $start]))) {
            throw ToolError::of('day_is_over', "The plan starts on a day that is over ({$start}); send start_date {$ctx->today} or later."
                .($base === null ? '' : ' Weeks and sessions of the draft before that day are dropped.'));
        }
        $starts = self::weekStarts($ctx, $start, $end);
        if (count($starts) > self::MAX_WEEKS) {
            throw ToolError::of('invalid_arguments', 'The plan is longer than '.self::MAX_WEEKS.' weeks.');
        }

        $weeks = [];
        foreach ($base['weeks'] ?? [] as $week) {
            $weeks[$ctx->weekStartOf($week['start_date'])] = ['changed' => false] + $week;
        }
        $sent = [];
        foreach (array_values((array) ($args['weeks'] ?? [])) as $i => $week) {
            $monday = $ctx->weekStartOf(self::day($week['date'] ?? null, "weeks[{$i}].date"));
            if (! isset($starts[$monday])) {
                throw ToolError::of('invalid_arguments', "weeks[{$i}] ({$week['date']}) is outside the plan ({$start} to {$end}).");
            }
            if (isset($sent[$monday])) {
                throw ToolError::of('invalid_arguments', "weeks[{$i}] and weeks[{$sent[$monday]}] are the same week; send each week once with all of its sessions.");
            }
            $sent[$monday] = $i;
            $weeks[$monday] = self::against(self::week($ctx, $week, $i, $starts[$monday]), $base === null ? null : ($weeks[$monday] ?? []));
        }
        $missing = array_diff_key($starts, $weeks);
        if ($missing !== []) {
            throw ToolError::of('invalid_arguments', 'These weeks of the plan are missing: '.implode(', ', array_column($missing, 0)).'. Send every week from start_date to end_date.');
        }

        // the plan may have become shorter than its base: what falls outside is not carried along
        $kept = [];
        foreach ($starts as $monday => [$from, $to]) {
            $week = $weeks[$monday];
            $week['start_date'] = $from;
            $week['end_date'] = $to;
            $week['sessions'] = array_values(array_filter($week['sessions'], fn (array $s) => $s['date'] >= $from && $s['date'] <= $to));
            $kept[] = $week;
        }

        return self::numbered([
            'title' => self::line((string) ($pick('title') ?? '')),
            'start_date' => $start,
            'end_date' => $end,
            'race' => array_key_exists('race_id', $args) ? self::race($args['race_id']) : ($base['race'] ?? null),
            'weeks' => $kept,
        ]);
    }

    /**
     * The draft as a plan file: the header, why and what it gives up as prose, then one fence a
     * week with a row for every session and every rest day.
     *
     * @param  array<string, mixed>  $draft
     */
    public static function text(Context $ctx, array $draft, ?string $why = null, ?string $givesUp = null): string
    {
        $words = self::words($ctx);
        $out = ['---', 'plan: '.$draft['title'], 'start: '.$draft['start_date'], 'end: '.$draft['end_date'],
            'goal_race: '.($draft['race']['slug'] ?? 'null'), '---', '', '# '.$draft['title'], ''];
        foreach ([[$words['why'], $why], [$words['gives_up'], $givesUp]] as [$heading, $prose]) {
            if (($prose = self::line((string) $prose)) !== '') {
                array_push($out, "## {$heading}", '', $prose, '');
            }
        }
        foreach ($draft['weeks'] as $week) {
            array_push($out, '## '.$words['week'].' '.$week['index'].($week['title'] === null ? '' : ' - '.$week['title']), '');
            if ($week['purpose'] !== null) {
                array_push($out, '> '.$week['purpose'], '');
            }
            $info = "week={$week['index']} dates={$week['start_date']}..{$week['end_date']}";
            if ($week['kind'] !== null) {
                $info .= ' kind='.$week['kind'];
            }
            if ($week['load_target_min'] !== null && $week['load_target_max'] !== null) {
                $info .= ' load_target='.self::number($week['load_target_min']).'-'.self::number($week['load_target_max']);
            }
            array_push($out, '```plan '.$info, $words['header'], '|---|---|---|---|---|---|');
            foreach (Dates::range($week['start_date'], $week['end_date']) as $day) {
                $sessions = array_filter($week['sessions'], fn (array $s) => $s['date'] === $day);
                foreach ($sessions as $s) {
                    $tags = array_filter([$s['is_key'] ? 'key' : null, $s['start_time'] === null ? null : 'start:'.$s['start_time']]);
                    $out[] = '| '.implode(' | ', [$day, $s['sport_type'], $s['dose'] ?? '-',
                        $s['load_planned'] === null ? '-' : '~'.self::number($s['load_planned']),
                        $tags === [] ? '-' : implode(', ', $tags), $s['text']]).' |';
                }
                if ($sessions === []) {
                    $out[] = "| {$day} | ".TrainingPlanFile::REST." | - | 0 | - | {$words['rest']} |";
                }
            }
            array_push($out, '```', '');
        }

        return rtrim(implode("\n", $out))."\n";
    }

    /**
     * What bringing the draft in would do now (PlanImport's own check, nothing written).
     *
     * @param  array<string, mixed>  $payload  a proposal's payload
     * @return array<string, mixed>
     */
    public static function check(Context $ctx, array $payload): array
    {
        return PlanImport::run($ctx->user, self::text($ctx, $payload['draft'], $payload['why'] ?? null, $payload['gives_up'] ?? null), true);
    }

    /**
     * Whether the waiting draft still makes sense: a plan whose first week is over would put days
     * nobody was asked to train behind the athlete.
     *
     * @param  array<string, mixed>  $draft
     */
    public static function isPast(Context $ctx, array $draft): bool
    {
        return $draft['start_date'] < $ctx->weekStartOf($ctx->today);
    }

    /**
     * The draft as it is read: each week with `first_day`, the first day of its calendar week (a
     * plan may start in the middle of one), and what its sessions add up to, `distance_m` and
     * `duration_s`, each the top of a range and null when no session gives one. The goal race is
     * not in them: it would dwarf the training.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public static function shown(Context $ctx, array $draft): array
    {
        $race = $draft['race']['date'] ?? null;
        foreach ($draft['weeks'] as $i => $week) {
            $sum = ['distance_m' => null, 'duration_s' => null];
            foreach ($week['sessions'] as $s) {
                foreach (['distance_m' => $s['distance_max_m'], 'duration_s' => $s['duration_max_s']] as $what => $value) {
                    if ($value !== null && $s['date'] !== $race) {
                        $sum[$what] = ($sum[$what] ?? 0) + $value;
                    }
                }
            }
            $draft['weeks'][$i] = ['first_day' => $ctx->weekStartOf($week['start_date'])] + $sum + $week;
        }

        return $draft;
    }

    // ------------------------------------------------------------------ parts

    /**
     * The plan's weeks by the first day of the calendar week they are in: [first day, last day].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function weekStarts(Context $ctx, string $start, string $end): array
    {
        $out = [];
        for ($first = $ctx->weekStartOf($start); $first <= $end && count($out) <= self::MAX_WEEKS; $first = Dates::shift($first, 7)) {
            $out[$first] = [max($first, $start), min(Dates::shift($first, 6), $end)];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $week
     * @param  array{0: string, 1: string}  $days
     * @return array<string, mixed>
     */
    private static function week(Context $ctx, array $week, int $i, array $days): array
    {
        [$from, $to] = $days;
        $min = $week['load_target_min'] ?? null;
        $max = $week['load_target_max'] ?? null;
        if (($min === null) !== ($max === null) || ($min !== null && $max < $min)) {
            throw ToolError::of('invalid_arguments', "weeks[{$i}]: send load_target_min and load_target_max together, the smaller first, or neither.");
        }
        $sessions = [];
        $perDay = [];
        foreach (array_values((array) ($week['sessions'] ?? [])) as $n => $s) {
            $at = "weeks[{$i}].sessions[{$n}]";
            $date = self::day($s['date'], "{$at}.date");
            if ($date < $from || $date > $to) {
                throw ToolError::of('invalid_arguments', "{$at} ({$date}) is outside its week ({$from} to {$to}).");
            }
            $text = self::line((string) $s['text']);
            if ($text === '') {
                throw ToolError::of('invalid_arguments', "{$at}.text is empty.");
            }
            if (($perDay[$date] = ($perDay[$date] ?? 0) + 1) > self::MAX_DAY_SESSIONS) {
                throw ToolError::of('invalid_arguments', "{$at}: at most ".self::MAX_DAY_SESSIONS.' sessions on one day.');
            }
            $sessions[] = [
                'date' => $date,
                'sport_type' => (string) $s['sport_type'],
                'dose' => $s['dose'] ?? null,
                'load_planned' => isset($s['load_planned']) ? round((float) $s['load_planned'], 1) : null,
                'is_key' => (bool) ($s['is_key'] ?? false),
                'start_time' => $s['start_time'] ?? null,
                'text' => $text,
            ];
        }
        $title = self::line((string) ($week['title'] ?? ''));
        $purpose = self::line((string) ($week['purpose'] ?? ''));

        return [
            'start_date' => $from,
            'end_date' => $to,
            'kind' => in_array($week['kind'] ?? null, PlanWeekKind::values(), true) ? $week['kind'] : null,
            'load_target_min' => $min === null ? null : (float) $min,
            'load_target_max' => $max === null ? null : (float) $max,
            'title' => $title === '' ? null : $title,
            'purpose' => $purpose === '' ? null : $purpose,
            'changed' => false,
            'sessions' => $sessions,
        ];
    }

    /**
     * A week the coach sent again, beside the same week of the version before ($before; empty when
     * that version had none, null for a first draft): it is marked when anything in it or about it
     * is different.
     *
     * @param  array<string, mixed>  $week
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>
     */
    private static function against(array $week, ?array $before): array
    {
        if ($before === null) {
            return $week;
        }
        $same = ['date', 'sport_type', 'dose', 'load_planned', 'is_key', 'start_time', 'text'];
        $mark = fn (array $s): string => (string) json_encode(array_map(fn (string $k) => is_numeric($s[$k]) ? (float) $s[$k] : $s[$k], $same));
        [$was, $is] = [array_map($mark, $before['sessions'] ?? []), array_map($mark, $week['sessions'])];
        sort($was);
        sort($is);
        $about = fn (array $w): array => array_map(fn (string $k) => is_numeric($w[$k] ?? null) ? (float) $w[$k] : ($w[$k] ?? null),
            ['kind', 'title', 'purpose', 'load_target_min', 'load_target_max']);
        $week['changed'] = $before === [] || $was !== $is || $about($before) !== $about($week);

        return $week;
    }

    /**
     * Weeks counted from 1 and sessions in the order of their days, each with its key, its dose in
     * SI units and its text split as the plan will show it (`name` is the first sentence, `detail`
     * the rest).
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private static function numbered(array $draft): array
    {
        foreach ($draft['weeks'] as $w => $week) {
            $sessions = $week['sessions'];
            usort($sessions, fn (array $a, array $b) => strcmp($a['date'], $b['date']));
            $seen = [];
            foreach ($sessions as $s => $row) {
                $seen[$row['date']] = ($seen[$row['date']] ?? 0) + 1;
                [$name, $detail] = TrainingPlanFile::sessionTitle($row['text']);
                [$dose] = TrainingPlanFile::parseDose((string) ($row['dose'] ?? ''));
                unset($dose['dose_text']);
                $sessions[$s] = array_merge($row, $dose, ['key' => $row['date'].'.'.$seen[$row['date']], 'name' => $name, 'detail' => $detail === '' ? null : $detail]);
            }
            $draft['weeks'][$w] = array_merge($week, ['index' => $w + 1, 'sessions' => $sessions]);
        }

        return $draft;
    }

    /** @return array{id: int, slug: string, name: string, date: string}|null */
    private static function race(mixed $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $race = Race::query()->find((int) $id);
        if ($race === null) {
            throw ToolError::of('not_found', 'No race with that id for this athlete (see races in athlete_profile).');
        }

        return ['id' => (int) $race->getKey(), 'slug' => (string) $race->slug, 'name' => (string) $race->name, 'date' => $race->local_date->format('Y-m-d')];
    }

    private static function day(mixed $value, string $name): string
    {
        if (! Dates::valid($value)) {
            throw ToolError::of('invalid_arguments', "{$name} is not a real date (YYYY-MM-DD).");
        }

        return (string) $value;
    }

    /**
     * One line of text: a line break would end the row, the quote or the heading it stands in, and
     * a code fence would open a week of its own.
     */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', str_replace('```', '', $text)));
    }

    private static function number(int|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');
    }

    /** @return array{week: string, rest: string, why: string, gives_up: string, header: string} */
    private static function words(Context $ctx): array
    {
        $locale = $ctx->user->locale instanceof \BackedEnum ? $ctx->user->locale->value : $ctx->user->locale;

        return $locale === 'en'
            ? ['week' => 'Week', 'rest' => 'Rest.', 'why' => 'Why this plan', 'gives_up' => 'What it gives up',
                'header' => '| Date | Sport | Dose | Load | Tags | Session |']
            : ['week' => 'Nedelja', 'rest' => 'Odmor.', 'why' => 'Zašto ovaj plan', 'gives_up' => 'Čega se odričeš',
                'header' => '| Datum | Sport | Doza | Opterećenje | Oznake | Trening |'];
    }
}
