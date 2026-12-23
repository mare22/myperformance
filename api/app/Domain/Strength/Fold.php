<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * One way to compare exercise names: lower case, Serbian diacritics folded (č ć -> c, š -> s,
 * ž -> z, đ -> dj), any other accent dropped, punctuation and
 * underscores read as spaces, runs of spaces collapsed. Both sides of every comparison go through
 * it, so "čučanj", "Čučanj" and "cucanj" are one word and "Farmer's_Walk" is "farmer s walk".
 *
 * Folding is not fuzziness: exact resolution compares folded strings for equality and nothing
 * else (two candidates means neither); only the search ranks partial matches, and the user picks.
 */
final class Fold
{
    private const SERBIAN = [
        'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'dj',
        'Č' => 'c', 'Ć' => 'c', 'Š' => 's', 'Ž' => 'z', 'Đ' => 'dj',
    ];

    public static function text(?string $text): string
    {
        $out = strtr(trim((string) $text), self::SERBIAN);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($out, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $out = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        $out = mb_strtolower($out);
        $out = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $out);

        return trim($out);
    }

    /** True when the text has a Serbian letter (a new movement's name must be English). */
    public static function hasSerbianLetter(string $text): bool
    {
        return (bool) preg_match('/[čćžšđČĆŽŠĐ]/u', $text);
    }

    /** A book key for a new movement of the user's own: the folded name with dashes. */
    public static function key(string $name): string
    {
        return mb_substr(str_replace(' ', '-', self::text($name)), 0, 128);
    }
}
