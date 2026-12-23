<?php

use App\Domain\Import\ImportReport;
use App\Domain\Import\Plans\PlanFileRows;
use App\Domain\Plans\PlanFile\PlanNotes;
use App\Domain\Plans\PlanFile\TrainingPlanFile;
use App\Domain\Plans\Writes\PlanImport;
use App\Models\Activity;
use App\Models\Enums\PlanStatus;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Race;
use App\Models\Scopes\UserScope;
use App\Models\TrainingPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Bringing in a training plan as text: POST /api/v1/plan/import (a check with dry_run, then a
| save) and GET /api/v1/plan/template. Today is Wednesday 2026-06-17 in Belgrade; every plan here
| is synthetic. The check writes nothing, a plan with errors is refused with their lines, the
| same plan again is updated in place, and nothing reaches another account.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

/** A two-week synthetic plan around today; $replace edits its text. */
function planText(array $replace = []): string
{
    $text = <<<'MD'
        ---
        plan: Sintetički blok
        start: 2026-06-15
        end: 2026-06-28
        goal_race: null
        ---

        # Sintetički blok

        ## Cilj

        Synthetic goal: run steadily.

        # NEDELJE

        ## Prva nedelja

        > Uvod u blok. Ostatak citata.

        ```plan week=1 dates=2026-06-15..2026-06-21 kind=build load_target=200-260
        | Datum | Sport | Doza | Load | Oznake | Trening |
        |---|---|---|---|---|---|
        | 2026-06-15 | Rest | - | 0 | - | Odmor. |
        | 2026-06-16 | Run | 10km | ~60 | key | Intervali 5 x 1 km. Oporavak 2 min. |
        | 2026-06-17 | WeightTraining | - | - | strength:a | Snaga A. |
        | 2026-06-18 | Run | <=8km | ~35 | ceiling | Lagano. |
        | 2026-06-20 | Run | 90min | ~110 | key | Dugo. |
        ```

        Beleška uz prvu nedelju.

        ## Druga nedelja

        ```plan week=2 dates=2026-06-22..2026-06-28 kind=deload
        | Datum | Sport | Doza | Load | Oznake | Trening |
        |---|---|---|---|---|---|
        | 2026-06-23 | Run | 8km | ~45 | - | Lagano. |
        | 2026-06-25 | Run | 6-8km | 40 | flex:1 | Lagano sa ubrzanjima. |
        ```
        MD;

    return str_replace(array_keys($replace), array_values($replace), $text);
}

/** What the tables hold for one user, read past the scope. */
function planRows(User $user): array
{
    return [
        TrainingPlan::forUser($user)->count(),
        PlanWeek::forUser($user)->count(),
        PlanSession::forUser($user)->count(),
    ];
}

function importPlan(string $text, bool $dryRun = false): TestResponse
{
    return test()->postJson('/api/v1/plan/import', ['source_md' => $text, 'dry_run' => $dryRun]);
}

// ---------------------------------------------------------------- the template

it('serves the shipped template, which the test fixture copies byte for byte', function () {
    $shipped = file_get_contents(resource_path('plans/template.md'));

    $this->actingAs($this->user)->getJson('/api/v1/plan/template')->assertOk()
        ->assertExactJson(['text' => $shipped, 'limits' => PlanImport::limits()]);
    expect(file_get_contents(base_path('tests/Feature/Import/PlansFixtures/training_plan/TEMPLATE.md')))->toBe($shipped);
});

it('ships a template that is itself a plan without a single note', function () {
    $shipped = PlanImport::template();
    expect(TrainingPlanFile::parse($shipped, 'template')['parse_notes'])->toBe([]);

    $check = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => $shipped, 'dry_run' => true])->assertOk()->json();
    expect($check['refused'])->toBeNull()
        ->and($check['notes'])->toBe([])
        ->and($check['plan'])->toMatchArray(['title' => 'Spring 10K block', 'start_date' => '2027-03-01', 'end_date' => '2027-03-14',
            'status' => 'upcoming', 'weeks' => 2, 'sessions' => 10, 'rest_days' => 4]);
});

// ---------------------------------------------------------------- who may

it('refuses a guest on both routes', function () {
    $this->getJson('/api/v1/plan/template')->assertUnauthorized();
    $this->postJson('/api/v1/plan/import', ['source_md' => planText()])->assertUnauthorized();
    expect(TrainingPlan::acrossUsers()->count())->toBe(0);
});

it('counts the import on a rate limit of its own', function () {
    $route = app('router')->getRoutes()->getByName('api.v1.plan.import.store');
    expect($route->gatherMiddleware())->toContain('throttle:30,1,plan-import');
});

// ---------------------------------------------------------------- the check

it('checks a plan without writing anything at all', function () {
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    $check = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => planText(), 'dry_run' => true])->assertOk()->json();

    expect($writes)->toBe([])
        ->and(planRows($this->user))->toBe([0, 0, 0])
        ->and($check)->toMatchArray(['dry_run' => true, 'saved' => false, 'refused' => null, 'replaces' => null, 'overlaps' => [], 'written' => null])
        ->and($check['plan'])->toMatchArray(['id' => null, 'slug' => '2026-06-15_sinteticki-blok', 'title' => 'Sintetički blok',
            'start_date' => '2026-06-15', 'end_date' => '2026-06-28', 'status' => 'active', 'weeks' => 2, 'sessions' => 6, 'rest_days' => 1, 'goal_race' => null])
        ->and($check['shown'])->toBe(['id' => null, 'title' => 'Sintetički blok', 'this' => true])
        ->and($check['counts'])->toBe(['errors' => 0, 'warnings' => 0]);
});

it('leaves a plan on file untouched by a check of its new version', function () {
    $this->actingAs($this->user);
    importPlan(planText())->assertCreated();
    $before = TrainingPlan::forUser($this->user)->sole();
    $this->travel(5)->minutes();

    $check = importPlan(planText(['| 2026-06-23 | Run | 8km |' => '| 2026-06-23 | Run | 12km |']), true)->assertOk()->json();

    $after = TrainingPlan::forUser($this->user)->sole();
    expect($check['replaces'])->toMatchArray(['id' => $before->id, 'sessions' => 6, 'hand_edited' => 0, 'same_text' => false])
        ->and($after->updated_at->equalTo($before->updated_at))->toBeTrue()
        ->and($after->source_md)->toBe($before->source_md)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-23')->sole()->distance_max_m)->toBe(8000.0);
});

// ---------------------------------------------------------------- the save

it('saves a plan as the importer would: weeks, sessions, prose and the text itself', function () {
    $text = planText();
    $saved = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => "\u{FEFF}".str_replace("\n", "\r\n", $text)."\r\n\r\n"])
        ->assertCreated()->json();

    expect($saved)->toMatchArray(['dry_run' => false, 'saved' => true, 'refused' => null, 'notes' => []])
        ->and($saved['written'])->toBe([
            'training_plans' => ['created' => 1, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0],
            'plan_weeks' => ['created' => 2, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0],
            'plan_sessions' => ['created' => 7, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0],
        ]);

    $plan = TrainingPlan::forUser($this->user)->sole();
    expect($saved['plan']['id'])->toBe($plan->id)
        ->and($saved['shown'])->toBe(['id' => $plan->id, 'title' => 'Sintetički blok', 'this' => true])
        ->and($plan->user_id)->toBe($this->user->id)
        ->and($plan->slug)->toBe('2026-06-15_sinteticki-blok')
        ->and($plan->status->value)->toBe('active')
        // the text as typed: the byte order mark, the carriage returns and the outer blank lines apart
        ->and($plan->source_md)->toBe($text)
        ->and($plan->parse_notes)->toBeNull()
        ->and(array_column($plan->sections, 'title'))->toBe(['Cilj']);

    [$one, $two] = PlanWeek::forUser($this->user)->orderBy('week_index')->get()->all();
    expect($one->kind->value)->toBe('build')
        ->and($one->load_target_min)->toBe(200.0)
        ->and($one->purpose)->toBe('Uvod u blok.')
        ->and($one->notes_md)->toContain('Beleška uz prvu nedelju.')
        ->and($two->start_date->format('Y-m-d'))->toBe('2026-06-22');

    $s = PlanSession::forUser($this->user)->get()->keyBy(fn (PlanSession $s) => $s->local_date->format('Y-m-d'));
    expect($s)->toHaveCount(7)
        ->and($s['2026-06-15']->is_rest)->toBeTrue()
        // a real zero and a dash are different facts
        ->and($s['2026-06-15']->load_planned)->toBe(0.0)
        ->and($s['2026-06-17']->load_planned)->toBeNull()
        ->and($s['2026-06-17']->strength)->toBe('A')
        ->and($s['2026-06-16']->title)->toBe('Intervali 5 x 1 km.')
        ->and($s['2026-06-16']->is_key)->toBeTrue()
        ->and($s['2026-06-18']->is_ceiling)->toBeTrue()
        ->and($s['2026-06-18']->distance_min_m)->toBeNull()
        ->and($s['2026-06-20']->duration_max_s)->toBe(5400)
        ->and($s['2026-06-25']->flex_days)->toBe(1)
        ->and($s->every(fn (PlanSession $row) => $row->user_id === $this->user->id))->toBeTrue();

    // the readers see it: the Plan screen's payload opens on the week holding today
    $payload = $this->getJson('/api/v1/plan')->assertOk()->json();
    expect($payload['plan']['id'])->toBe($plan->id)
        ->and($payload['plan']['source'])->toBe('file')
        ->and($payload['selected_week'])->toBe(1)
        ->and($payload['week']['sessions'])->toHaveCount(5);
});

it('updates the same plan in place when its text comes in again, never a second plan', function () {
    $this->actingAs($this->user);
    $first = importPlan(planText())->assertCreated()->json();
    // a session moved by hand: the new text puts it back and the answer says so beforehand
    $moved = PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->sole();
    $this->patchJson("/api/v1/plan/sessions/{$moved->id}", ['date' => '2026-06-19', 'version' => 1])->assertOk();

    $edited = planText([
        '| 2026-06-23 | Run | 8km | ~45 |' => '| 2026-06-23 | Run | 12km | - |',
        "| 2026-06-25 | Run | 6-8km | 40 | flex:1 | Lagano sa ubrzanjima. |\n" => '',
    ]);
    expect(importPlan($edited, true)->assertOk()->json('replaces'))->toMatchArray(['id' => $first['plan']['id'], 'hand_edited' => 1]);
    $second = importPlan($edited)->assertOk()->json();

    expect($second['plan']['id'])->toBe($first['plan']['id'])
        ->and($second['replaces']['id'])->toBe($first['plan']['id'])
        ->and($second['written']['training_plans'])->toMatchArray(['created' => 0, 'updated' => 1])
        ->and(planRows($this->user))->toBe([1, 2, 6])
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-23')->sole()->load_planned)->toBeNull()
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-25')->count())->toBe(0)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->count())->toBe(1)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-19')->count())->toBe(0);

    // the very same text once more changes nothing
    $third = importPlan($edited)->assertOk()->json();
    expect($third['replaces']['same_text'])->toBeTrue()
        ->and($third['written']['training_plans'])->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => 1])
        ->and($third['written']['plan_sessions'])->toMatchArray(['created' => 0, 'updated' => 0, 'deleted' => 0]);
});

it('takes a plan first read from a file as the same plan when its title and start match', function () {
    $fromFile = UserScope::actingAs($this->user, function () {
        $rows = new PlanFileRows($this->user);

        return $rows->write($rows->read(planText(), '2026-06-15_blok_archive', 'blok.md'), new ImportReport('test'));
    });
    expect($fromFile->slug)->toBe('2026-06-15_blok')->and($fromFile->status->value)->toBe('archived');

    $saved = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => planText()])->assertOk()->json();

    expect($saved['plan']['id'])->toBe($fromFile->id)
        // the plan keeps the name its file gave it; without the file name nothing archives it
        ->and($saved['plan']['slug'])->toBe('2026-06-15_blok')
        ->and($saved['plan']['status'])->toBe('active')
        ->and(planRows($this->user))->toBe([1, 2, 7]);
});

it('makes a second plan of another title, names the overlap and says which one the screens show', function () {
    $this->actingAs($this->user);
    $first = importPlan(planText())->assertCreated()->json();

    $other = planText(['Sintetički blok' => 'Drugi blok', 'start: 2026-06-15' => 'start: 2026-06-16']);
    $check = importPlan($other, true)->assertOk()->json();
    expect($check['replaces'])->toBeNull()
        ->and($check['overlaps'])->toBe([['id' => $first['plan']['id'], 'title' => 'Sintetički blok', 'status' => 'active',
            'start_date' => '2026-06-15', 'end_date' => '2026-06-28']])
        // the readers' own rule: of two active plans covering today, the one that started later
        ->and($check['shown'])->toBe(['id' => null, 'title' => 'Drugi blok', 'this' => true])
        ->and(array_column($check['notes'], 'code'))->toBe(['weeks_outside_plan']);

    $second = importPlan($other)->assertCreated()->json();
    expect(planRows($this->user))->toBe([2, 4, 14])
        ->and($this->getJson('/api/v1/plan')->json('plan.id'))->toBe($second['plan']['id'])
        ->and($second['shown']['id'])->toBe($second['plan']['id']);

    // an older plan brought in beside it does not take the screens over, and the answer says so
    $older = planText(['Sintetički blok' => 'Stari blok', 'start: 2026-06-15' => 'start: 2026-06-01']);
    expect(importPlan($older, true)->json('shown'))->toBe(['id' => $second['plan']['id'], 'title' => 'Drugi blok', 'this' => false]);
});

it('writes nothing when the save fails half way', function () {
    Event::listen('eloquent.creating: '.PlanSession::class, function (PlanSession $s) {
        if ($s->local_date->format('Y-m-d') === '2026-06-23') {
            throw new RuntimeException('synthetic failure in the second week');
        }
    });

    $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => planText()])->assertStatus(500);

    expect(planRows($this->user))->toBe([0, 0, 0]);
});

// ---------------------------------------------------------------- errors and warnings

it('refuses a plan with errors, naming each with its line, and writes nothing', function () {
    $broken = planText([
        '| 2026-06-16 | Run | 10km | ~60 | key | Intervali 5 x 1 km. Oporavak 2 min. |' => '| 16.6.2026 | Run | 10km | ~60 | key | Intervali. |',
        '| 2026-06-17 | WeightTraining | - | - | strength:a | Snaga A. |' => '| 2026-06-17 | WeightTraining |',
        'dates=2026-06-22..2026-06-28' => 'dates=2026-06-28..2026-06-22',
    ]);
    $this->actingAs($this->user);

    $check = importPlan($broken, true)->assertOk()->json();
    expect($check['refused'])->toBe('errors')
        ->and($check['counts'])->toBe(['errors' => 3, 'warnings' => 0])
        ->and(array_map(fn ($n) => array_intersect_key($n, array_flip(['line', 'level', 'code', 'value', 'text'])), $check['notes']))->toBe([
            ['line' => 24, 'level' => 'error', 'code' => 'row_date', 'value' => '16.6.2026', 'text' => '| 16.6.2026 | Run | 10km | ~60 | key | Intervali. |'],
            ['line' => 25, 'level' => 'error', 'code' => 'row_columns', 'value' => '2', 'text' => '| 2026-06-17 | WeightTraining |'],
            ['line' => 34, 'level' => 'error', 'code' => 'fence_dates_order', 'value' => '2026-06-28..2026-06-22', 'text' => '```plan week=2 dates=2026-06-28..2026-06-22 kind=deload'],
        ])
        // the sentence never repeats what was typed
        ->and($check['notes'][0]['note'])->toBe("date '…' is not ISO or ISO..ISO");

    $refused = importPlan($broken)->assertStatus(422)->json();
    expect($refused['code'])->toBe('invalid')
        ->and($refused['errors'])->toBe(['source_md' => ['plan_errors']])
        ->and($refused['saved'])->toBeFalse()
        ->and(array_column($refused['notes'], 'line'))->toBe([24, 25, 34])
        ->and(planRows($this->user))->toBe([0, 0, 0]);
});

it('refuses a text with no dates, no weeks or no name', function () {
    $this->actingAs($this->user);

    $prose = importPlan("# Samo proza\n\nNema nijedne nedelje.", true)->assertOk()->json();
    expect($prose['refused'])->toBe('errors')->and($prose['plan'])->toBeNull()
        ->and(array_column($prose['notes'], 'code'))->toBe(['no_dates']);

    $unclosed = importPlan("# Plan\n\n```plan dates=2026-06-15..2026-06-21\n| 2026-06-15 | Run | 5km | 30 | - | Lagano |", true)->json();
    expect(array_map(fn ($n) => [$n['line'], $n['code']], $unclosed['notes']))->toBe([[null, 'no_dates'], [3, 'fence_unclosed']]);

    $noWeeks = importPlan("---\nplan: Bez nedelja\nstart: 2026-06-15\nend: 2026-06-28\n---\n\nSamo proza.", true)->json();
    expect(array_column($noWeeks['notes'], 'code'))->toBe(['no_weeks']);

    $nameless = importPlan("```plan dates=2026-06-15..2026-06-21\n| 2026-06-15 | Run | 5km | 30 | - | Lagano |\n```", true)->json();
    expect(array_column($nameless['notes'], 'code'))->toBe(['no_title'])
        ->and(importPlan("```plan dates=2026-06-15..2026-06-21\n| 2026-06-15 | Run | 5km | 30 | - | Lagano |\n```")->status())->toBe(422)
        ->and(planRows($this->user))->toBe([0, 0, 0]);
});

it('saves a plan with warnings and shows each with its line, code and value', function () {
    $slips = planText([
        '| 2026-06-16 | Run | 10km | ~60 | key |' => '| 2026-06-16 | Run | deset | mnogo | key, brzo |',
        'kind=deload' => 'kind=lagana',
        '| 2026-06-23 | Run | 8km |' => '| 2026-06-30 | Run | 8km |',
    ]);
    $this->actingAs($this->user);

    $saved = importPlan($slips)->assertCreated()->json();

    expect($saved['counts'])->toBe(['errors' => 0, 'warnings' => 5])
        ->and(array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], $saved['notes']))->toBe([
            [24, 'warning', 'dose', 'deset'],
            [24, 'warning', 'load', 'mnogo'],
            [24, 'warning', 'tag_unknown', 'brzo'],
            [34, 'warning', 'week_kind', 'lagana'],
            [37, 'warning', 'row_outside_week', '2026-06-30'],
        ]);

    $plan = TrainingPlan::forUser($this->user)->sole();
    $row = PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-16')->sole();
    // what could not be read is empty, never a zero; the plan keeps the grammar's own notes
    expect($row->load_planned)->toBeNull()
        ->and($row->distance_max_m)->toBeNull()
        ->and($row->dose_text)->toBeNull()
        ->and($row->is_key)->toBeTrue()
        ->and(PlanWeek::forUser($this->user)->where('week_index', 2)->sole()->kind)->toBeNull()
        ->and(array_column($plan->parse_notes, 'line'))->toBe([24, 24, 24, 34]);
});

it('refuses a session whose date slipped so that the grammar took it for the table header', function () {
    $this->actingAs($this->user);
    $fence = fn (string $rows) => "# Plan\n\n```plan dates=2026-06-15..2026-06-21\n{$rows}\n```";

    // no header row: the first row that is not a date becomes one, and its session would be lost
    $late = importPlan($fence("| 2026-06-15 | Run | 5km | 30 | - | Lagano. |\n| 16.6. | Run | 8km | 50 | - | Tempo. |"), true)->json();
    expect(array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], $late['notes']))->toBe([[5, 'error', 'row_as_header', '16.6.']])
        ->and($late['refused'])->toBe('errors');

    $first = importPlan($fence("| 2026/06/15 | Run | 5km | 30 | - | Lagano. |\n| 2026-06-16 | Run | 8km | 50 | - | Tempo. |"), true)->json();
    expect(array_map(fn ($n) => [$n['line'], $n['code']], $first['notes']))->toBe([[4, 'row_as_header']]);

    // any row taken for the header below a session is a session too, whatever its first cell says
    foreach (['utorak', '', '16. jun', '2026-06-1x'] as $cell) {
        $below = importPlan($fence("| 2026-06-15 | Run | 5km | 30 | - | Lagano. |\n| {$cell} | Run | 8km | 50 | - | Tempo. |"), true)->json();
        expect(array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], $below['notes']))->toBe([[5, 'error', 'row_as_header', $cell]], $cell)
            ->and($below['refused'])->toBe('errors');
    }

    // a header in words is a header when it is the table's first row, in any language and with a digit in it
    foreach (['Dan', 'W1', 'Nedelja 3', 'utorak'] as $word) {
        $worded = importPlan($fence("| {$word} | Sport | Doza | Load | Oznake | Trening |\n| 2026-06-16 | Run | 8km | 50 | - | Tempo. |"), true)->json();
        expect($worded['notes'])->toBe([], $word)->and($worded['plan']['sessions'])->toBe(1);
    }
});

it('refuses numbers a plan cannot hold instead of failing on them', function () {
    $huge = planText([
        'week=2' => 'week=40000',
        '| 2026-06-25 | Run | 6-8km | 40 | flex:1 |' => '| 2026-06-25 | Run | '.str_repeat('9', 400).'min | 40 | flex:99999 |',
    ]);

    $check = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => $huge])->assertStatus(422)->json();

    expect(array_map(fn ($n) => [$n['line'], $n['code'], $n['value']], $check['notes']))->toBe([
        [34, 'out_of_range', 'week'],
        [38, 'out_of_range', 'flex'],
        [38, 'out_of_range', 'duration'],
    ])->and(planRows($this->user))->toBe([0, 0, 0]);
});

it('knows every note the grammar can write', function () {
    $text = "# Sve beleške\n\n> ".str_repeat('reč bez kraja ', 200)."\n".<<<'MD'

        ```plan dates=2026-06-01..2026-06-07 week=x kind=nope load_target=abc
        | Datum | Sport | Doza | Load | Oznake | Trening |
        | 2026-06-01 | Run | far | x | flex:x, start:7, strava:abc, skip:bored, nope | Red |
        | 2026-06-02 | Run |
        | 2.6.2026 | Run | 5km | 30 | - | Datum |
        ```

        ```plan week=2 dates=2026-06-08..2026-06-14 load_target=300-200
        ```

        ```plan week=2 dates=2026-06-15..2026-06-21
        ```

        ```plan week=5
        ```

        ```plan dates=2026-02-30..2026-03-01
        ```

        ```plan dates=2026-06-28..2026-06-22
        ```

        ```plan dates=juče
        ```

        ```plan dates=2026-06-29..2026-07-05
        | 2026-06-29 | Run | 5km | 30 | - | Nikad zatvoreno
        MD;

    $notes = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => $text, 'dry_run' => true])->assertOk()->json('notes');
    $codes = array_column($notes, 'level', 'code');
    ksort($codes);

    expect($codes)->toBe([
        'dose' => 'warning', 'fence_dates' => 'error', 'fence_dates_order' => 'error', 'fence_no_dates' => 'error',
        'fence_unclosed' => 'error', 'load' => 'warning', 'load_target' => 'warning', 'load_target_order' => 'warning',
        'purpose_cut' => 'warning', 'row_columns' => 'error', 'row_date' => 'error', 'tag_flex' => 'warning', 'tag_skip' => 'warning',
        'tag_start' => 'warning', 'tag_strava' => 'warning', 'tag_unknown' => 'warning', 'week_duplicate' => 'error',
        'week_kind' => 'warning', 'week_number' => 'warning',
    ])
        // a sentence this table has never seen is an error, not a harmless warning
        ->and(PlanNotes::classify(['line' => 3, 'note' => 'a new kind of note']))->toMatchArray(['level' => 'error', 'code' => 'unreadable']);
});

it('counts lines as the text was sent, blank lines above it included', function () {
    $this->actingAs($this->user);
    $text = "\n\n  \n".planText(['| 2026-06-23 | Run | 8km |' => '| 2026-06-23 | Run | osam |'])."\n\n";

    $saved = importPlan($text)->assertCreated()->json();

    // line 37 of the plan is line 40 of what was sent; the plan is stored without the blank lines
    expect(array_map(fn ($n) => [$n['line'], $n['code'], $n['text']], $saved['notes']))
        ->toBe([[40, 'dose', '| 2026-06-23 | Run | osam | ~45 | - | Lagano. |']])
        ->and(TrainingPlan::forUser($this->user)->sole()->source_md)->toBe(trim($text))
        ->and(TrainingPlan::forUser($this->user)->sole()->title)->toBe('Sintetički blok')
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-23')->sole()->line)->toBe(37);
});

it('warns about what the header or a tag says and the reader passes over', function () {
    $text = planText([
        'start: 2026-06-15' => 'start: 15.6.2026',
        'goal_race: null' => "goal_race: null\nstatus: paused",
        '| key | Dugo. |' => '| key, start:25:00 | Dugo. |',
    ]);

    $saved = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => $text])->assertCreated()->json();

    expect(array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], $saved['notes']))->toBe([
        [null, 'warning', 'header_date', 'start: 15.6.2026'],
        [null, 'warning', 'header_status', 'paused'],
        [28, 'warning', 'tag_start', '25:00'],
    ])
        // the start is read from the weeks, the status from the dates, the time is left empty
        ->and($saved['plan'])->toMatchArray(['start_date' => '2026-06-15', 'status' => 'active'])
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-20')->sole()->start_time)->toBeNull();
});

it('refuses dates no plan lives with: a far year, a week or a session of months, a plan of decades', function () {
    $this->actingAs($this->user);
    $notes = fn (array $replace) => array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], importPlan(planText($replace))->assertStatus(422)->json('notes'));

    expect($notes(['dates=2026-06-22..2026-06-28' => 'dates=2026-06-22..9999-12-31', 'end: 2026-06-28' => 'end: 9999-12-31']))->toBe([
        [null, 'error', 'out_of_range', 'date'],
        [34, 'error', 'out_of_range', 'date'],
    ])
        ->and($notes(['dates=2026-06-22..2026-06-28' => 'dates=2026-06-22..2026-08-23', 'end: 2026-06-28' => 'end: 2026-08-23']))->toBe([[34, 'error', 'out_of_range', 'week_span']])
        ->and($notes(['| 2026-06-23 | Run |' => '| 2026-06-23..2026-12-31 | Run |']))->toBe([[37, 'error', 'out_of_range', 'session_span']])
        ->and($notes(['| 2026-06-23 | Run |' => '| 1999-06-23 | Run |']))->toBe([[37, 'error', 'out_of_range', 'date'], [37, 'warning', 'row_outside_week', '1999-06-23']])
        ->and($notes(['end: 2026-06-28' => 'end: 2030-06-28']))->toBe([[null, 'error', 'out_of_range', 'plan_span']])
        ->and($notes(['dates=2026-06-22..2026-06-28' => 'dates=2029-06-22..2029-06-28', '2026-06-23' => '2029-06-23', '2026-06-25' => '2029-06-25']))
        ->toBe([[null, 'error', 'out_of_range', 'plan_span'], [null, 'warning', 'weeks_outside_plan', null]])
        ->and(planRows($this->user))->toBe([0, 0, 0]);

    // the longest spans a plan may have are fine: a fence of 62 days, a plan of 104 weeks
    $long = importPlan(planText(['dates=2026-06-22..2026-06-28' => 'dates=2026-06-22..2026-08-22', 'end: 2026-06-28' => 'end: 2028-06-11']), true)->assertOk()->json();
    expect($long['refused'])->toBeNull()->and($long['notes'])->toBe([]);
});

it('makes a session the text rewrites the text\'s again: no hand edit is counted twice', function () {
    $this->actingAs($this->user);
    $first = importPlan(planText())->assertCreated()->json();
    $skipped = PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->sole();
    $this->patchJson("/api/v1/plan/sessions/{$skipped->id}", ['skip_reason' => 'travel', 'skip_note' => 'Na putu.', 'note' => 'Moja beleška.', 'version' => 1])->assertOk();
    $moved = PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-25')->sole();
    $this->patchJson("/api/v1/plan/sessions/{$moved->id}", ['date' => '2026-06-23', 'version' => 1])->assertOk();

    $edited = planText(['| 2026-06-18 | Run | <=8km |' => '| 2026-06-18 | Run | <=9km |']);
    expect(importPlan($edited, true)->json('replaces.hand_edited'))->toBe(2);
    importPlan($edited)->assertOk();

    $row = PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->sole();
    expect($row->id)->toBe($skipped->id)
        ->and($row->skip_reason)->toBeNull()
        ->and($row->skip_note)->toBeNull()
        ->and($row->edited_at)->toBeNull()
        ->and($row->distance_max_m)->toBe(9000.0)
        // the athlete's own note is not the plan's to take
        ->and($row->note)->toBe('Moja beleška.')
        ->and(PlanSession::forUser($this->user)->whereNotNull('planned_date')->count())->toBe(0)
        ->and(PlanSession::forUser($this->user)->whereNotNull('edited_at')->count())->toBe(0)
        ->and(importPlan($edited, true)->json('replaces'))->toMatchArray(['id' => $first['plan']['id'], 'hand_edited' => 0, 'same_text' => true]);
});

it('reads the header behind a no-break or zero-width space, and still counts the lines above it', function () {
    $this->actingAs($this->user);
    $text = planText(['goal_race: null' => "goal_race: null\nstatus: draft", '| 2026-06-23 | Run | 8km |' => '| 2026-06-23 | Run | osam |']);

    foreach (["\u{00A0}", "\u{200B}", "\u{FEFF}\u{200E} "] as $mark) {
        $check = importPlan("\n".$mark.$text.$mark."\n", true)->assertOk()->json();
        // the header is the header: its name, its dates and its declared status are read
        expect($check['plan'])->toMatchArray(['title' => 'Sintetički blok', 'start_date' => '2026-06-15', 'status' => 'draft'], json_encode($mark))
            // one blank line stood above the text: line 38 of the plan is line 39 of what was sent
            ->and(array_map(fn ($n) => [$n['line'], $n['code']], $check['notes']))->toBe([[39, 'dose']]);
    }
    importPlan("\u{00A0}\u{200B}".$text)->assertCreated();
    expect(TrainingPlan::forUser($this->user)->sole()->source_md)->toBe($text)
        ->and(TrainingPlan::forUser($this->user)->sole()->status->value)->toBe('draft');
});

it('cuts a purpose that has no sentence end at a whole word and says so', function () {
    $this->actingAs($this->user);
    $long = '> '.trim(str_repeat('svrha bez tačke ', 200));
    $text = planText(['> Uvod u blok. Ostatak citata.' => $long]);

    $saved = importPlan($text)->assertCreated()->json();

    $purpose = PlanWeek::forUser($this->user)->where('week_index', 1)->sole()->purpose;
    expect(array_map(fn ($n) => [$n['line'], $n['level'], $n['code']], $saved['notes']))->toBe([[18, 'warning', 'purpose_cut']])
        ->and(mb_strlen($purpose))->toBeLessThanOrEqual(TrainingPlanFile::LEDE_CHARS)
        ->and(mb_strlen($purpose))->toBeGreaterThan(TrainingPlanFile::LEDE_CHARS - 20)
        // whole words only: the text is this phrase again and again
        ->and(str_replace('svrha bez tačke', '', $purpose))->toMatch('/^ *$/')
        // the week's notes keep the quote whole
        ->and(PlanWeek::forUser($this->user)->where('week_index', 1)->sole()->notes_md)->toContain(substr($long, 2));

    // a long quote whose first sentence ends in time is read as before, without a note
    $fine = importPlan(planText(['> Uvod u blok. Ostatak citata.' => '> Uvod u blok. '.trim(str_repeat('Ostatak citata ', 200)), 'Sintetički blok' => 'Drugi blok']), true)->json();
    expect($fine['notes'])->toBe([]);
});

// ---------------------------------------------------------------- a plan's status as the days pass

it('reads a plan as upcoming, then active, then archived as the days pass, without a write', function () {
    $this->actingAs($this->user);
    $now = importPlan(planText())->assertCreated()->json('plan.id');
    $next = importPlan(planText(['2026-06-' => '2026-07-', 'Sintetički blok' => 'Sledeći blok']))->assertCreated()->json('plan.id');
    $stored = fn () => TrainingPlan::forUser($this->user)->orderBy('id')->get()->map(fn (TrainingPlan $p) => [$p->status->value, $p->updated_at->toIso8601String()])->all();
    $before = $stored();
    expect(array_column($before, 0))->toBe(['active', 'upcoming']);

    /** [the plan each screen shows, its status there, every plan's status] on a day */
    $on = function (string $day) use ($now, $next) {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00:00', 'Europe/Belgrade'));
        $plan = $this->getJson('/api/v1/plan')->assertOk()->json();
        $season = $this->getJson('/api/v1/plan/season')->assertOk()->json();
        $names = [$now => 'now', $next => 'next'];

        return [
            'plan' => [$names[$plan['plan']['id']], $plan['plan']['status']],
            'season' => [$names[$season['plan']['id']], $season['plan']['status']],
            'danas' => $this->getJson('/api/v1/training/today')->assertOk()->json('week_strip.plan.status'),
            'all' => collect($plan['plans'])->mapWithKeys(fn ($p) => [$names[$p['id']] => $p['status']])->sortKeys()->all(),
        ];
    };

    expect($on('2026-06-17'))->toBe(['plan' => ['now', 'active'], 'season' => ['now', 'active'], 'danas' => 'active', 'all' => ['next' => 'upcoming', 'now' => 'active']])
        // the first plan has ended: it is not shown as the plan in force, the next one is ahead
        ->and($on('2026-07-03'))->toBe(['plan' => ['next', 'upcoming'], 'season' => ['next', 'upcoming'], 'danas' => null, 'all' => ['next' => 'upcoming', 'now' => 'archived']])
        ->and($on('2026-07-16'))->toBe(['plan' => ['next', 'active'], 'season' => ['next', 'active'], 'danas' => 'active', 'all' => ['next' => 'active', 'now' => 'archived']])
        ->and($on('2026-08-10'))->toBe(['plan' => ['next', 'archived'], 'season' => ['next', 'archived'], 'danas' => null, 'all' => ['next' => 'archived', 'now' => 'archived']])
        // nothing was written along the way: the rows say what they said at import
        ->and($stored())->toBe($before);

    // an import beside a plan that has ended does not call it an overlap, and the coach reads the same statuses
    $this->travelTo(CarbonImmutable::parse('2026-07-03 10:00:00', 'Europe/Belgrade'));
    $check = importPlan(planText(['Sintetički blok' => 'Treći blok', 'start: 2026-06-15' => 'start: 2026-06-22', 'end: 2026-06-28' => 'end: 2026-07-05',
        'dates=2026-06-22..2026-06-28' => 'dates=2026-06-29..2026-07-05', 'dates=2026-06-15..2026-06-21' => 'dates=2026-06-22..2026-06-28']), true)->json();
    expect($check['plan'])->toMatchArray(['start_date' => '2026-06-22', 'end_date' => '2026-07-05', 'status' => 'active']);
    expect($check['overlaps'])->toBe([]);
    $tool = McpFixture::read(McpFixture::token($this->user), 'plan');
    expect(collect($tool['plans'])->pluck('status', 'id')->all())->toBe([$next => 'upcoming', $now => 'archived']);
});

it('keeps a declared draft a draft on every day', function () {
    $this->actingAs($this->user);
    $id = importPlan(planText(['goal_race: null' => "goal_race: null\nstatus: draft"]))->assertCreated()->json('plan.id');

    foreach (['2026-06-01', '2026-06-17', '2026-08-10'] as $day) {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00:00', 'Europe/Belgrade'));
        expect($this->getJson('/api/v1/plan')->json('plan'))->toMatchArray(['id' => $id, 'status' => 'draft'], $day);
    }
    expect(TrainingPlan::forUser($this->user)->sole()->statusOn('2026-06-17'))->toBe(PlanStatus::Draft);
});

// ---------------------------------------------------------------- the cost of a text

it('answers the worst texts the limits allow in bounded time', function () {
    $this->actingAs($this->user);
    $head = "---\nplan: Granice\nstart: 2026-06-15\nend: 2026-06-21\n---\n\n## Nedelja\n\n";
    $fence = fn (string $rows) => "```plan dates=2026-06-15..2026-06-21\n{$rows}\n```";
    $row = '| 2026-06-15 | Run | 5km | 30 | - | Lagano. |';
    $max = PlanImport::MAX_LINE_BYTES;
    $times = [];
    /** Post a check, note how long it took, answer [status, refused or the 422's code]. */
    $post = function (string $name, string $text) use (&$times): array {
        expect(strlen($text))->toBeLessThanOrEqual(PlanImport::MAX_BYTES, $name);
        $start = microtime(true);
        $response = importPlan($text, true);
        $times[$name] = microtime(true) - $start;

        return [$response->status(), $response->json('refused') ?? $response->json('errors.source_md.0')];
    };

    // a row at the line limit made of two-letter "sentences", as many rows as the text holds
    $dots = '| 2026-06-15 | Run | 5km | 30 | - | '.str_repeat('a.', intdiv($max - 50, 2)).' |';
    expect($post('rows of a.a.a.', $head.$fence(implode("\n", array_fill(0, 39, $dots)))))->toBe([200, null])
        // a blockquote the size of the text, short sentences that never end a title
        ->and($post('blockquote', $head.implode("\n", array_fill(0, 9_000, '> a. b. c. d. e. f.'))."\n\n".$fence($row)))->toBe([200, null])
        // a fence opener spoiled by a backtick after a long run of spaces, on every line
        ->and($post('```plan + spaces + `', "# Granice\n\n".implode("\n", array_fill(0, 39, '```plan'.str_repeat(' ', $max - 10).'`'))))->toBe([200, 'errors'])
        ->and($post('```plan + spaces + ` x 5000', "# Granice\n\n".implode("\n", array_fill(0, 5_000, '```plan'.str_repeat(' ', 30).'`'))))->toBe([422, 'too_many_weeks'])
        // info words with no value, a heading and a table row that almost match
        ->and($post('fence info', "# Granice\n\n".implode("\n", array_fill(0, 38, '```plan '.str_repeat('a', $max - 10)."\n```"))))->toBe([200, 'errors'])
        ->and($post('headings', $head.implode("\n", array_fill(0, 38, '# x'.str_repeat(' ', $max - 10).'y'))."\n\n".$fence($row)))->toBe([200, null])
        ->and($post('table rules', $head.$fence(implode("\n", array_fill(0, 38, str_repeat('|-', intdiv($max - 10, 2)).'x'))."\n".$row)))->toBe([200, 'errors'])
        // a long run of spaces inside a line: in the prose, in a session, in the heading that names the plan
        ->and($post('inner spaces, prose', $head.implode("\n", array_fill(0, 38, 'x'.str_repeat(' ', $max - 10).'y'))."\n\n".$fence($row)))->toBe([200, null])
        ->and($post('inner spaces, sessions', $head.$fence(implode("\n", array_fill(0, 38, '| 2026-06-15 | Run | 5km | 30 | - | x'.str_repeat(' ', $max - 50).'y |')))))->toBe([200, null])
        ->and($post('inner spaces, title', '# x'.str_repeat(' ', $max - 10)."y\n\n".implode("\n", array_fill(0, 37, '> x'.str_repeat(' ', $max - 10).'y'))."\n\n".$fence($row)))->toBe([200, null])
        // thousands of horizontal rules that are not the end of their section
        ->and($post('rules', $head.implode("\n", array_fill(0, 9_900, '---'))."\nkraj\n\n".$fence($row)))->toBe([200, null]);

    // 104 weeks, a heading and seven rows each
    $weeks = [];
    $day = CarbonImmutable::parse('2026-06-15');
    for ($w = 1; $w <= PlanImport::MAX_WEEKS; $w++) {
        $rows = [];
        for ($d = 0; $d < 7; $d++) {
            $rows[] = '| '.$day->addDays($d)->format('Y-m-d').' | Run | 8km | ~50 | - | Lagano. Na kraju ubrzanja. |';
        }
        $weeks[] = "## Nedelja {$w}\n\n> Svrha nedelje {$w}. Ostatak.\n\n```plan week={$w} dates=".$day->format('Y-m-d').'..'.$day->addDays(6)->format('Y-m-d')."\n".implode("\n", $rows)."\n```\n";
        $day = $day->addDays(7);
    }
    $year = "---\nplan: Dve godine\nstart: 2026-06-15\nend: ".$day->subDay()->format('Y-m-d')."\n---\n\n";
    $start = microtime(true);
    $two = importPlan($year.implode("\n", $weeks), true)->assertOk()->json();
    $times['104 weeks'] = microtime(true) - $start;
    expect($two['refused'])->toBeNull()->and($two['plan'])->toMatchArray(['weeks' => 104, 'sessions' => 728]);

    // 104 weeks under one heading would each carry all of its prose: refused, not stored 104 times
    $shared = "---\nplan: Jedan naslov\nstart: 2026-06-15\nend: ".$day->subDay()->format('Y-m-d')."\n---\n\n## Sve nedelje\n\n".str_repeat("Proza koja pripada svim nedeljama.\n", 300);
    $day = CarbonImmutable::parse('2026-06-15');
    for ($w = 1; $w <= PlanImport::MAX_WEEKS; $w++, $day = $day->addDays(7)) {
        $shared .= "\n```plan week={$w} dates=".$day->format('Y-m-d').'..'.$day->addDays(6)->format('Y-m-d')."\n| ".$day->format('Y-m-d')." | Run | 8km | ~50 | - | Lagano. |\n```\n";
    }
    $start = microtime(true);
    $one = importPlan($shared, true)->assertOk()->json();
    $times['104 weeks, one heading'] = microtime(true) - $start;
    expect(array_column($one['notes'], 'code'))->toBe(['week_notes_shared']);

    foreach ($times as $name => $seconds) {
        expect($seconds)->toBeLessThan(2.0, "{$name} took ".round($seconds, 2).' s');
    }
});

// ---------------------------------------------------------------- what the text may be

it('bounds the text and the work it asks for', function () {
    $this->actingAs($this->user);
    $fence = "```plan dates=2026-06-15..2026-06-21\n```\n";

    $long = importPlan(str_repeat("proza\n", 40_000), true)->assertStatus(422)->json();
    expect($long['errors'])->toBe(['source_md' => ['too_long']])
        ->and($long['limits']['max_bytes'])->toBe(PlanImport::MAX_BYTES)
        ->and($long['bytes'])->toBeGreaterThan(PlanImport::MAX_BYTES);

    expect(importPlan(str_repeat("a\n", PlanImport::MAX_LINES + 1), true)->json('errors'))->toBe(['source_md' => ['too_many_lines']])
        ->and(importPlan("# Plan\n\n".str_repeat('x', PlanImport::MAX_LINE_BYTES + 1), true)->json('errors'))->toBe(['source_md' => ['line_too_long']])
        ->and(importPlan("# Plan\n\n".str_repeat($fence, PlanImport::MAX_WEEKS + 1))->json('errors'))->toBe(['source_md' => ['too_many_weeks']])
        ->and(importPlan("# Plan\n\n```plan dates=2026-06-15..2026-06-21\n".str_repeat("| 2026-06-15 | Run | 1km | 1 | - | a |\n", PlanImport::MAX_SESSIONS + 1).'```')->json('errors'))
        ->toBe(['source_md' => ['too_many_sessions']])
        ->and(importPlan("# Plan\n\n```plan dates=2026-06-15..2026-06-21\n".str_repeat("| 2026-06-15 | Run | x | 1 | - | a |\n", PlanImport::MAX_NOTES + 1).'```', true)->json('errors'))
        ->toBe(['source_md' => ['too_many_notes']])
        // a text over twice the limit is too long before anyone looks at its characters
        ->and($this->post('/api/v1/plan/import', ['source_md' => str_repeat("\xC3\x28", PlanImport::MAX_BYTES + 1)], ['Accept' => 'application/json'])->json('errors'))->toBe(['source_md' => ['too_long']])
        // a form post can carry bytes that are not UTF-8 (a JSON body cannot)
        ->and($this->post('/api/v1/plan/import', ['source_md' => "# Plan \xC3\x28"], ['Accept' => 'application/json'])->json('errors'))->toBe(['source_md' => ['encoding']])
        ->and(planRows($this->user))->toBe([0, 0, 0]);
});

it('asks for a text and a real boolean', function () {
    $this->actingAs($this->user);

    $this->postJson('/api/v1/plan/import', [])->assertStatus(422)->assertJsonPath('errors.source_md', ['required']);
    $this->postJson('/api/v1/plan/import', ['source_md' => ''])->assertStatus(422)->assertJsonPath('errors.source_md', ['required']);
    $this->postJson('/api/v1/plan/import', ['source_md' => "  \n "])->assertStatus(422)->assertJsonPath('errors.source_md', ['empty']);
    $this->postJson('/api/v1/plan/import', ['source_md' => ['a']])->assertStatus(422)->assertJsonPath('errors.source_md', ['string']);
    $this->postJson('/api/v1/plan/import', ['source_md' => planText(), 'dry_run' => 'yes'])->assertStatus(422)->assertJsonPath('errors.dry_run', ['boolean']);
    // nothing in the body names an account: a user id sent along is not read
    $other = F::user();
    importPlan(planText())->assertCreated();
    $this->postJson('/api/v1/plan/import', ['source_md' => planText(['Sintetički blok' => 'Tuđi']), 'user_id' => $other->id])->assertCreated();
    expect(planRows($other))->toBe([0, 0, 0])->and(planRows($this->user)[0])->toBe(2);
});

// ---------------------------------------------------------------- neighbours: races, activities, other accounts

it('links the goal race by its slug when it is on file and never makes one', function () {
    $race = Race::factory()->for($this->user)->create(['slug' => 'sinteticka-desetka', 'name' => 'Sintetička desetka', 'local_date' => '2026-06-28']);
    Race::factory()->for(F::user())->create(['slug' => 'tudja-trka', 'local_date' => '2026-06-28']);
    $activity = Activity::factory()->for($this->user)->create(['strava_id' => 7001]);
    $this->actingAs($this->user);

    $linked = importPlan(planText(['goal_race: null' => 'goal_race: sinteticka-desetka', '| key | Dugo. |' => '| key, strava:7001 | Dugo. |']))->assertCreated()->json();
    expect($linked['plan']['goal_race'])->toBe(['id' => $race->id, 'name' => 'Sintetička desetka', 'date' => '2026-06-28'])
        ->and($linked['notes'])->toBe([])
        ->and(TrainingPlan::forUser($this->user)->sole()->race_id)->toBe($race->id)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-20')->sole()->activity_id)->toBe($activity->id);

    // another account's race is not this account's race; an activity that is not on file stays a tag
    $missing = importPlan(planText(['goal_race: null' => 'goal_race: tudja-trka', '| key | Dugo. |' => '| key, strava:9999 | Dugo. |']))->assertOk()->json();
    expect($missing['plan']['goal_race'])->toBeNull()
        ->and(array_map(fn ($n) => [$n['line'], $n['level'], $n['code'], $n['value']], $missing['notes']))->toBe([
            [null, 'warning', 'goal_race_missing', 'tudja-trka'],
            [null, 'warning', 'activities_missing', '1'],
        ])
        ->and($missing['races'])->toBe([['slug' => 'sinteticka-desetka', 'name' => 'Sintetička desetka', 'date' => '2026-06-28']])
        ->and(TrainingPlan::forUser($this->user)->sole()->race_id)->toBeNull()
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-20')->sole()->strava_activity_id)->toBe(9999)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-20')->sole()->activity_id)->toBeNull()
        ->and(Race::acrossUsers()->count())->toBe(2);
});

it('never reads or changes another account\'s plan, even one with the same name and start', function () {
    $other = F::user();
    $this->actingAs($other)->postJson('/api/v1/plan/import', ['source_md' => planText()])->assertCreated();
    $theirs = TrainingPlan::forUser($other)->sole();
    $this->travel(5)->minutes();

    $edited = planText(['| 2026-06-23 | Run | 8km |' => '| 2026-06-23 | Run | 12km |']);
    $check = $this->actingAs($this->user)->postJson('/api/v1/plan/import', ['source_md' => $edited, 'dry_run' => true])->assertOk()->json();
    expect($check['replaces'])->toBeNull()->and($check['overlaps'])->toBe([])->and($check['plan']['id'])->toBeNull();

    $mine = $this->postJson('/api/v1/plan/import', ['source_md' => $edited])->assertCreated()->json();

    $after = TrainingPlan::forUser($other)->sole();
    expect($mine['plan']['id'])->not->toBe($theirs->id)
        ->and($mine['plan']['slug'])->toBe($theirs->slug)
        ->and($after->updated_at->equalTo($theirs->updated_at))->toBeTrue()
        ->and($after->source_md)->toBe(planText())
        ->and(planRows($other))->toBe([1, 2, 7])
        ->and(PlanSession::forUser($other)->whereDate('local_date', '2026-06-23')->sole()->distance_max_m)->toBe(8000.0)
        ->and(planRows($this->user))->toBe([1, 2, 7]);
});
