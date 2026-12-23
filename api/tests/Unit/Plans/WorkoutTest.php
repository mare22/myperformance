<?php

declare(strict_types=1);

use App\Domain\Plans\Workout;

/*
| A session's prose read as a workout. Synthetic sentences in the
| shapes the plans are written in; every number in a step must come from the text, a cool-down
| without a length is the rest of the session (derived), and an unknown shape gives no steps.
*/

function wk(string $md, ?int $min = null, ?int $max = null): array
{
    return Workout::read($md, null, $min, $max);
}

/** @return list<string> "kind:minutes" per step, for compact assertions */
function shape(array $w): array
{
    return array_map(function (array $s) {
        $d = $s['duration_min_s'] === null ? '?' : ($s['duration_min_s'] === $s['duration_max_s']
            ? (string) ($s['duration_min_s'] / 60) : ($s['duration_min_s'] / 60).'-'.($s['duration_max_s'] / 60));

        return $s['kind'].':'.$d;
    }, $w['steps'] ?? []);
}

it('reads reps with recoveries, a warm-up and a cool-down that is the rest of the session', function () {
    $w = wk('**20 %. Tempo: 3 × 12 min na pulsu 160—170** (~4,9—5,1 km/h, **gornja granica 170**), između 3 min lagano. 10 min lagano pre, hlađenje na 5 %. Pre nogu.', 4200, 4200);

    expect($w['name'])->toBe('Tempo 3 × 12 min')
        ->and(shape($w))->toBe(['warmup:10', 'work:12', 'recovery:3', 'work:12', 'recovery:3', 'work:12', 'cooldown:18'])
        ->and($w['rest'])->toBe('Pre nogu.')
        ->and($w['grade_pct'])->toBe(20.0);
    $rep = $w['steps'][1];
    expect($rep)->toMatchArray(['label' => 'Tempo', 'rep' => 1, 'reps' => 3, 'hr_lo' => 160, 'hr_hi' => 170,
        'speed_lo_kmh' => 4.9, 'speed_hi_kmh' => 5.1, 'speed_approx' => true, 'grade_pct' => 20.0]);
    $cool = end($w['steps']);
    expect($cool['derived'])->toBeTrue()->and($cool['grade_pct'])->toBe(5.0)
        ->and($w['steps'][0]['derived'])->toBeFalse()->and($w['steps'][0]['hr_lo'])->toBeNull();
});

it('keeps a hint from the parenthesis as the first line of the rest', function () {
    $w = wk('**20 %. Prag: 2 × 20 min na pulsu 168—175** (~5,1—5,3 km/h; puls raste, pa brzinu pred kraj spuštaj), između 3 min lagano. 15 min lagano pre, hlađenje na 5 %. Napor kao uzbrdo.', 4500, 4500);

    expect($w['name'])->toBe('Prag 2 × 20 min')
        ->and(shape($w))->toBe(['warmup:15', 'work:20', 'recovery:3', 'work:20', 'cooldown:17'])
        ->and($w['rest'])->toBe('Puls raste, pa brzinu pred kraj spuštaj. Napor kao uzbrdo.');
});

it('reads one long steady part with its range, pulse, speed and a short speed note', function () {
    $w = wk('**20 %, dugo lagano 110—120 min**, puls 130—145 — oko 4,2 km/h, pred kraj i sporije. Ili u parku, uslovi u Dodatku.', 6600, 7200);

    expect($w['name'])->toBe('Dugo lagano')
        ->and(shape($w))->toBe(['work:110-120'])
        ->and($w['steps'][0])->toMatchArray(['hr_lo' => 130, 'hr_hi' => 145, 'speed_lo_kmh' => 4.2, 'speed_note' => 'pred kraj i sporije'])
        ->and($w['rest'])->toBe('Ili u parku, uslovi u Dodatku.');
});

it('takes the walk backwards out of the steady minutes', function () {
    $w = wk('**20 %, lagano 60 min**, puls 130—145. Na kraju **8—10 min unazad.**', 3600, 3600);

    expect($w['name'])->toBe('Lagano')
        ->and(shape($w))->toBe(['work:50-52', 'backward:8-10'])
        ->and($w['rest'])->toBeNull();
});

it('reads named parts: steady and progressive', function () {
    $steady = wk('**20 %. Steady:** 15 min lagano, **35 min na pulsu 145—152**, hlađenje na 5 %.', 3600, 3600);
    expect($steady['name'])->toBe('Steady')
        ->and(shape($steady))->toBe(['warmup:15', 'work:35', 'cooldown:10'])
        ->and($steady['steps'][1])->toMatchArray(['hr_lo' => 145, 'hr_hi' => 152]);

    $prog = wk('**20 %. Progresivno:** 20 min lagano, **40 min postepeno sa 145 na 155**, hlađenje na 5 %.', 4200, 4200);
    expect(shape($prog))->toBe(['warmup:20', 'work:40', 'cooldown:10'])
        ->and($prog['steps'][1]['progressive'])->toBeTrue();
});

it('gives a cool-down no length when the session has none, and reads "odmor 2:30"', function () {
    $w = wk('**VO2max: 4 × 4 min, odmor 2:30 laganog kasa.** Puls visoko pred kraj.');

    expect(shape($w))->toBe(['work:4', 'recovery:2.5', 'work:4', 'recovery:2.5', 'work:4', 'recovery:2.5', 'work:4'])
        ->and($w['rest'])->toBe('Puls visoko pred kraj.');

    $cool = wk('**Tempo: 2 × 10 min na pulsu 160—170**, između 2 min lagano, hlađenje.');
    expect(end($cool['steps']))->toMatchArray(['kind' => 'cooldown', 'duration_min_s' => null, 'derived' => true]);
});

it('names a workout whose parts are in kilometres but draws no steps', function () {
    $w = wk('**Prag: 3 × 12 min, odmor 2 min.** 2—3 km zagrevanje, 2 km hlađenje. Puls 170—176.');

    expect($w['name'])->toBe('Prag 3 × 12 min')->and($w['steps'])->toBeNull()
        ->and($w['rest'])->toContain('km zagrevanje');
});

it('names everything else from its bold lead or first sentence and keeps the rest as the note', function () {
    expect(wk('**Snaga — noge, lakše.** Oko 70 % uobičajenih težina.'))
        ->toMatchArray(['name' => 'Snaga — noge, lakše', 'rest' => 'Oko 70 % uobičajenih težina.', 'steps' => null]);
    expect(wk('**Snaga — mrtvo dizanje, lakše**, ili preskoči ako je prag bio težak.'))
        ->toMatchArray(['name' => 'Snaga — mrtvo dizanje, lakše', 'rest' => 'Ili preskoči ako je prag bio težak.']);
    expect(wk('Odmor ili šetnja. **Uveče vežbe za kuk.**'))
        ->toMatchArray(['name' => 'Odmor ili šetnja', 'rest' => 'Uveče vežbe za kuk.']);
    expect(wk('🎯 **TEST NA PULSU 145.** Isti protokol kao prošli put.'))
        ->toMatchArray(['name' => 'TEST NA PULSU 145', 'rest' => 'Isti protokol kao prošli put.']);
    expect(wk('~~8 km easy~~ → 14 km, 4×1 km uzbrdo'))->toMatchArray(['name' => '14 km, 4×1 km uzbrdo', 'steps' => null]);
    expect(Workout::read(null, '8 km lagano.'))->toMatchArray(['name' => '8 km lagano', 'rest' => null]);
    expect(Workout::read(null, null))->toMatchArray(['name' => null, 'steps' => null]);
});

it('does not invent steps from a part it cannot read', function () {
    $w = wk('**Steady:** 15 min lagano, 20 min po osećaju, hlađenje.', 3000, 3000);

    expect($w['steps'])->toBeNull()->and($w['name'])->toBe('Steady');
});
