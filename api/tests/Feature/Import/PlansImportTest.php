<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportRunner;
use App\Models\Activity;
use App\Models\PlanSession;
use App\Models\Race;
use App\Models\Scopes\UserScope;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/*
| The training plan importer (what mp:demo-seed runs): training_plan/*.md through the plan fence
| grammar, against the synthetic snapshot in PlansFixtures/.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/mp-plans-import-'.bin2hex(random_bytes(6));
    $this->snapshot = $this->tmp.'/snapshot';
    File::copyDirectory(__DIR__.'/PlansFixtures', $this->snapshot);
    config([
        'import.raw_root' => $this->tmp.'/raw',
        'import.uploads_root' => $this->tmp.'/uploads',
    ]);
    $this->user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    $this->race = Race::factory()->for($this->user)->create(['slug' => 'synthetic-10k']);
    $this->activity = Activity::factory()->for($this->user)->create(['strava_id' => 7001]);
    Carbon::setTestNow('2026-03-05 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->tmp);
});

/** @return array<string, array<string, int>> table => kind => count */
function plansImport(User $user, array $only): array
{
    $import = app(ImportRunner::class);
    $result = $import->run($user, new ImportContext(test()->snapshot, config('import.raw_root')), $import->resolve($only));

    $counts = [];
    foreach ($result['reports'] as $report) {
        expect($report->error())->toBeNull();
        foreach ($report->counts() as $table => $kinds) {
            foreach ($kinds as $kind => $n) {
                $counts[$table][$kind] = ($counts[$table][$kind] ?? 0) + $n;
            }
        }
    }

    return $counts;
}

function plansWroteNothing(array $counts): void
{
    foreach ($counts as $table => $kinds) {
        expect($kinds['created'] + $kinds['updated'] + $kinds['deleted'])->toBe(0, "{$table} changed on a second run");
    }
}

it('imports training plans: weeks and sessions from the fences, prose verbatim', function () {
    $counts = plansImport($this->user, ['plans']);

    expect($counts['training_plans']['created'])->toBe(2)
        ->and($counts['plan_weeks']['created'])->toBe(3)
        ->and($counts['plan_sessions']['created'])->toBe(12);

    UserScope::actingAs($this->user, function () {
        $plans = TrainingPlan::query()->get()->keyBy('slug');
        $speed = $plans['2026-03-02_speed-block'];
        expect($speed->title)->toBe('Synthetic speed block')
            ->and($speed->status->value)->toBe('active')
            ->and($speed->start_date->format('Y-m-d'))->toBe('2026-03-02')
            ->and($speed->end_date->format('Y-m-d'))->toBe('2026-03-15')
            ->and($speed->race_id)->toBe($this->race->id)
            ->and($speed->plan_format)->toBe(2)
            ->and($speed->source_md)->toBe(file_get_contents(__DIR__.'/PlansFixtures/training_plan/2026-03-02_speed-block.md'))
            ->and(array_column($speed->sections, 'title'))->toBe(['Goal', 'Šta ovaj plan žrtvuje', 'Obuća'])
            ->and($speed->sections[2]['where'])->toBe('after')
            ->and($speed->parse_notes)->toHaveCount(4);

        [$one, $two] = $speed->weeks()->get()->all();
        expect($one->kind->value)->toBe('build')
            ->and($one->load_target_min)->toBe(200.0)
            ->and($one->heading)->toBe('NEDELJA 1 — 2.3 – 8.3 · ~40 km · **Uvod**')
            ->and($one->purpose)->toBe('Prva nedelja gradi naviku.')
            ->and($one->notes_md)->toContain('**Ako nešto pukne**')
            ->and($two->kind->value)->toBe('deload')
            ->and($two->purpose)->toBeNull();

        $sessions = $speed->sessions()->get()->keyBy(fn (PlanSession $s) => $s->local_date->format('Y-m-d').'/'.$s->seq);
        expect($sessions)->toHaveCount(10)
            ->and($sessions['2026-03-02/1']->is_rest)->toBeTrue()
            ->and($sessions['2026-03-02/1']->sport_type)->toBe('Rest')
            // a real zero and a dash are different facts
            ->and($sessions['2026-03-02/1']->load_planned)->toBe(0.0)
            ->and($sessions['2026-03-04/1']->load_planned)->toBeNull()
            ->and($sessions['2026-03-04/1']->strength)->toBe('A')
            ->and($sessions['2026-03-03/1']->title)->toBe('**Intervali 5 x 1 km.**')
            ->and($sessions['2026-03-03/1']->prescription_md)->toBe('**Intervali 5 x 1 km.** Oporavak 2 min.')
            ->and($sessions['2026-03-03/1']->start_time)->toBe('07:30:00')
            ->and($sessions['2026-03-03/1']->load_estimated)->toBeTrue()
            ->and($sessions['2026-03-03/1']->flex_days)->toBeNull()
            ->and($sessions['2026-03-03/1']->effectiveFlexDays())->toBe(0)
            ->and($sessions['2026-03-05/1']->is_ceiling)->toBeTrue()
            ->and($sessions['2026-03-05/1']->distance_min_m)->toBeNull()
            ->and($sessions['2026-03-05/1']->distance_max_m)->toBe(8000.0)
            ->and($sessions['2026-03-06/1']->flex_days)->toBe(1)
            ->and($sessions['2026-03-06/1']->strava_activity_id)->toBe(7001)
            ->and($sessions['2026-03-06/1']->activity_id)->toBe($this->activity->id)
            ->and($sessions['2026-03-08/1']->duration_max_s)->toBe(5400)
            ->and($sessions['2026-03-08/1']->skip_reason->value)->toBe('illness')
            ->and($sessions['2026-03-08/2']->labels)->toBe(['foo'])
            ->and($sessions['2026-03-10/1']->dose_text)->toBeNull();

        $base = $plans['2026-01-05_base-block'];
        expect($base->status->value)->toBe('archived')
            ->and($base->race_id)->toBeNull()
            ->and($base->parse_notes[0]['note'])->toBe('```plan fence is never closed')
            ->and($base->sessions()->where('sport_type', 'Hike')->sole()->end_date->format('Y-m-d'))->toBe('2026-01-07');
    });
});

it('changes nothing on a second run, and the archive rename updates the same plan', function () {
    plansImport($this->user, ['plans']);
    plansWroteNothing(plansImport($this->user, ['plans']));

    $id = TrainingPlan::forUser($this->user)->where('slug', '2026-03-02_speed-block')->value('id');
    rename($this->snapshot.'/training_plan/2026-03-02_speed-block.md', $this->snapshot.'/training_plan/2026-03-02_speed-block_archive.md');
    $counts = plansImport($this->user, ['plans']);

    expect($counts['training_plans'])->toMatchArray(['created' => 0, 'updated' => 1])
        ->and(TrainingPlan::forUser($this->user)->count())->toBe(2)
        ->and(TrainingPlan::forUser($this->user)->find($id)->status->value)->toBe('archived');
});

it('follows an edited plan file: a dash replaces a load, a removed row goes', function () {
    plansImport($this->user, ['plans']);
    $path = $this->snapshot.'/training_plan/2026-03-02_speed-block.md';
    $text = (string) file_get_contents($path);
    $text = str_replace('| 2026-03-03 | Run | 10km | ~60 |', '| 2026-03-03 | Run | 10km | - |', $text);
    $text = str_replace("| 2026-03-08 | Run | 3km | ~15 | foo | Drugi trening istog dana |\n", '', $text);
    file_put_contents($path, $text);

    $counts = plansImport($this->user, ['plans']);

    // the load, plus the two rows below the removed one, whose line numbers moved up
    expect($counts['plan_sessions'])->toMatchArray(['updated' => 3, 'deleted' => 1])
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-03-03')->sole()->load_planned)->toBeNull();
});

it('keeps plans to their owner', function () {
    plansImport($this->user, ['plans']);
    $other = User::factory()->create();

    UserScope::actingAs($other, function () use ($other) {
        expect(TrainingPlan::query()->count())->toBe(0)
            ->and(PlanSession::query()->count())->toBe(0)
            ->and($other->can('view', TrainingPlan::forUser($this->user)->first()))->toBeFalse();
    });
});
