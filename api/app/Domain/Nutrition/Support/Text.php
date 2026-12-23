<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use Normalizer;

/**
 * Text the food log matches on.
 *
 * - fold(): what a search compares - lower case, every accent dropped and `đ` written `dj` (the
 *   ASCII digraph Serbian uses when the letter is missing), so `djumbir` finds `Đumbir` and the
 *   other way round. SQL folds a column the same way (Text::FOLD_SQL).
 * - slug(): a food's or recipe's key (exact-match name resolution): lower case, with `đ` as
 *   `d` and anything that is not a letter or digit as one hyphen.
 * - latin(): Serbian (and Macedonian) Cyrillic written in Latin (`Млеко` -> `Mleko`, `Ђ` -> `Đ`),
 *   so a product named in Cyrillic is found by Latin typing and the other way round; fold()
 *   applies it first.
 */
final class Text
{
    /** Cyrillic to Serbian Latin, Macedonian letters and a few Russian ones included. */
    private const CYRILLIC = [
        'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Ђ' => 'Đ', 'Е' => 'E', 'Ж' => 'Ž',
        'З' => 'Z', 'И' => 'I', 'Ј' => 'J', 'К' => 'K', 'Л' => 'L', 'Љ' => 'Lj', 'М' => 'M', 'Н' => 'N',
        'Њ' => 'Nj', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'Ћ' => 'Ć', 'У' => 'U',
        'Ф' => 'F', 'Х' => 'H', 'Ц' => 'C', 'Ч' => 'Č', 'Џ' => 'Dž', 'Ш' => 'Š', 'Ѓ' => 'Gj', 'Ќ' => 'Kj',
        'Ѕ' => 'Dz', 'Й' => 'J', 'Ы' => 'Y', 'Э' => 'E', 'Ю' => 'Ju', 'Я' => 'Ja', 'Щ' => 'Šč', 'Ъ' => '',
        'Ь' => '', 'Ё' => 'Jo', 'Є' => 'Je', 'І' => 'I', 'Ї' => 'Ji',
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'ђ' => 'đ', 'е' => 'e', 'ж' => 'ž',
        'з' => 'z', 'и' => 'i', 'ј' => 'j', 'к' => 'k', 'л' => 'l', 'љ' => 'lj', 'м' => 'm', 'н' => 'n',
        'њ' => 'nj', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'ћ' => 'ć', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'č', 'џ' => 'dž', 'ш' => 'š', 'ѓ' => 'gj', 'ќ' => 'kj',
        'ѕ' => 'dz', 'й' => 'j', 'ы' => 'y', 'э' => 'e', 'ю' => 'ju', 'я' => 'ja', 'щ' => 'šč', 'ъ' => '',
        'ь' => '', 'ё' => 'jo', 'є' => 'je', 'і' => 'i', 'ї' => 'ji',
    ];

    /** Cyrillic letters written in Serbian Latin; everything else stays as it is. */
    public static function latin(?string $text): string
    {
        $text = (string) $text;

        return preg_match('/\p{Cyrillic}/u', $text) ? strtr($text, self::CYRILLIC) : $text;
    }

    /** Whether most of the letters are Cyrillic (a product name written in Cyrillic). */
    public static function isCyrillic(?string $text): bool
    {
        $cyr = preg_match_all('/\p{Cyrillic}/u', (string) $text);
        $lat = preg_match_all('/\p{Latin}/u', (string) $text);

        return $cyr > 0 && $cyr >= $lat;
    }

    /** A column folded the way fold() folds a string (`%s` = the column). */
    public const FOLD_SQL = "lower(replace(replace(translate(%s, 'ČĆŠŽčćšžÉéÈèÜüÖöÄä', 'CCSZccszEeEeUuOoAa'), 'Đ', 'Dj'), 'đ', 'dj'))";

    public static function fold(?string $text): string
    {
        $text = strtr(self::latin(trim((string) $text)), ['đ' => 'dj', 'Đ' => 'Dj', 'ð' => 'd', 'Ð' => 'D']);
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }

        return (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));
    }

    public static function slug(?string $name): string
    {
        $text = strtr(mb_strtolower(self::latin(trim((string) $name))), ['đ' => 'd', 'ð' => 'd']);
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if (is_string($decomposed)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }
        $text = trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');

        return $text === '' ? 'nepoznato' : mb_substr($text, 0, 120);
    }

    /** A number inside a Serbian sentence: decimal comma, no grouping (an agent reads it back). */
    public static function sr(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');

        return str_replace('.', ',', $text === '-0' ? '0' : $text);
    }

    /** `1 porcija`, `2 porcije`, `5 porcija`, `1,5 porcije` - the noun follows the number. */
    public static function servings(float $n): string
    {
        $text = self::sr($n);
        if (abs($n) != floor(abs($n))) {
            return "{$text} porcije";
        }
        $whole = (int) abs($n);
        $last = $whole % 10;
        $lastTwo = $whole % 100;
        if ($last === 1 && $lastTwo !== 11) {
            return "{$text} porcija";
        }
        if (in_array($last, [2, 3, 4], true) && ! in_array($lastTwo, [12, 13, 14], true)) {
            return "{$text} porcije";
        }

        return "{$text} porcija";
    }
}
