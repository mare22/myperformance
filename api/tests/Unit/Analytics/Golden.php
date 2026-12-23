<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Domain\Training\Analytics\HrZone;
use App\Domain\Training\Analytics\PaceZone;
use App\Domain\Training\Analytics\TrainingProfile;
use PHPUnit\Framework\Assert;

/**
 * Golden fixtures for the analytics (tests/Fixtures/analytics: `name.json`, or `name.json.gz` when
 * large): synthetic inputs and the outputs the reference Python implementation gave for them.
 *
 * Tolerance: a number matches when |actual - expected| <= max(1e-9, 1e-9 * |expected|).
 * Almost every reference output is rounded (to 0-4 decimals), so in practice that means the
 * rounded figures are equal; the slack covers only the last-bit differences between NumPy's
 * SIMD pow/exp and libm, which can move an unrounded intermediate by about 1e-16.
 * Strings, booleans, nulls, list lengths and map keys must match exactly.
 */
final class Golden
{
    public const REL = 1e-9;

    public const ABS = 1e-9;

    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** @return array<string, mixed> */
    public static function load(string $name): array
    {
        if (! isset(self::$cache[$name])) {
            $path = __DIR__."/../../Fixtures/analytics/{$name}.json";
            $text = is_file($path) ? file_get_contents($path) : gzdecode((string) file_get_contents($path.'.gz'));
            self::$cache[$name] = json_decode((string) $text, true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$cache[$name];
    }

    /** Assert that `$actual` matches the reference `$expected` (see the class comment). */
    public static function assertMatches(mixed $expected, mixed $actual, string $what = '', float $rel = self::REL, float $abs = self::ABS): void
    {
        $diffs = [];
        self::diff($expected, $actual, '$', $diffs, $rel, $abs);
        Assert::assertSame([], $diffs, ($what !== '' ? "{$what}: " : '').'differs from the reference output');
    }

    /**
     * @param  list<string>  $diffs
     */
    public static function diff(mixed $expected, mixed $actual, string $path, array &$diffs, float $rel = self::REL, float $abs = self::ABS): void
    {
        if (count($diffs) >= 25) {
            return;
        }
        if ($expected === 'inf' || $expected === '-inf') {
            $want = $expected === 'inf' ? INF : -INF;
            if ($actual !== $want) {
                $diffs[] = "{$path}: expected {$expected}, got ".self::show($actual);
            }

            return;
        }
        if ($expected === null) {
            if (! ($actual === null || (is_float($actual) && is_nan($actual)))) {
                $diffs[] = "{$path}: expected null, got ".self::show($actual);
            }

            return;
        }
        if (is_bool($expected) || is_string($expected)) {
            if ($actual !== $expected) {
                $diffs[] = "{$path}: expected ".self::show($expected).', got '.self::show($actual);
            }

            return;
        }
        if (is_int($expected) || is_float($expected)) {
            if (! (is_int($actual) || is_float($actual))) {
                $diffs[] = "{$path}: expected {$expected}, got ".self::show($actual);

                return;
            }
            $tolerance = max($abs, $rel * abs((float) $expected));
            if (! (abs((float) $actual - (float) $expected) <= $tolerance)) {
                $diffs[] = "{$path}: expected ".self::show($expected).', got '.self::show($actual);
            }

            return;
        }
        if (is_array($expected)) {
            if (! is_array($actual)) {
                $diffs[] = "{$path}: expected an array, got ".self::show($actual);

                return;
            }
            $ek = array_map('strval', array_keys($expected));
            $ak = array_map('strval', array_keys($actual));
            if (array_is_list($expected) && array_is_list($actual)) {
                if (count($expected) !== count($actual)) {
                    $diffs[] = "{$path}: expected ".count($expected).' items, got '.count($actual);

                    return;
                }
            } else {
                $missing = array_diff($ek, $ak);
                $extra = array_diff($ak, $ek);
                if ($missing !== [] || $extra !== []) {
                    $diffs[] = "{$path}: keys differ, missing [".implode(', ', $missing).'], extra ['.implode(', ', $extra).']';

                    return;
                }
            }
            $actualByKey = array_combine($ak, array_values($actual));
            foreach ($expected as $k => $v) {
                self::diff($v, $actualByKey[(string) $k], "{$path}.{$k}", $diffs, $rel, $abs);
            }

            return;
        }
        $diffs[] = "{$path}: unsupported expected type ".get_debug_type($expected);
    }

    private static function show(mixed $v): string
    {
        if (is_float($v)) {
            return is_nan($v) ? 'NAN' : var_export($v, true);
        }
        if (is_array($v)) {
            return 'array('.count($v).')';
        }

        return var_export($v, true);
    }

    /**
     * JSON nulls into NAN, for float channels and grade lists.
     *
     * @param  list<float|int|null>  $values
     * @return list<float>
     */
    public static function nanList(array $values): array
    {
        return array_map(static fn ($v) => $v === null ? NAN : (float) $v, $values);
    }

    /**
     * A TrainingProfile from the fixtures' profile shape: {sex, hr: {max, resting, threshold,
     * zones: [{name, min, max}]}, pace: {threshold_s_per_km, use_gap, zones: [{name,
     * fast_s_per_km, slow_s_per_km}]}}. The top HR zone's missing max is open (INF).
     *
     * @param  array<string, mixed>  $raw
     */
    public static function profile(array $raw): TrainingProfile
    {
        $hr = $raw['hr'] ?? [];
        $pace = $raw['pace'] ?? [];
        $number = static fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null;
        $hrZones = [];
        foreach ($hr['zones'] ?? [] as $k => $z) {
            $max = $number($z['max'] ?? null);
            $hrZones[] = new HrZone(index: $k + 1, name: $z['name'] ?? 'Z'.($k + 1), lo: (float) ($z['min'] ?? 0), hi: $max ?: INF);
        }
        $paceZones = [];
        foreach ($pace['zones'] ?? [] as $k => $z) {
            $paceZones[] = new PaceZone(index: $k + 1, name: $z['name'] ?? 'P'.($k + 1),
                fastSPerKm: (float) ($z['fast_s_per_km'] ?? 0), slowSPerKm: (float) ($z['slow_s_per_km'] ?? 99999));
        }

        return new TrainingProfile(
            hrMax: $number($hr['max'] ?? null),
            hrRest: $number($hr['resting'] ?? null),
            hrThreshold: $number($hr['threshold'] ?? null),
            sex: ($raw['sex'] ?? '') === '' ? null : (string) $raw['sex'],
            thresholdPaceSPerKm: $number($pace['threshold_s_per_km'] ?? null),
            useGap: (bool) ($pace['use_gap'] ?? true),
            hrZones: $hrZones,
            paceZones: $paceZones,
        );
    }
}
