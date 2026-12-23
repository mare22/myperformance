<?php

declare(strict_types=1);

use App\Domain\Training\Analytics\Energy;
use Tests\Unit\Analytics\Golden;

/*
| Golden tests for the energy goal: two weeks of synthetic activities (a hike whose elapsed
| time is capped at twice its moving time, calories not arrived yet, a zero moving time, a
| session the base already paid for, a deleted row, one outside the window) through
| expenditure/credited, and eight synthetic people through Mifflin-St Jeor, the base,
| macro targets and the daily target with and without training and food.
|
| The reference outputs hold sentences beside the numbers (basis, note, scale, caveats); the app
| returns keys instead, so those fields are compared by meaning: `scale` by mapping, a missing
| goal by its reason being set, caveats by count. Every number is compared. Tolerance: Golden.
*/

/**
 * @param  array<string, mixed>|null  $a
 * @return array<string, mixed>|null
 */
function withoutKeys(?array $a, string ...$keys): ?array
{
    if ($a === null) {
        return null;
    }
    foreach ($keys as $k) {
        unset($a[$k]);
    }

    return $a;
}

it('keeps the reference constants', function () {
    $c = Golden::load('energy')['constants'];
    expect(Energy::TRAILING_DAYS)->toBe($c['TRAILING_DAYS'])
        ->and(Energy::BMR_UNCERTAINTY)->toBe($c['BMR_UNCERTAINTY'])
        ->and(Energy::PROTEIN_G_PER_KG)->toBe($c['PROTEIN_G_PER_KG']);
    Golden::assertMatches($c['KCAL_PER_G'], Energy::KCAL_PER_G, 'kcal per gram');
});

it('nets training energy per day like the reference expenditure', function () {
    $f = Golden::load('energy');
    foreach ($f['expenditure'] as $case) {
        $actual = Energy::expenditure($f['rows'], $case['start'], $case['end'],
            $case['base_kcal_per_min'] === null ? null : (float) $case['base_kcal_per_min']);
        Golden::assertMatches($case['expected'], $actual, 'per min '.json_encode($case['base_kcal_per_min']));
    }
});

it('credits training to a day like the reference credited', function () {
    $f = Golden::load('energy');
    foreach ($f['credited'] as $case) {
        $spend = $f['expenditure'][($case['spend'] ?? null) === 'gross_only' ? 1 : 0]['expected'];
        $actual = Energy::credited($f['credited_days'], $spend, $case['mode'], (float) $case['pct']);
        foreach ($case['expected'] as $day => $want) {
            $got = $actual[$day];
            $scale = $want['scale'] === 'taj dan' ? 'day' : 'trailing_7_mean';
            expect($got['scale'])->toBe($scale);
            Golden::assertMatches(withoutKeys($want, 'scale', 'basis'), withoutKeys($got, 'scale', 'days_with_training'),
                "{$case['mode']} {$case['pct']} {$day}");
        }
        expect(array_keys($actual))->toBe(array_keys($case['expected']));
    }
});

it('computes age, Mifflin-St Jeor, the base day, macros and the daily target like the reference', function () {
    $f = Golden::load('energy');
    foreach ($f['goals'] as $g) {
        $p = $g['profile'];
        $settings = $p['nutrition'];
        $age = Energy::age($p['birth_date'] ?? null, $p['birth_year'] ?? null, $f['today']);
        expect($age)->toBe($g['age']);

        $bmr = Energy::bmr($p['weight_kg'] ?? null, $p['height_cm'] ?? null, $age, $p['sex'] ?? null);
        Golden::assertMatches(withoutKeys($g['bmr'], 'basis', 'note'), withoutKeys($bmr, 'missing'), "{$g['name']} bmr");
        expect($bmr['missing'] === [])->toBe($g['bmr']['kcal'] !== null);

        $base = Energy::baseEnergy($bmr, $settings);
        $wantBase = withoutKeys($g['base'], 'basis', 'note');
        $wantBase['bmr'] = withoutKeys($wantBase['bmr'], 'basis', 'note');
        $gotBase = $base;
        $gotBase['bmr'] = withoutKeys($gotBase['bmr'], 'missing');
        Golden::assertMatches($wantBase, $gotBase, "{$g['name']} base");

        foreach ($g['macros'] as $m) {
            $got = Energy::macroTargets($m['kcal'], $p['weight_kg'] ?? null, $settings);
            Golden::assertMatches(withoutKeys($m['expected'], 'basis', 'note'),
                withoutKeys($got, 'reason', 'per_kg', 'percent_of_goal'), "{$g['name']} macros {$m['kcal']}");
        }

        foreach ($g['targets'] as $i => $t) {
            $got = Energy::dailyTarget('2026-10-05', $base, $t['training'], $p['weight_kg'] ?? null, $settings,
                $t['totals'], $t['unparsed']);
            $want = $t['expected'];
            $what = "{$g['name']} target #{$i}";
            expect($got['date'])->toBe($want['date'])
                ->and($got['not_computable'] === null)->toBe($want['not_computable_reason'] === null)
                ->and(count($got['caveats']))->toBe(count($want['caveats']));
            Golden::assertMatches(
                [$want['kcal'], $want['source'], $want['adjustment_kcal'], $want['remaining'],
                    withoutKeys($want['macros'], 'basis', 'note')],
                [$got['kcal'], $got['source'], $got['adjustment_kcal'], $got['remaining'],
                    withoutKeys($got['macros'], 'reason', 'per_kg', 'percent_of_goal')],
                $what,
            );
            Golden::assertMatches(withoutKeys($want['training'], 'basis', 'note'), $got['training'], "{$what} training");
        }
    }
});

it('reads the netting rate and the credit mode from settings', function () {
    $base = ['kcal' => 2880];
    expect(Energy::baseKcalPerMinute($base, []))->toBe(2.0)
        ->and(Energy::baseKcalPerMinute($base, ['net_of_resting' => false]))->toBeNull()
        ->and(Energy::baseKcalPerMinute(['kcal' => null], []))->toBeNull()
        ->and(Energy::trainingCredit([]))->toBe(['mode' => 'same_day', 'pct' => 1.0])
        ->and(Energy::trainingCredit(['training_credit' => 'trailing_7', 'training_credit_pct' => '0,5']))
        ->toBe(['mode' => 'trailing_7', 'pct' => 0.5])
        ->and(Energy::trainingCredit(['training_credit_pct' => 0]))->toBe(['mode' => 'same_day', 'pct' => 0.0]);
});
