<?php

declare(strict_types=1);

namespace App\Domain\Plans;

/**
 * A session's prose read as a workout: a short name, the parts in order and what is left of the
 * prose once the parts are taken out.
 *
 * The plan is prose (`prescription_md`, verbatim); this only reads the shapes the plans are written
 * in, and every number comes from the text: "20 %. Tempo: 3 × 12 min na pulsu 160—170 (~4,9—5,1
 * km/h), između 3 min lagano. 10 min lagano pre, hlađenje na 5 %." is a warm-up, three reps with
 * two recoveries and a cool-down; "20 %, dugo lagano 110—120 min, puls 130—145 — oko 4,2 km/h"
 * is one steady part. A cool-down the text gives no length is what remains of the session's
 * duration (`derived: true`), or has no length at all when the session has none. A shape it does
 * not know (kilometres, a conditional add-on, strength, rest) yields no steps - the card then shows
 * the name and the rest of the prose - never a guess. Pure: no database, no clock.
 */
final class Workout
{
    private const NUM = '\d+(?:[.,]\d+)?';

    /**
     * @return array{name: ?string, rest: ?string, steps: ?list<array<string, mixed>>, grade_pct: ?float}
     */
    public static function read(?string $md, ?string $title, ?int $durationMinS = null, ?int $durationMaxS = null): array
    {
        $raw = trim((string) ($md ?? ''));
        if ($raw === '') {
            $raw = trim((string) ($title ?? ''));
        }
        if ($raw === '') {
            return ['name' => null, 'rest' => null, 'steps' => null, 'grade_pct' => null];
        }

        [$lead, $after] = self::lead($raw);
        $text = self::plain($raw);
        $sentences = self::sentences($text);

        $grade = null;
        if (preg_match('/^(?<g>'.self::NUM.')\s*%\s*[.,]\s*/u', $sentences[0] ?? '', $m)) {
            $grade = self::float($m['g']);
        }

        $parsed = self::intervals($sentences, $grade, $durationMinS, $durationMaxS)
            ?? self::parts($sentences, $grade, $durationMinS, $durationMaxS)
            ?? self::steady($sentences, $grade, $durationMinS, $durationMaxS);

        if ($parsed !== null) {
            // the hints read out of the parts first (they belong to them), then the prose left over
            $rest = array_map(fn (string $n) => self::sentence($n), $parsed['notes']);
            foreach ($sentences as $i => $s) {
                if (! in_array($i, $parsed['used'], true)) {
                    $rest[] = $s;
                }
            }

            return ['name' => $parsed['name'], 'rest' => self::join($rest), 'steps' => $parsed['steps'], 'grade_pct' => $grade];
        }

        // no shape: the bold lead (or the first sentence) names it, the rest is the note
        if ($lead !== null) {
            $name = self::cleanName($lead);
            $rest = self::plain($after);
        } else {
            $name = self::cleanName($sentences[0] ?? $text);
            $rest = self::join(array_slice($sentences, 1));
        }
        $rest = $rest === null ? null : self::sentence(ltrim($rest, " ,;:—–-\u{00a0}"));

        return ['name' => $name === '' ? null : $name, 'rest' => $rest === '' ? null : $rest, 'steps' => null, 'grade_pct' => $grade];
    }

    /**
     * "Tempo: 3 × 12 min na pulsu 160–170 (~4,9–5,1 km/h), između 3 min lagano." plus "10 min
     * lagano pre, hlađenje na 5 %." - the reps with their recoveries, the warm-up and the cool-down.
     *
     * @param  list<string>  $sentences
     * @return array{name: string, steps: list<array<string, mixed>>, used: list<int>, notes: list<string>}|null
     */
    private static function intervals(array $sentences, ?float $grade, ?int $dMin, ?int $dMax): ?array
    {
        $rep = '/(?<label>\p{Lu}[\p{L}\d ]{1,24}?)\s*:\s*(?<n>\d{1,2})\s*[×x]\s*(?<m>'.self::NUM.')\s*min\b(?:\s+na\s+pulsu\s+(?<lo>\d{2,3})\s*[–-]\s*(?<hi>\d{2,3}))?/u';
        foreach ($sentences as $i => $s) {
            if (! preg_match($rep, $s, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $label = trim($m['label'][0]);
            $n = (int) $m['n'][0];
            $repS = self::seconds($m['m'][0]);
            $lo = isset($m['lo']) && $m['lo'][0] !== '' ? (int) $m['lo'][0] : null;
            $hi = isset($m['hi']) && $m['hi'][0] !== '' ? (int) $m['hi'][0] : null;
            $tail = substr($s, $m[0][1] + strlen($m[0][0]));
            $notes = [];
            [$speed, $tail, $hint] = self::paren($tail);
            if ($hint !== null) {
                $notes[] = $hint;
            }
            $recoveryS = null;
            if (preg_match('/između\s+(?<r>'.self::NUM.')\s*min\s+lagano/u', $tail, $r)) {
                $recoveryS = self::seconds($r['r']);
            } elseif (preg_match('/odmor\s+(?<r>\d+(?::\d{2})?(?:[.,]\d+)?)\s*(?:min)?/u', $tail, $r)) {
                $recoveryS = self::seconds($r['r']);
            }
            $used = [$i];
            if ($i > 0 && self::isGradeOnly($sentences[$i - 1])) {
                $used[] = $i - 1;
            }
            // warm-up and cool-down: this sentence or the next one
            $warmS = null;
            $coolGrade = null;
            $coolS = null;
            $scan = [$i => $tail];
            if (isset($sentences[$i + 1])) {
                $scan[$i + 1] = $sentences[$i + 1];
            }
            foreach ($scan as $j => $part) {
                $hit = false;
                if (preg_match('/(?<w>'.self::NUM.')\s*min\s+lagano\s+pre\b/u', $part, $w)) {
                    $warmS = self::seconds($w['w']);
                    $hit = true;
                }
                if (preg_match('/hlađenj\p{L}*(?:\s+na\s+(?<g>'.self::NUM.')\s*%)?/u', $part, $c)) {
                    $coolGrade = isset($c['g']) && $c['g'] !== '' ? self::float($c['g']) : null;
                    $coolS = $coolS ?? -1;
                    $hit = true;
                }
                if (preg_match('/(?<c>'.self::NUM.')\s*min\s+hlađenj/u', $part, $c2)) {
                    $coolS = self::seconds($c2['c']);
                    $hit = true;
                }
                if (preg_match('/\b\d+(?:[.,]\d+)?\s*(?:[–-]\s*\d+(?:[.,]\d+)?\s*)?km\s+(?:zagrevanj|hlađenj)/u', $part)) {
                    // a part in kilometres: the time axis cannot hold it - the name, no steps
                    return ['name' => "{$label} {$n} × ".self::minutes($repS).' min', 'steps' => null, 'used' => [$i], 'notes' => []];
                }
                if ($hit && $j !== $i) {
                    $used[] = $j;
                }
            }

            $steps = [];
            if ($warmS !== null) {
                $steps[] = self::step('warmup', null, $warmS, $warmS, $grade);
            }
            for ($k = 1; $k <= $n; $k++) {
                $steps[] = self::step('work', $label, $repS, $repS, $grade, $lo, $hi, $speed) + ['rep' => $k, 'reps' => $n];
                if ($k < $n && $recoveryS !== null) {
                    $steps[] = self::step('recovery', null, $recoveryS, $recoveryS, $grade);
                }
            }
            if ($coolS !== null) {
                $steps[] = self::cooldown($steps, $coolS, $coolGrade ?? $grade, $dMin, $dMax);
            }
            sort($used);

            return ['name' => "{$label} {$n} × ".self::minutes($repS).' min', 'steps' => $steps, 'used' => $used, 'notes' => $notes];
        }

        return null;
    }

    /**
     * "Steady: 15 min lagano, 35 min na pulsu 145–152, hlađenje na 5 %." and "Progresivno: 20 min
     * lagano, 40 min postepeno sa 145 na 155, hlađenje na 5 %." - named parts in order.
     *
     * @param  list<string>  $sentences
     * @return array{name: string, steps: list<array<string, mixed>>, used: list<int>, notes: list<string>}|null
     */
    private static function parts(array $sentences, ?float $grade, ?int $dMin, ?int $dMax): ?array
    {
        foreach ($sentences as $i => $s) {
            if (! preg_match('/^(?:'.self::NUM.'\s*%\s*[.,]\s*)?(?<label>\p{Lu}[\p{L} ]{1,20}?)\s*:\s*(?<body>.+)$/u', $s, $m)) {
                continue;
            }
            $body = $m['body'];
            if (! preg_match('/^\d/u', $body)) {
                continue;
            }
            $used = [$i];
            $label = trim($m['label']);
            $chunks = array_values(array_filter(array_map('trim', preg_split('/,\s*/u', rtrim($body, '.')))));
            $steps = [];
            $cool = null;
            foreach ($chunks as $k => $chunk) {
                if (preg_match('/^(?<d>'.self::NUM.')\s*min\s+lagano$/u', $chunk, $c)) {
                    $steps[] = self::step($k === 0 ? 'warmup' : 'recovery', null, self::seconds($c['d']), self::seconds($c['d']), $grade);
                } elseif (preg_match('/^(?<d>'.self::NUM.')\s*min\s+na\s+pulsu\s+(?<lo>\d{2,3})\s*[–-]\s*(?<hi>\d{2,3})$/u', $chunk, $c)) {
                    $steps[] = self::step('work', $label, self::seconds($c['d']), self::seconds($c['d']), $grade, (int) $c['lo'], (int) $c['hi']);
                } elseif (preg_match('/^(?<d>'.self::NUM.')\s*min\s+postepeno\s+sa\s+(?<lo>\d{2,3})\s+na\s+(?<hi>\d{2,3})$/u', $chunk, $c)) {
                    $steps[] = self::step('work', $label, self::seconds($c['d']), self::seconds($c['d']), $grade, (int) $c['lo'], (int) $c['hi']) + ['progressive' => true];
                } elseif (preg_match('/^hlađenj\p{L}*(?:\s+na\s+(?<g>'.self::NUM.')\s*%)?$/u', $chunk, $c)) {
                    $cool = [-1, isset($c['g']) && $c['g'] !== '' ? self::float($c['g']) : $grade];
                } elseif (preg_match('/^(?<d>'.self::NUM.')\s*min\s+hlađenj\p{L}*$/u', $chunk, $c)) {
                    $cool = [self::seconds($c['d']), $grade];
                } else {
                    return null; // a part it cannot read: no steps rather than a wrong picture
                }
            }
            if (! array_filter($steps, fn ($st) => $st['kind'] === 'work')) {
                return null;
            }
            if ($cool !== null) {
                $steps[] = self::cooldown($steps, $cool[0], $cool[1], $dMin, $dMax);
            }
            if ($i > 0 && self::isGradeOnly($sentences[$i - 1])) {
                $used[] = $i - 1;
            }
            sort($used);

            return ['name' => $label, 'steps' => $steps, 'used' => $used, 'notes' => []];
        }

        return null;
    }

    /**
     * "20 %, dugo lagano 110–120 min, puls 130–145 — oko 4,2 km/h, pred kraj i sporije." with an
     * optional "Na kraju 8–10 min unazad." - one steady part, the backwards walk after it.
     *
     * @param  list<string>  $sentences
     * @return array{name: string, steps: list<array<string, mixed>>, used: list<int>, notes: list<string>}|null
     */
    private static function steady(array $sentences, ?float $grade, ?int $dMin, ?int $dMax): ?array
    {
        $first = $sentences[0] ?? '';
        if (! preg_match('/^(?:'.self::NUM.'\s*%\s*[.,]\s*|\p{L}+,\s*)?(?<long>dugo\s+)?lagano\s+(?<a>\d{1,3})(?:\s*[–-]\s*(?<b>\d{1,3}))?\s*min\b(?<tail>.*)$/iu', $first, $m)) {
            return null;
        }
        $a = (int) $m['a'] * 60;
        $b = isset($m['b']) && $m['b'] !== '' ? (int) $m['b'] * 60 : $a;
        $tail = $m['tail'];
        $lo = $hi = null;
        if (preg_match('/puls\s+(?<lo>\d{2,3})\s*[–-]\s*(?<hi>\d{2,3})/u', $tail, $h)) {
            [$lo, $hi] = [(int) $h['lo'], (int) $h['hi']];
        }
        $speed = null;
        $notes = [];
        if (preg_match('/(?:oko|~)\s*(?<s1>'.self::NUM.')(?:\s*[–-]\s*(?<s2>'.self::NUM.'))?\s*km\/h(?<after>[^.]*)/u', $tail, $v)) {
            $note = trim(ltrim(trim($v['after']), ',;'));
            $short = $note !== '' && mb_strlen($note) <= 24;
            $speed = ['lo' => self::float($v['s1']), 'hi' => isset($v['s2']) && $v['s2'] !== '' ? self::float($v['s2']) : self::float($v['s1']), 'approx' => true,
                'note' => $short ? $note : null];
            if ($note !== '' && ! $short) {
                $notes[] = $note;
            }
        }
        $used = [0];

        // "Na kraju 8–10 min unazad (, 1,5–2 km/h, uz rukohvate)." - inside the session's minutes
        $back = null;
        foreach ($sentences as $i => $s) {
            if ($i > 0 && preg_match('/^Na kraju\s+(?<a>\d{1,2})(?:\s*[–-]\s*(?<b>\d{1,2}))?\s*min\s+unazad(?<tail>.*)$/u', $s, $k)) {
                $bs = [(int) $k['a'] * 60, isset($k['b']) && $k['b'] !== '' ? (int) $k['b'] * 60 : (int) $k['a'] * 60];
                $bspeed = null;
                if (preg_match('/(?<s1>'.self::NUM.')(?:\s*[–-]\s*(?<s2>'.self::NUM.'))?\s*km\/h(?<after>[^.]*)/u', $k['tail'], $bv)) {
                    $note = trim(ltrim(trim($bv['after']), ',;'));
                    $bspeed = ['lo' => self::float($bv['s1']), 'hi' => isset($bv['s2']) && $bv['s2'] !== '' ? self::float($bv['s2']) : self::float($bv['s1']), 'approx' => false,
                        'note' => $note !== '' && mb_strlen($note) <= 24 ? $note : null];
                }
                $back = self::step('backward', null, $bs[0], $bs[1], $grade, null, null, $bspeed);
                $used[] = $i;
                break;
            }
        }
        if ($back !== null) {
            // the steady part is the session minus the walk backwards
            $a = max(60, $a - $back['duration_max_s']);
            $b = max($a, $b - $back['duration_min_s']);
        }
        $steps = [self::step('work', $m['long'] !== '' ? 'Dugo lagano' : 'Lagano', $a, $b, $grade, $lo, $hi, $speed)];
        if ($back !== null) {
            $steps[] = $back;
        }

        return ['name' => $m['long'] !== '' ? 'Dugo lagano' : 'Lagano', 'steps' => $steps, 'used' => $used, 'notes' => $notes];
    }

    /**
     * A parenthesis right after the reps: the speed, "gornja granica 170" (the band's own top, so
     * dropped) and whatever else it says (a hint, kept for the note).
     *
     * @return array{0: ?array<string, mixed>, 1: string, 2: ?string}
     */
    private static function paren(string $tail): array
    {
        if (! preg_match('/^\s*\((?<in>[^)]*)\)/u', $tail, $p)) {
            return [null, $tail, null];
        }
        $in = $p['in'];
        $speed = null;
        if (preg_match('/(?<ap>~|oko\s*)?\s*(?<s1>'.self::NUM.')(?:\s*[–-]\s*(?<s2>'.self::NUM.'))?\s*km\/h/u', $in, $v)) {
            $speed = ['lo' => self::float($v['s1']), 'hi' => isset($v['s2']) && $v['s2'] !== '' ? self::float($v['s2']) : self::float($v['s1']), 'approx' => ($v['ap'] ?? '') !== '', 'note' => null];
            $in = str_replace($v[0], '', $in);
        }
        $in = preg_replace('/gornja granica\s+\d{2,3}/u', '', $in) ?? $in;
        $hint = trim($in, " ,;\u{00a0}");

        return [$speed, substr($tail, strlen($p[0])), $hint === '' ? null : $hint];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private static function cooldown(array $steps, int $stated, ?float $grade, ?int $dMin, ?int $dMax): array
    {
        if ($stated > 0) {
            return self::step('cooldown', null, $stated, $stated, $grade);
        }
        $usedMin = array_sum(array_column($steps, 'duration_min_s'));
        $usedMax = array_sum(array_column($steps, 'duration_max_s'));
        $lo = $dMin !== null ? $dMin - $usedMax : null;
        $hi = ($dMax ?? $dMin) !== null ? ($dMax ?? $dMin) - $usedMin : null;
        $step = ($lo === null || $hi === null || $hi <= 0)
            ? self::step('cooldown', null, null, null, $grade)
            : self::step('cooldown', null, max(0, $lo), $hi, $grade);
        $step['derived'] = true;

        return $step;
    }

    /**
     * @param  array<string, mixed>|null  $speed
     * @return array<string, mixed>
     */
    private static function step(string $kind, ?string $label, ?int $minS, ?int $maxS, ?float $grade, ?int $lo = null, ?int $hi = null, ?array $speed = null): array
    {
        return [
            'kind' => $kind,
            'label' => $label,
            'duration_min_s' => $minS,
            'duration_max_s' => $maxS,
            'derived' => false,
            'hr_lo' => $lo,
            'hr_hi' => $hi,
            'speed_lo_kmh' => $speed['lo'] ?? null,
            'speed_hi_kmh' => $speed['hi'] ?? null,
            'speed_approx' => (bool) ($speed['approx'] ?? false),
            'speed_note' => $speed['note'] ?? null,
            'grade_pct' => $grade,
        ];
    }

    /**
     * The bold span the prose opens with ("**Ground — noge, lakše.**", "🎯 **TEST …**") and the text
     * after it, or [null, text].
     *
     * @return array{0: ?string, 1: string}
     */
    private static function lead(string $md): array
    {
        if (preg_match('/^\s*(?:[^\p{L}\p{N}*_]{1,4}\s*)?(\*\*|__)(?<lead>.+?)\1(?<after>.*)$/su', $md, $m)) {
            return [trim($m['lead']), $m['after']];
        }

        return [null, $md];
    }

    /** Markdown emphasis out, dashes between numbers to one en dash, spaces collapsed. */
    private static function plain(string $md): string
    {
        // "~~8 km easy~~ → 14 km": what was crossed out and replaced is the new text
        $t = preg_replace('/~~[^~]*~~\s*(?:→|->)?\s*/u', '', $md) ?? $md;
        $t = preg_replace('/\*\*|__|`/u', '', $t) ?? $t;
        $t = preg_replace('/(?<![\p{L}\d])\*(?=\S)|(?<=\S)\*(?![\p{L}\d])/u', '', $t) ?? $t;
        $t = preg_replace('/(?<=\d)\s*[—–-]\s*(?=\d)/u', '–', $t) ?? $t;
        $t = str_replace("\u{00a0}", ' ', $t);

        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+(?=[\p{Lu}\d(*~🎯])/u', $text) ?: [$text];

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    private static function isGradeOnly(string $s): bool
    {
        return (bool) preg_match('/^'.self::NUM.'\s*%\s*\.?$/u', $s);
    }

    private static function cleanName(string $lead): string
    {
        $t = self::plain($lead);
        $t = preg_replace('/^'.self::NUM.'\s*%\s*[.,]\s*/u', '', $t) ?? $t;
        $t = rtrim($t, ' .:;,');

        return self::capital($t);
    }

    /** @param list<string> $parts */
    private static function join(array $parts): ?string
    {
        $t = trim(implode(' ', array_map('trim', $parts)));

        return $t === '' ? null : $t;
    }

    private static function sentence(string $t): string
    {
        $t = trim($t);
        if ($t === '') {
            return '';
        }
        $t = self::capital($t);

        return preg_match('/[.!?:)]$/u', $t) ? $t : $t.'.';
    }

    private static function capital(string $t): string
    {
        return $t === '' ? $t : mb_strtoupper(mb_substr($t, 0, 1)).mb_substr($t, 1);
    }

    /** "12", "2,5" or "2:30" minutes as seconds. */
    private static function seconds(string $min): int
    {
        if (str_contains($min, ':')) {
            [$m, $s] = array_map('intval', explode(':', $min, 2));

            return $m * 60 + $s;
        }

        return (int) round(self::float($min) * 60);
    }

    private static function minutes(int $s): string
    {
        return $s % 60 === 0 ? (string) intdiv($s, 60) : str_replace('.', ',', (string) round($s / 60, 1));
    }

    private static function float(string $v): float
    {
        return (float) str_replace(',', '.', $v);
    }
}
