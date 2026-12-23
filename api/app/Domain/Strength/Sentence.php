<?php

declare(strict_types=1);

namespace App\Domain\Strength;

/**
 * The sentence of a manual session. Every session keeps a sentence: a session is
 * what the user wrote, the sets are what it came to. A session
 * logged set by set in the manual logger has no typed sentence, so the server composes one from
 * the sets on every change, one line per movement, in the user's own shorthand:
 *
 *   Back Squat: 1x5 40 kg (zagrevanje), 3x5 80 kg
 *   Pullups: 3x8
 *   Plank: 3x60 s
 *   Bulgarian Split Squat: 3x8/8 20 kg          (per side: 8 each side, 20 kg in both hands)
 *   Farmer's Walk: 2x40 m 48 kg — note
 *
 * "NxM" is sets x reps (consecutive identical sets folded), "M/M" a per-side set, a bare number of
 * reps a set with no weight (bodyweight or band), " — " starts the line's note. Names are the
 * English identity; numbers use the user's decimal mark. Such a session is source "manual" and
 * status "parsed" with every line answered by construction, so Obradi never reads it
 * again: the composed sentence is a record, not an input.
 */
final class Sentence
{
    /** @param  list<array<string, mixed>>  $sets */
    public static function line(string $name, ?string $note, array $sets, string $locale): string
    {
        $groups = array_map(fn (array $g) => self::group($g, $locale), SetMath::groups($sets));
        $line = $groups === [] ? $name : $name.': '.implode(', ', $groups);
        $note = trim((string) $note);
        if ($note !== '') {
            $line .= ' — '.preg_replace('/\s+/u', ' ', $note);
        }

        return $line;
    }

    /** @param  array<string, mixed>  $g */
    private static function group(array $g, string $locale): string
    {
        $n = $g['count'].'x';
        $bits = [];
        $reps = $g['reps'];
        $seconds = $g['seconds'];
        $distance = $g['distance_m'];
        if ($reps !== null) {
            $head = $n.($g['per_side'] ? "{$reps}/{$reps}" : (string) $reps);
            if ($seconds !== null) {
                $bits[] = self::num($seconds, $locale).' s';
            }
            if ($distance !== null) {
                $bits[] = self::num($distance, $locale).' m';
            }
        } elseif ($seconds !== null) {
            $head = $n.self::num($seconds, $locale).' s'.($g['per_side'] ? '/'.self::num($seconds, $locale).' s' : '');
            if ($distance !== null) {
                $bits[] = self::num($distance, $locale).' m';
            }
        } elseif ($distance !== null) {
            $head = $n.self::num($distance, $locale).' m'.($g['per_side'] ? '/'.self::num($distance, $locale).' m' : '');
        } else {
            $head = rtrim($n);
        }
        if ($g['weight_kg'] !== null) {
            $bits[] = self::num($g['weight_kg'], $locale).' kg';
        }
        $text = trim($head.' '.implode(' ', $bits));
        $kind = $g['kind'] ?? 'normal';
        if ($kind !== 'normal') {
            $text .= ' ('.self::KIND[$locale === 'en' ? 'en' : 'sr'][$kind].')';
        }

        return $text;
    }

    private const KIND = [
        'sr' => ['warmup' => 'zagrevanje', 'dropset' => 'drop set', 'failure' => 'do otkaza'],
        'en' => ['warmup' => 'warm-up', 'dropset' => 'drop set', 'failure' => 'to failure'],
    ];

    /** A number in the user's decimal mark, at most two decimals, no grouping. */
    private static function num(float|int $value, string $locale): string
    {
        $text = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $locale === 'en' ? $text : str_replace('.', ',', $text);
    }
}
