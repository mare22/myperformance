<?php

use App\Domain\Plans\Writes\PlanImport;
use App\Models\PlanSession;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Feature\Training\TrainingFixture as F;

/*
| mp:plan-import {email} {path} [--dry-run]: the Plan screen's import from the terminal. It prints
| numbers, lines and codes, never the file's own words. Today is Wednesday 2026-06-17; the plan
| file is synthetic.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user(['email' => 'runner@example.com']);
    $this->dir = sys_get_temp_dir().'/mp-plan-import-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->dir);
    $this->file = $this->dir.'/any-name.md';
    $this->text = <<<'MD'
        ---
        plan: Tajni naziv plana
        start: 2026-06-15
        end: 2026-06-21
        ---

        ```plan dates=2026-06-15..2026-06-21 kind=build
        | 2026-06-15 | Rest | - | 0 | - | Odmor. |
        | 2026-06-16 | Run | 10km | ~60 | key | Poverljiv opis treninga. |
        | 2026-06-18 | Run | lagano | - | - | Lagano. |
        ```
        MD;
    file_put_contents($this->file, $this->text."\n");
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('checks a file without writing, then saves it, then updates the same plan', function () {
    expect(Artisan::call('mp:plan-import', ['email' => 'Runner@Example.com', 'path' => $this->file, '--dry-run' => true]))->toBe(0);
    $checked = Artisan::output();
    expect(TrainingPlan::forUser($this->user)->count())->toBe(0)
        ->and($checked)->toContain('2026-06-15..2026-06-21, active: 1 week(s), 2 session(s), 1 rest day(s)')
        ->and($checked)->toContain('Notes: 0 error(s), 1 warning(s)')
        ->and($checked)->toContain("warning line 10   dose: dose '…' is not a number with km/m/min/h")
        ->and($checked)->toContain('Nothing was written.')
        // numbers, lines and codes only: none of the file's own words
        ->and($checked)->not->toContain('Tajni')->not->toContain('Poverljiv')->not->toContain('lagano')->not->toContain('tajni-naziv');

    expect(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->file]))->toBe(0);
    $saved = Artisan::output();
    $plan = TrainingPlan::forUser($this->user)->sole();
    expect($saved)->toContain("Saved: plan {$plan->id} is new.")
        ->and($saved)->toContain('plan_sessions: 3 created, 0 updated, 0 unchanged, 0 deleted')
        ->and($saved)->not->toContain('Tajni')
        ->and($plan->title)->toBe('Tajni naziv plana')
        ->and($plan->source_md)->toBe($this->text)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->sole()->distance_max_m)->toBeNull();

    // the file's name does not name the plan: the same plan from another file is updated in place
    $renamed = $this->dir.'/renamed.md';
    file_put_contents($renamed, str_replace('| lagano |', '| 6km |', $this->text));
    expect(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $renamed]))->toBe(0);
    expect(Artisan::output())->toContain("Saved: plan {$plan->id} was updated in place.")
        ->and(TrainingPlan::forUser($this->user)->count())->toBe(1)
        ->and(PlanSession::forUser($this->user)->whereDate('local_date', '2026-06-18')->sole()->distance_max_m)->toBe(6000.0);
});

it('refuses a plan with errors, an unknown account and a file it cannot read, with exit code 1', function () {
    file_put_contents($this->file, str_replace('| 2026-06-16 | Run |', '| 16.6. | Run |', $this->text));
    expect(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->file]))->toBe(1);
    $refused = Artisan::output();
    expect($refused)->toContain('error   line 9    row_as_header: a row without an ISO date was read as the table header (not imported)')
        ->and($refused)->toContain('Not saved: the plan has errors.')
        ->and(TrainingPlan::forUser($this->user)->count())->toBe(0);

    expect(Artisan::call('mp:plan-import', ['email' => 'nobody@example.com', 'path' => $this->file]))->toBe(1)
        ->and(Artisan::output())->toContain('No such user.')
        ->and(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->dir.'/missing.md']))->toBe(1)
        ->and(Artisan::output())->toContain('The plan file cannot be read.')
        ->and(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->dir]))->toBe(1);

    file_put_contents($this->file, str_repeat("proza\n", 40_000));
    expect(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->file, '--dry-run' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Not saved: the file was refused (too_long).');

    // a file far over the limit is read only so far, and the cut (here in the middle of a
    // two-byte letter) is refused for its length, not as badly encoded
    file_put_contents($this->file, str_repeat('š', PlanImport::MAX_BYTES + 10));
    expect(Artisan::call('mp:plan-import', ['email' => 'runner@example.com', 'path' => $this->file, '--dry-run' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Not saved: the file was refused (too_long).')
        ->and(TrainingPlan::acrossUsers()->count())->toBe(0);
});
