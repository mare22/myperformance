<?php

use App\Models\ActivityStream;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| A session's workout: the payload reads the prose into a
| short name, the parts with each one's HR zone, and the rest of the prose; the trace gives the HR
| of one of the session's activities against its target band, in moving seconds, and another
| user's session or activity is a 404.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->raw = sys_get_temp_dir().'/mp-workout-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->user = F::user();
    F::hrZones($this->user, '2026-01-01');                     // Z2 130-150, Z3 150-165, Z4 165-178
    $this->block = PlanFixture::block($this->user);
    $this->tempo = $this->block['s']['wed2'];
    $this->tempo->forceFill([
        'sport_type' => 'Walk', 'title' => '**10 %. Tempo: 3 × 8 min na pulsu 166—176**', 'dose_text' => '50min',
        'distance_min_m' => null, 'distance_max_m' => null, 'duration_min_s' => 3000, 'duration_max_s' => 3000,
        'prescription_md' => '**10 %. Tempo: 3 × 8 min na pulsu 166—176** (~4,5—4,8 km/h), između 2 min lagano. 10 min lagano pre, hlađenje na 2 %. Bez žurbe.',
    ])->save();
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

/** Synthetic HR: $n seconds, the first half at $a bpm, the rest at $b. */
function workoutStream(string $root, $activity, int $n, int $a, int $b): void
{
    $time = range(0, $n - 1);
    $dir = $root.'/'.$activity->user_id.'/streams';
    File::ensureDirectoryExists($dir);
    file_put_contents($dir.'/'.$activity->id.'.json.gz', gzencode(json_encode(['streams' => [
        'time' => ['data' => $time],
        'moving' => ['data' => array_fill(0, $n, true)],
        'heartrate' => ['data' => array_map(fn ($t) => $t < $n / 2 ? $a : $b, $time)],
    ]])));
    ActivityStream::factory()->for($activity)->create(['path' => "streams/{$activity->id}.json.gz", 'sample_count' => $n]);
}

it('sends the name, the parts with their zones and the rest of the prose', function () {
    $res = $this->actingAs($this->user)->getJson('/api/v1/plan')->assertOk()->json();
    $s = collect($res['week']['sessions'])->firstWhere('id', $this->tempo->id);

    expect($s['name'])->toBe('Tempo 3 × 8 min')
        ->and($s['rest'])->toBe('Bez žurbe.')
        ->and($s['prescription_md'])->toContain('**10 %. Tempo')                  // the prose itself stays verbatim
        ->and(array_column($s['workout']['steps'], 'kind'))->toBe(['warmup', 'work', 'recovery', 'work', 'recovery', 'work', 'cooldown'])
        ->and($s['workout']['steps'][1])->toMatchArray(['hr_lo' => 166, 'hr_hi' => 176, 'zone_index' => 3, 'speed_lo_kmh' => 4.5, 'grade_pct' => 10])
        ->and($s['workout']['steps'][0]['zone_index'])->toBeNull()
        ->and(end($s['workout']['steps']))->toMatchArray(['derived' => true, 'duration_min_s' => 720, 'grade_pct' => 2])
        ->and($s['workout']['target'])->toBe(['hr_lo' => 166, 'hr_hi' => 176, 'zone_index' => 3])
        ->and($s['workout']['total_max_s'])->toBe(3000)
        ->and($s['workout']['zones'][1])->toBe(['zone_index' => 1, 'lo' => 130, 'hi' => 150]);

    // a session whose prose has no shape: a name, no workout
    $plain = collect($res['week']['sessions'])->firstWhere('id', $this->block['s']['thu2']->id);
    expect($plain['workout'])->toBeNull()->and($plain['name'])->not->toBeNull();
});

it('counts moving seconds below, in and above the target and gives HR a minute at a time', function () {
    $a = F::run($this->user, '2026-06-17');
    workoutStream($this->raw, $a, 1200, 150, 170);

    $res = $this->actingAs($this->user)->getJson("/api/v1/plan/sessions/{$this->tempo->id}/trace?activity={$a->id}")->assertOk()->json();

    expect($res['target'])->toBe(['hr_lo' => 166, 'hr_hi' => 176, 'zone_index' => 3])
        ->and($res['hr_per_min'])->toHaveCount(20)
        ->and($res['hr_per_min'][0])->toBe(150)
        ->and($res['hr_per_min'][19])->toBe(170)
        ->and($res['below_s'])->toBe(599)                                         // the first sample stands for no time
        ->and($res['in_s'])->toBe(600)
        ->and($res['above_s'])->toBe(0)
        ->and($res['moving_s'])->toBe(1199);
});

it('says a missing HR stream as nulls, never zeros', function () {
    $a = F::run($this->user, '2026-06-17');

    $res = $this->actingAs($this->user)->getJson("/api/v1/plan/sessions/{$this->tempo->id}/trace?activity={$a->id}")->assertOk()->json();

    expect($res['hr_per_min'])->toBeNull()->and($res['in_s'])->toBeNull()->and($res['target']['hr_lo'])->toBe(166);
});

it('answers 404 for another user\'s session or activity and 422 without an activity', function () {
    $other = F::user();
    $theirs = F::run($other, '2026-06-17');
    $mine = F::run($this->user, '2026-06-17');
    $theirBlock = PlanFixture::block($other);

    $this->actingAs($this->user)->getJson("/api/v1/plan/sessions/{$this->tempo->id}/trace?activity={$theirs->id}")->assertNotFound();
    $this->getJson("/api/v1/plan/sessions/{$theirBlock['s']['wed2']->id}/trace?activity={$mine->id}")->assertNotFound();
    $this->getJson("/api/v1/plan/sessions/{$this->tempo->id}/trace")->assertStatus(422);
});
