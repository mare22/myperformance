<?php

declare(strict_types=1);

namespace App\Domain\Plans\PlanFile;

/**
 * What a parse note means for someone bringing a plan in: a stable code the screen translates,
 * the value as it was written, and whether the note is an error (something the text asks for
 * would be lost: a week, a row) or a warning (the row is kept and one value in it is left empty).
 *
 * The notes are the English sentences TrainingPlanFile and PlanFileRows write (and that
 * training_plans.parse_notes keeps); this table is the one place that reads them back. A note it
 * does not know is an error, so a new kind of note is never waved through as harmless.
 */
final class PlanNotes
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    /** The code of a note this table does not know. */
    public const UNKNOWN = 'unreadable';

    /** How much of a written value an answer repeats. */
    private const VALUE_CHARS = 80;

    /** [pattern, code, level]; the pattern's first group is the value as written. */
    private const KINDS = [
        ['/^```plan fence is never closed$/', 'fence_unclosed', self::ERROR],
        ['/^the fence has no dates=ISO\.\.ISO$/', 'fence_no_dates', self::ERROR],
        ['/^dates=(.*) ends before it starts$/su', 'fence_dates_order', self::ERROR],
        ['/^dates=(.*) is not (?:a real date|ISO\.\.ISO)$/su', 'fence_dates', self::ERROR],
        ['/^row has (\d+) columns, the grammar has \d+$/', 'row_columns', self::ERROR],
        ["/^date '(.*)' is not ISO or ISO\.\.ISO$/su", 'row_date', self::ERROR],
        ['/^week=(-?\d+) is used by another fence; this week is not imported$/', 'week_duplicate', self::ERROR],
        ['/^week=(.*) is not a number$/su', 'week_number', self::WARNING],
        ['/^kind=(.*) is not one of [a-z, ]+$/su', 'week_kind', self::WARNING],
        ['/^load_target=(.*) is not min-max$/su', 'load_target', self::WARNING],
        ['/^load_target ends below where it starts; left empty$/', 'load_target_order', self::WARNING],
        ["/^dose '(.*)' is not a number with km\/m\/min\/h$/su", 'dose', self::WARNING],
        ["/^load '(.*)' is not a number \(use `90`, `~90` or `-`\)$/su", 'load', self::WARNING],
        ['/^flex:(.*) is not a whole number of days$/su', 'tag_flex', self::WARNING],
        ['/^start:(.*) is not HH:MM$/su', 'tag_start', self::WARNING],
        ['/^strava:(.*) is not an activity id$/su', 'tag_strava', self::WARNING],
        ['/^skip:(.*) is not one of [a-z, ]+$/su', 'tag_skip', self::WARNING],
        ["/^unknown tag '(.*)'$/su", 'tag_unknown', self::WARNING],
        ['/^the purpose quote has no sentence end in its first \d+ characters; cut there$/', 'purpose_cut', self::WARNING],
    ];

    /**
     * A parse note as the grammar wrote it, read back. The `note` answered is the sentence with
     * the written value left out.
     *
     * @param  array{line?: ?int, note?: string}  $note
     * @return array{line: ?int, level: string, code: string, value: ?string, note: string}
     */
    public static function classify(array $note): array
    {
        $text = (string) ($note['note'] ?? '');
        $line = isset($note['line']) ? (int) $note['line'] : null;
        foreach (self::KINDS as [$pattern, $code, $level]) {
            if (! preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            if (! isset($m[1])) {
                return ['line' => $line, 'level' => $level, 'code' => $code, 'value' => null, 'note' => $text];
            }
            [$value, $at] = $m[1];

            return [
                'line' => $line,
                'level' => $level,
                'code' => $code,
                'value' => self::value($value),
                'note' => substr($text, 0, $at).'…'.substr($text, $at + strlen($value)),
            ];
        }

        return ['line' => $line, 'level' => self::ERROR, 'code' => self::UNKNOWN, 'value' => null, 'note' => 'a note the reader does not know'];
    }

    /**
     * A note the grammar did not write (a check made on the rows that were read).
     *
     * @return array{line: ?int, level: string, code: string, value: ?string, note: string}
     */
    public static function make(?int $line, string $level, string $code, ?string $value, string $note): array
    {
        return ['line' => $line, 'level' => $level, 'code' => $code, 'value' => $value === null ? null : self::value($value), 'note' => $note];
    }

    private static function value(string $value): string
    {
        return mb_strlen($value) > self::VALUE_CHARS ? mb_substr($value, 0, self::VALUE_CHARS).'…' : $value;
    }
}
