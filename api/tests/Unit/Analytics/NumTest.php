<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Num;
use Tests\Unit\Analytics\Golden;

/*
| The arithmetic the analytics lean on, against Python and NumPy directly: Python's correctly
| rounded round() and NumPy's multiply-rint-divide round (they differ on about one value in a
| thousand), Python 3.12's compensated sum() and NumPy's pairwise sum, np.average, np.std,
| np.interp and reading a typed number (to_float). These must match exactly, not within a tolerance.
*/

it('rounds like Python and like NumPy, each where the reference does', function () {
    foreach (Golden::load('num')['rounding'] as $c) {
        expect(Num::round((float) $c['x'], $c['n']))->toBe((float) $c['python'])
            ->and(Num::npRound((float) $c['x'], $c['n']))->toBe((float) $c['numpy']);
    }
    foreach (Golden::load('num')['round_int'] as $c) {
        expect(Num::roundInt((float) $c['x']))->toBe($c['expected']);
    }
});

it('sums like Python 3.12 and like NumPy, bit for bit', function () {
    foreach (Golden::load('num')['sums'] as $c) {
        $values = array_map('floatval', $c['values']);
        expect(Num::pySum($values))->toBe((float) $c['python_sum'])
            ->and(Num::npSum($values))->toBe((float) $c['numpy_sum']);
        if ($values !== []) {
            expect(Num::npStd($values))->toBe((float) $c['numpy_std']);
        }
    }
});

it('averages and interpolates like NumPy', function () {
    $f = Golden::load('num');
    expect(Num::npAverage($f['average']['values'], $f['average']['weights']))->toBe($f['average']['expected']);
    $i = $f['interp'];
    expect(Num::interp($i['x'], $i['xp'], $i['fp']))->toBe(array_map('floatval', $i['expected']));
    expect(fn () => Num::npAverage([1.0], [0.0]))->toThrow(DivisionByZeroError::class);
});

it('reads typed numbers like the reference to_float', function () {
    foreach (Golden::load('num')['to_float'] as $c) {
        $want = $c['expected'] === null ? null : (float) $c['expected'];
        expect(Num::toFloat($c['value']))->toBe($want, 'to_float('.json_encode($c['value']).')');
    }
});

it('reads Python truthiness for settings', function () {
    expect(Num::truthy(null))->toBeFalse()
        ->and(Num::truthy(0))->toBeFalse()
        ->and(Num::truthy(0.0))->toBeFalse()
        ->and(Num::truthy(''))->toBeFalse()
        ->and(Num::truthy([]))->toBeFalse()
        ->and(Num::truthy(false))->toBeFalse()
        ->and(Num::truthy('0'))->toBeTrue()
        ->and(Num::truthy(0.1))->toBeTrue()
        ->and(Num::truthy([0]))->toBeTrue();
});

it('takes a correctly rounded cosine, as glibc almost always gives', function () {
    $cases = Golden::load('num')['cos'];
    $sameAsGlibc = 0;
    foreach ($cases as $c) {
        $got = Num::cos((float) $c['x']);
        expect($got)->toBe((float) $c['correct'], 'cos('.$c['x'].')');
        $sameAsGlibc += $got === (float) $c['glibc'] ? 1 : 0;
    }
    expect($sameAsGlibc / count($cases))->toBeGreaterThan(0.995);
});
