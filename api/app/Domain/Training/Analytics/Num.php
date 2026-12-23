<?php

declare(strict_types=1);

namespace App\Domain\Training\Analytics;

/**
 * Arithmetic with the exact semantics of Python and NumPy: the reference figures the analytics are
 * tested against (tests/Fixtures/analytics) were computed there, and must come out the same.
 *
 * Three different roundings and two different sums are in play, and they are not
 * interchangeable: Python's round() is correctly rounded (ties to even on the exact binary
 * value), NumPy's round multiplies, rounds to even and divides back; Python 3.12's sum() is
 * Neumaier-compensated, NumPy's sum is pairwise. Each formula uses the one its reference uses.
 *
 * Arrays here are plain lists of floats; NAN stands for a missing sample.
 */
final class Num
{
    /** Python round(x, n) for n >= 0: correctly rounded, exact ties to even, sign of zero kept. */
    public static function round(float $x, int $digits = 0): float
    {
        if (! is_finite($x)) {
            return $x;
        }

        // %F goes through zend_dtoa mode 3, the same correctly rounded conversion
        // CPython's float.__round__ uses.
        return (float) sprintf('%.'.$digits.'F', $x);
    }

    /** Python round(x) with no digits: the nearest integer, exact ties to even. */
    public static function roundInt(float $x): int
    {
        return (int) sprintf('%.0F', $x);
    }

    /** NumPy's round of a float64: rint(x * 10^n) / 10^n. */
    public static function npRound(float $x, int $digits): float
    {
        $p = self::powerOfTen($digits);

        return self::rint($x * $p) / $p;
    }

    /** Round half to even, exactly (x - floor(x) is exact for every finite double). */
    public static function rint(float $x): float
    {
        if (! is_finite($x)) {
            return $x;
        }
        $f = floor($x);
        $d = $x - $f;
        if ($d > 0.5) {
            $r = $f + 1.0;
        } elseif ($d < 0.5) {
            $r = $f;
        } else {
            $r = fmod($f, 2.0) == 0.0 ? $f : $f + 1.0;
        }

        return $r == 0.0 && $x < 0 ? -0.0 : $r;
    }

    private static function powerOfTen(int $n): float
    {
        $table = [1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8];
        if ($n < 9) {
            return $table[$n];
        }
        $r = 1e9;
        while ($n-- > 9) {
            $r *= 10.0;
        }

        return $r;
    }

    /**
     * Python 3.12 sum() over floats: Neumaier compensated summation.
     *
     * @param  iterable<float|int>  $values
     */
    public static function pySum(iterable $values): float
    {
        $sum = 0.0;
        $c = 0.0;
        foreach ($values as $x) {
            $x = (float) $x;
            $t = $sum + $x;
            if (abs($sum) >= abs($x)) {
                $c += ($sum - $t) + $x;
            } else {
                $c += ($x - $t) + $sum;
            }
            $sum = $t;
        }
        if ($c != 0.0 && is_finite($c)) {
            $sum += $c;
        }

        return $sum;
    }

    /**
     * NumPy's float64 sum: pairwise summation (blocks of 128, eight accumulators).
     *
     * @param  list<float>  $values
     */
    public static function npSum(array $values): float
    {
        return 0.0 + self::pairwise($values, 0, count($values));
    }

    /** @param list<float> $a */
    private static function pairwise(array $a, int $lo, int $n): float
    {
        if ($n < 8) {
            $res = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $res += $a[$lo + $i];
            }

            return $res;
        }
        if ($n <= 128) {
            $r0 = $a[$lo];
            $r1 = $a[$lo + 1];
            $r2 = $a[$lo + 2];
            $r3 = $a[$lo + 3];
            $r4 = $a[$lo + 4];
            $r5 = $a[$lo + 5];
            $r6 = $a[$lo + 6];
            $r7 = $a[$lo + 7];
            $end = $n - ($n % 8);
            for ($i = 8; $i < $end; $i += 8) {
                $b = $lo + $i;
                $r0 += $a[$b];
                $r1 += $a[$b + 1];
                $r2 += $a[$b + 2];
                $r3 += $a[$b + 3];
                $r4 += $a[$b + 4];
                $r5 += $a[$b + 5];
                $r6 += $a[$b + 6];
                $r7 += $a[$b + 7];
            }
            $res = (($r0 + $r1) + ($r2 + $r3)) + (($r4 + $r5) + ($r6 + $r7));
            for ($i = $end; $i < $n; $i++) {
                $res += $a[$lo + $i];
            }

            return $res;
        }
        $n2 = intdiv($n, 2);
        $n2 -= $n2 % 8;

        return self::pairwise($a, $lo, $n2) + self::pairwise($a, $lo + $n2, $n - $n2);
    }

    /**
     * np.average(values, weights=weights): pairwise sum of products over the pairwise sum of weights.
     *
     * @param  list<float>  $values
     * @param  list<float>  $weights
     */
    public static function npAverage(array $values, array $weights): float
    {
        $scale = self::npSum($weights);
        if ($scale == 0.0) {
            throw new \DivisionByZeroError("Weights sum to zero, can't be normalized");
        }
        $products = [];
        foreach ($values as $i => $v) {
            $products[] = $v * $weights[$i];
        }

        return self::npSum($products) / $scale;
    }

    /**
     * np.std (population, ddof 0) the way NumPy computes it.
     *
     * @param  list<float>  $values
     */
    public static function npStd(array $values): float
    {
        $n = count($values);
        if ($n === 0) {
            return NAN;
        }
        $mean = self::npSum($values) / $n;
        $squares = [];
        foreach ($values as $v) {
            $x = $v - $mean;
            $squares[] = $x * $x;
        }

        return sqrt(self::npSum($squares) / $n);
    }

    /**
     * np.interp(x, xp, fp) with left = fp[0] and right = fp[-1]; xp ascending.
     *
     * @param  list<float>  $x
     * @param  list<float>  $xp
     * @param  list<float>  $fp
     * @return list<float>
     */
    public static function interp(array $x, array $xp, array $fp): array
    {
        $len = count($xp);
        $out = [];
        foreach ($x as $value) {
            if (is_nan($value)) {
                $out[] = $value;

                continue;
            }
            if ($value < $xp[0]) {
                $out[] = $fp[0];

                continue;
            }
            if ($value > $xp[$len - 1]) {
                $out[] = $fp[$len - 1];

                continue;
            }
            // the last j with xp[j] <= value
            $lo = 0;
            $hi = $len - 1;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi + 1, 2);
                if ($xp[$mid] <= $value) {
                    $lo = $mid;
                } else {
                    $hi = $mid - 1;
                }
            }
            $j = $lo;
            if ($j === $len - 1 || $xp[$j] == $value) {
                $out[] = $fp[$j];

                continue;
            }
            $slope = ($fp[$j + 1] - $fp[$j]) / ($xp[$j + 1] - $xp[$j]);
            $r = $slope * ($value - $xp[$j]) + $fp[$j];
            if (is_nan($r)) {
                $r = $slope * ($value - $xp[$j + 1]) + $fp[$j + 1];
                if (is_nan($r) && $fp[$j] == $fp[$j + 1]) {
                    $r = $fp[$j];
                }
            }
            $out[] = $r;
        }

        return $out;
    }

    /** Python's float floor division a // b (fmod-based, snapped to the nearest integer). */
    public static function floorDiv(float $a, float $b): float
    {
        $mod = fmod($a, $b);
        $div = ($a - $mod) / $b;
        if ($mod != 0.0) {
            if (($b < 0) !== ($mod < 0)) {
                $div -= 1.0;
            }
        }
        if ($div != 0.0) {
            $floor = floor($div);
            if ($div - $floor > 0.5) {
                $floor += 1.0;
            }

            return $floor;
        }

        return self::signBit($a / $b) ? -0.0 : 0.0;
    }

    private static function signBit(float $x): bool
    {
        return $x < 0 || ($x == 0.0 && fdiv(1.0, $x) < 0);
    }

    /** CPython's math.hypot(x, y): its own carefully rounded vector norm (Dekker products). */
    public static function hypot(float $x, float $y): float
    {
        $x = abs($x);
        $y = abs($y);
        if (is_infinite($x) || is_infinite($y)) {
            return INF;
        }
        if (is_nan($x) || is_nan($y)) {
            return NAN;
        }
        $max = max($x, $y);
        if ($max == 0.0) {
            return $max;
        }
        $e = self::frexpExponent($max);
        $scale = 2.0 ** (-$e);
        $csum = 1.0;
        $frac1 = 0.0;
        $frac2 = 0.0;
        foreach ([$x, $y] as $v) {
            $v *= $scale;
            [$ph, $pl] = self::dekkerMul($v, $v);
            [$sh, $sl] = self::fastSum($csum, $ph);
            $csum = $sh;
            $frac1 += $pl;
            $frac2 += $sl;
        }
        $h = sqrt($csum - 1.0 + ($frac1 + $frac2));
        [$ph, $pl] = self::dekkerMul(-$h, $h);
        [$sh, $sl] = self::fastSum($csum, $ph);
        $csum = $sh;
        $frac1 += $pl;
        $frac2 += $sl;
        $v = $csum - 1.0 + ($frac1 + $frac2);
        $h += $v / (2.0 * $h);

        return $h / $scale;
    }

    /** The exponent e of frexp(x) for a positive finite x: x = m * 2^e with 0.5 <= m < 1. */
    private static function frexpExponent(float $x): int
    {
        $e = (int) floor(log($x, 2)) + 1;
        while ($x * (2.0 ** (-$e)) >= 1.0) {
            $e++;
        }
        while ($x * (2.0 ** (-$e)) < 0.5) {
            $e--;
        }

        return $e;
    }

    /** @return array{float, float} */
    private static function split(float $x): array
    {
        $t = $x * 134217729.0;
        $hi = $t - ($t - $x);

        return [$hi, $x - $hi];
    }

    /** @return array{float, float} */
    private static function dekkerMul(float $x, float $y): array
    {
        [$xh, $xl] = self::split($x);
        [$yh, $yl] = self::split($y);
        $p = $xh * $yh;
        $q = $xh * $yl + $xl * $yh;
        $z = $p + $q;
        $zz = $p - $z + $q + $xl * $yl;

        return [$z, $zz];
    }

    /** @return array{float, float} */
    private static function fastSum(float $a, float $b): array
    {
        $x = $a + $b;
        $z = $x - $a;
        $y = ($a - ($x - $z)) + ($b - $z);

        return [$x, $y];
    }

    /**
     * Correctly rounded cosine (Taylor series in bcmath on the exact binary value of x, then one
     * rounding). glibc's cos, behind the reference figures, is correctly rounded in all but ~0.1 %
     * of inputs; musl's (Alpine, the PHP image) differs from it far more often (about one route in
     * ten), and one ulp in the projection scale is enough to move a Ramer-Douglas-Peucker tie. For
     * |x| <= 2 (a latitude in radians); larger arguments fall back to the native cos.
     */
    public static function cos(float $x): float
    {
        if (! is_finite($x) || abs($x) > 2.0) {
            return cos($x);
        }
        $scale = 80;
        $epsilon = '0.'.str_repeat('0', 69).'1';
        $d = sprintf('%.53F', $x);
        $x2 = bcmul($d, $d, $scale);
        $term = '1';
        $sum = '1';
        for ($k = 2; ; $k += 2) {
            // x^k / k!, always >= 0; the sign alternates.
            $term = bcdiv(bcmul($term, $x2, $scale), (string) ($k * ($k - 1)), $scale);
            if (bccomp($term, $epsilon, $scale) < 0) {
                break;
            }
            $sum = intdiv($k, 2) % 2 === 1 ? bcsub($sum, $term, $scale) : bcadd($sum, $term, $scale);
        }

        return (float) $sum;
    }

    /** math.radians: x times the constant pi/180 (PHP's deg2rad divides first, a different double). */
    public static function radians(float $degrees): float
    {
        return $degrees * (M_PI / 180.0);
    }

    /**
     * A number a person typed, comma or point, or null.
     * Booleans, NaN and the infinities are refused.
     */
    public static function toFloat(mixed $value): ?float
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $n = (float) $value;

            return is_finite($n) ? $n : null;
        }
        if (! is_string($value) && ! $value instanceof \Stringable) {
            return null;
        }
        $text = str_replace(',', '.', trim((string) $value));
        if ($text === '') {
            return null;
        }
        // Python float() syntax: digits may be grouped by single underscores.
        if (! preg_match('/^[+-]?((\d(_?\d)*)?\.?\d(_?\d)*|\d(_?\d)*\.)([eE][+-]?\d(_?\d)*)?$/', $text)) {
            return null;
        }
        $n = (float) str_replace('_', '', $text);

        return is_finite($n) ? $n : null;
    }

    /** Python truthiness of a scalar or list: None, False, 0, 0.0, '' and [] are not set; '0' is. */
    public static function truthy(mixed $value): bool
    {
        return ! ($value === null || $value === false || $value === 0 || $value === 0.0 || $value === ''
            || $value === []);
    }
}
