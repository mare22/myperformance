<?php

namespace App\Domain\Plans\PlanFile;

/**
 * The few Python string semantics the plan file grammar (TrainingPlanFile) relies on: line
 * splitting, stripping and date checks.
 *
 * Pure functions, no state.
 */
final class PlanText
{
    /**
     * str.splitlines(): split on \n, \r\n and \r, and drop the one empty string a trailing
     * newline would leave.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $text);
        if ($lines !== false && end($lines) === '' && preg_match('/(\r\n|\n|\r)$/', $text)) {
            array_pop($lines);
        }

        return $lines === false ? [] : array_values($lines);
    }

    /**
     * str.strip(): Unicode whitespace, both ends. One anchored pass: the leading run is skipped
     * and the text is taken up to its last character that is not whitespace, so a long run of
     * spaces inside the text is never tried as its end.
     */
    public static function strip(string $s): string
    {
        return preg_match('/^\s*+(.*\S)?/su', $s, $m) ? ($m[1] ?? '') : $s;
    }

    /** str.lstrip(). */
    public static function lstrip(string $s): string
    {
        return preg_replace('/^\s+/u', '', $s) ?? $s;
    }

    /**
     * str.strip(chars) for a set of literal characters (ASCII or not), in one anchored pass. The
     * end of the text is its last character, or the newline that ends it when the newline is not
     * one of the characters: the run before that newline is stripped and the newline stays.
     */
    public static function stripChars(string $s, string $chars): string
    {
        $class = preg_quote($chars, '/');
        $newline = str_ends_with($s, "\n") && ! str_contains($chars, "\n") ? "\n" : '';
        $body = $newline === '' ? $s : substr($s, 0, -1);

        return preg_match("/^[{$class}]*+(.*[^{$class}])?/su", $body, $m) ? ($m[1] ?? '').$newline : $s;
    }

    /** str.lstrip(chars). */
    public static function lstripChars(string $s, string $chars): string
    {
        $class = preg_quote($chars, '/');

        return preg_replace("/^[{$class}]+/u", '', $s) ?? $s;
    }

    /**
     * str.partition(sep): [head, sep or '', tail].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function partition(string $s, string $sep): array
    {
        $at = strpos($s, $sep);
        if ($at === false) {
            return [$s, '', ''];
        }

        return [substr($s, 0, $at), $sep, substr($s, $at + strlen($sep))];
    }

    /** "| a | b |" -> ["a", "b"], each cell stripped. */
    public static function splitRow(string $line): array
    {
        $stripped = self::strip($line);
        if (str_starts_with($stripped, '|')) {
            $stripped = substr($stripped, 1);
        }
        if (str_ends_with($stripped, '|')) {
            $stripped = substr($stripped, 0, -1);
        }

        return array_map(self::strip(...), explode('|', $stripped));
    }

    /** A real calendar date in YYYY-MM-DD (datetime.fromisoformat after the ISO regex). */
    public static function isDate(string $value): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** str.isdigit() on one character: decimal digits plus the super/subscript and circled ones. */
    public static function isDigit(string $ch): bool
    {
        return $ch !== '' && preg_match('/^(?:\p{Nd}|[⁰¹²³⁴-⁹₀-₉①-⑨])$/u', $ch) === 1;
    }

    /** str.isupper() on one character. */
    public static function isUpper(string $ch): bool
    {
        return $ch !== '' && preg_match('/^\p{Lu}$/u', $ch) === 1;
    }
}
