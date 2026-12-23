<?php

use App\Domain\Plans\PlanFile\TrainingPlanFile;

/*
| The plan file's grammar. Pure code: the synthetic files in PlansFixtures/ and a few inline
| cases, each with the parse it must give.
*/

function plansFixture(string $relative): string
{
    return (string) file_get_contents(__DIR__.'/PlansFixtures/'.$relative);
}

it('reads doses: a fixed distance, a band, a ceiling with no floor, a duration, a dash', function () {
    expect(TrainingPlanFile::parseDose('13km')[0])->toMatchArray(['distance_min_m' => 13000.0, 'distance_max_m' => 13000.0, 'is_ceiling' => false])
        ->and(TrainingPlanFile::parseDose('6-8km')[0])->toMatchArray(['distance_min_m' => 6000.0, 'distance_max_m' => 8000.0])
        ->and(TrainingPlanFile::parseDose('<=8km')[0])->toMatchArray(['distance_min_m' => null, 'distance_max_m' => 8000.0, 'is_ceiling' => true])
        ->and(TrainingPlanFile::parseDose('≤ 45 min')[0])->toMatchArray(['duration_min_s' => null, 'duration_max_s' => 2700.0, 'is_ceiling' => true])
        ->and(TrainingPlanFile::parseDose('1.5h')[0])->toMatchArray(['duration_min_s' => 5400.0, 'dose_text' => '1.5h'])
        ->and(TrainingPlanFile::parseDose('-')[0]['dose_text'])->toBeNull()
        ->and(TrainingPlanFile::parseDose('far')[1])->toBe("dose 'far' is not a number with km/m/min/h");
});

it('reads a load: a dash is not a zero, a tilde is an estimate', function () {
    expect(TrainingPlanFile::parseLoad('-'))->toBe([null, false, null])
        ->and(TrainingPlanFile::parseLoad('0'))->toBe([0.0, false, null])
        ->and(TrainingPlanFile::parseLoad('~90'))->toBe([90.0, true, null])
        ->and(TrainingPlanFile::parseLoad('x')[2])->toBe("load 'x' is not a number (use `90`, `~90` or `-`)");
});

it('reads tags and reports the unknown ones', function () {
    [$tags, $problems] = TrainingPlanFile::parseTags('key, flex:3, start:6:45, strength:b, strava:123, skip:weather, ceiling, nope, flex:x');

    expect($tags)->toMatchArray([
        'is_key' => true, 'is_ceiling' => true, 'flex_days' => 3, 'start_time' => '6:45', 'strength' => 'B',
        'explicit_activity_id' => 123, 'skip_reason' => 'weather',
    ])->and($problems)->toBe(["unknown tag 'nope'", 'flex:x is not a whole number of days'])
        ->and(TrainingPlanFile::parseTags('skip:bored')[1])->toBe(['skip:bored is not one of choice, illness, injury, other, travel, weather, work']);
});

it('splits a prescription into its first sentence and the rest, as the grammar does', function () {
    expect(TrainingPlanFile::sessionTitle('**Intervali 5 x 1 km.** Oporavak 2 min.'))->toBe(['**Intervali 5 x 1 km.**', 'Oporavak 2 min.'])
        ->and(TrainingPlanFile::sessionTitle('3 km zag. + 6 x 2 min brzo. Posle lagano.'))->toBe(['3 km zag. + 6 x 2 min brzo.', 'Posle lagano.'])
        ->and(TrainingPlanFile::sessionTitle('Lagano 3.5 km pa 4.5 km. Opušteno.'))->toBe(['Lagano 3.5 km pa 4.5 km.', 'Opušteno.'])
        ->and(TrainingPlanFile::sessionTitle('Jedna rečenica bez tačke'))->toBe(['Jedna rečenica bez tačke', ''])
        ->and(TrainingPlanFile::sessionTitle(''))->toBe(['', '']);
});

it('parses a plan file: weeks, sessions, purpose lines, prose and notes', function () {
    $parsed = TrainingPlanFile::parse(plansFixture('training_plan/2026-03-02_speed-block.md'), '2026-03-02_speed-block', 'speed.md');

    expect($parsed['meta'])->toMatchArray(['plan' => 'Synthetic speed block', 'goal_race' => 'synthetic-10k', 'plan_format' => '2'])
        ->and($parsed['weeks'])->toHaveCount(2)
        ->and($parsed['sessions'])->toHaveCount(10)
        ->and(array_column($parsed['parse_notes'], 'note'))->toBe([
            "unknown tag 'foo'",
            "dose 'abc' is not a number with km/m/min/h",
            "load 'x' is not a number (use `90`, `~90` or `-`)",
            'row has 2 columns, the grammar has 6',
        ])
        ->and(array_map(fn ($s) => [$s['title'], $s['level'], $s['where']], $parsed['sections']))->toBe([
            ['Goal', 2, 'before'], ['Šta ovaj plan žrtvuje', 2, 'before'], ['Obuća', 2, 'after'],
        ]);

    [$one, $two] = $parsed['weeks'];
    expect($one)->toMatchArray(['week_index' => 1, 'kind' => 'build', 'load_target_min' => 200.0, 'load_target_max' => 260.0,
        'heading' => 'NEDELJA 1 — 2.3 – 8.3 · ~40 km · **Uvod**', 'title' => '**Uvod**', 'lede' => 'Prva nedelja gradi naviku.',
        'planned_load' => 265.0, 'planned_load_partial' => true])
        ->and($one['prose'])->toContain('**Ako nešto pukne**')->not->toContain('```')->not->toEndWith('---')
        ->and($two)->toMatchArray(['week_index' => 2, 'kind' => 'deload', 'title' => 'Lakša', 'lede' => null]);

    $byId = array_column($parsed['sessions'], null, 'id');
    expect($byId['2026-03-02_speed-block:2026-03-03:1'])->toMatchArray(['is_key' => true, 'flex_days' => 0, 'flex_days_written' => null, 'start_time' => '7:30'])
        ->and($byId['2026-03-02_speed-block:2026-03-02:1'])->toMatchArray(['is_rest' => true, 'sport_type' => 'Rest', 'load_planned' => 0.0])
        ->and($byId['2026-03-02_speed-block:2026-03-04:1'])->toMatchArray(['load_planned' => null, 'strength' => 'A'])
        ->and($byId['2026-03-02_speed-block:2026-03-08:2'])->toMatchArray(['seq' => 2, 'labels' => ['foo']]);
});

it('parses a file with an unclosed fence and a session spanning days', function () {
    $parsed = TrainingPlanFile::parse(plansFixture('training_plan/2026-01-05_base-block_archive.md'), 'base', 'base.md');

    expect($parsed['weeks'])->toHaveCount(1)
        ->and($parsed['weeks'][0]['week_index'])->toBe(1)
        ->and($parsed['sessions'][1])->toMatchArray(['date' => '2026-01-06', 'date_end' => '2026-01-07', 'sport_type' => 'Hike'])
        ->and($parsed['parse_notes'])->toBe([['file' => 'base.md', 'line' => 23, 'note' => '```plan fence is never closed']])
        ->and($parsed['meta']['goal_race'])->toBeNull()
        ->and(TrainingPlanFile::isArchived('2026-01-05_base-block_archive'))->toBeTrue()
        ->and(TrainingPlanFile::slugOf('2026-01-05_base-block_archive'))->toBe('2026-01-05_base-block');
});
