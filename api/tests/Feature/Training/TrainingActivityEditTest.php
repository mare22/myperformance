<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\Training\ActivityImporter;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\AthleteProfile;
use App\Models\Lap;
use App\Models\Scopes\UserScope;
use App\Models\Split;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Training\TrainingFixture as F;

/*
| PATCH /api/v1/training/activities/{id}: the athlete corrects an indoor session on foot (name,
| distance, climb). The correction survives every re-import, a null takes Strava's value back from
| the raw file, the session is derived again with its load from heart rate, and a GPS session, a
| gym session or another user's session cannot be corrected.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->raw = sys_get_temp_dir().'/mp-edit-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->user = F::user();
    $profile = new AthleteProfile;
    $profile->forceFill(['user_id' => $this->user->id, 'max_hr' => 195, 'resting_hr' => 50, 'lthr' => 175, 'threshold_pace_s_per_km' => 300])->save();
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

/** Strava's summary of a 60-minute treadmill run the watch made 5,327 m, written to the raw store. */
function editRawSummary(int $stravaId, string $date, array $over = []): array
{
    return $over + [
        'id' => $stravaId, 'name' => 'Evening Run', 'sport_type' => 'Run', 'type' => 'Run', 'trainer' => true, 'manual' => false,
        'start_date' => "{$date}T17:52:53Z", 'start_date_local' => "{$date}T18:52:53Z", 'timezone' => '(GMT+01:00) Europe/Belgrade',
        'distance' => 5326.7, 'moving_time' => 3600, 'elapsed_time' => 3600, 'total_elevation_gain' => 0,
        'average_speed' => 1.48, 'max_speed' => 2.0, 'average_heartrate' => 132.0, 'max_heartrate' => 150.0, 'has_heartrate' => true,
        'start_latlng' => [], 'map' => ['summary_polyline' => null],
    ];
}

/** A treadmill session as the import leaves it, with its raw file, laps, splits and a steady stream. */
function editTreadmill($user, string $root, string $date = '2026-06-10'): Activity
{
    $stravaId = 7_000_000_001;
    $a = F::treadmill($user, $date, [
        'strava_id' => $stravaId, 'name' => 'Evening Run', 'distance_m' => 5326.7, 'moving_time_s' => 3600, 'elapsed_time_s' => 3600,
        'avg_speed_mps' => 1.48, 'max_speed_mps' => 2.0, 'avg_hr' => 132.0, 'has_gps' => false, 'elevation_gain_m' => null,
        'raw_path' => "activities/{$stravaId}.json",
    ]);
    $dir = "{$root}/{$user->id}/activities";
    File::ensureDirectoryExists($dir);
    file_put_contents("{$dir}/{$stravaId}.json", json_encode(['summary' => editRawSummary($stravaId, $date)]));

    $n = 3600;
    $time = range(0, $n - 1);
    $streams = [
        'time' => ['data' => $time],
        'distance' => ['data' => array_map(fn ($t) => $t * 5326.7 / ($n - 1), $time)],
        'velocity_smooth' => ['data' => array_fill(0, $n, 5326.7 / ($n - 1))],
        'grade_smooth' => ['data' => array_fill(0, $n, 0.0)],
        'heartrate' => ['data' => array_fill(0, $n, 132)],
        'moving' => ['data' => array_fill(0, $n, true)],
    ];
    File::ensureDirectoryExists("{$root}/{$user->id}/streams");
    file_put_contents("{$root}/{$user->id}/streams/{$a->id}.json.gz", gzencode(json_encode(['streams' => $streams])));
    ActivityStream::factory()->for($a)->create(['path' => "streams/{$a->id}.json.gz", 'sample_count' => $n]);

    Lap::factory()->for($a)->create(['lap_index' => 1, 'distance_m' => 5326.7, 'moving_time_s' => 3600, 'avg_speed_mps' => 1.48, 'max_speed_mps' => 2.0, 'elevation_gain_m' => 0.0]);
    Split::factory()->for($a)->create(['split_index' => 1, 'distance_m' => 1000.0, 'moving_time_s' => 676, 'avg_speed_mps' => 1.48]);

    return $a;
}

it('corrects a treadmill session: name, distance and climb, derived again from heart rate', function () {
    $a = editTreadmill($this->user, $this->raw);

    $this->actingAs($this->user)->patchJson("/api/v1/training/activities/{$a->id}", [
        'name' => '  Traka 15 %  ', 'distance_m' => 4700, 'elevation_gain_m' => 697,
    ])->assertOk()
        ->assertJsonPath('activity.name', 'Traka 15 %')
        ->assertJsonPath('activity.distance_m', 4700)
        ->assertJsonPath('activity.elevation_gain_m', 697)
        ->assertJsonPath('activity.edit', ['editable' => true, 'name' => 'Traka 15 %', 'distance_m' => 4700, 'elevation_gain_m' => 697]);

    $a->refresh();
    expect($a->distance_m)->toBe(4700.0)
        ->and($a->avg_speed_mps)->toEqualWithDelta(4700 / 3600, 1e-9)
        ->and($a->max_speed_mps)->toEqualWithDelta(2.0 * 4700 / 5326.7, 1e-9)
        ->and($a->elevation_gain_m)->toBe(697.0)
        ->and($a->edited_at)->not->toBeNull()
        ->and($a->derived_at)->not->toBeNull() // the queue (sync here) derived it again
        ->and($a->metrics->load_source->value)->toBe('hrtss')
        ->and($a->metrics->rtss)->toBeNull();

    $show = $this->getJson("/api/v1/training/activities/{$a->id}")->assertOk();
    $show->assertJsonPath('activity.distance_m', 4700)
        ->assertJsonPath('activity.elevation_gain_m', 697)
        ->assertJsonPath('splits', [])
        ->assertJsonPath('edit.editable', true);
    expect($show->json('laps.0.distance_m'))->toEqualWithDelta(4700.0, 1e-6)
        ->and($show->json('laps.0.elevation_gain_m'))->toBeNull();

    // the chart: the stream's distance ends at the corrected distance, and the incline is the grade
    $streams = $this->getJson("/api/v1/training/activities/{$a->id}/streams")->assertOk();
    $distance = $streams->json('series.distance_m');
    expect(end($distance))->toEqualWithDelta(4700.0, 5.0)
        ->and($streams->json('series.grade_pct.0'))->toEqualWithDelta(697 / 4700 * 100, 0.06);
});

it('keeps the correction through a re-import, and a null takes Strava\'s value back', function () {
    $a = editTreadmill($this->user, $this->raw);
    $this->actingAs($this->user)->patchJson("/api/v1/training/activities/{$a->id}", ['distance_m' => 4700, 'elevation_gain_m' => 697, 'name' => 'Traka'])->assertOk();

    // Strava renames nothing but sends the summary again (new bytes): the sync re-imports it
    $inbox = $this->raw.'/inbox';
    File::ensureDirectoryExists("{$inbox}/raw/activities");
    file_put_contents("{$inbox}/raw/activities/{$a->strava_id}.json", json_encode(['summary' => editRawSummary((int) $a->strava_id, '2026-06-10', ['kudos_count' => 3]), 'fetched' => ['summary' => '2026-06-11T08:00:00Z']]));
    UserScope::actingAs($this->user, fn () => (new ActivityImporter)->import($this->user, new ImportContext($inbox, $this->raw, partial: true)));

    $a->refresh();
    expect($a->distance_m)->toBe(4700.0)->and($a->elevation_gain_m)->toBe(697.0)->and($a->name)->toBe('Traka');

    // a field cleared goes back to Strava's (from the raw file); the others stay corrected
    $this->patchJson("/api/v1/training/activities/{$a->id}", ['distance_m' => null, 'name' => ''])->assertOk()
        ->assertJsonPath('activity.name', 'Evening Run')
        ->assertJsonPath('activity.edit.distance_m', null)
        ->assertJsonPath('activity.edit.elevation_gain_m', 697);
    $a->refresh();
    expect($a->distance_m)->toBe(5326.7)->and($a->avg_speed_mps)->toBe(1.48)->and($a->elevation_gain_m)->toBe(697.0);

    $this->patchJson("/api/v1/training/activities/{$a->id}", ['elevation_gain_m' => null])->assertOk();
    $a->refresh();
    expect($a->elevation_gain_m)->toBeNull()->and($a->edited_at)->toBeNull();
});

it('maps a corrected session\'s laps from the corrected row when its detail comes again', function () {
    $a = editTreadmill($this->user, $this->raw);
    $this->actingAs($this->user)->patchJson("/api/v1/training/activities/{$a->id}", ['elevation_gain_m' => 697])->assertOk();
    expect(Lap::forUser($this->user)->where('activity_id', $a->id)->value('elevation_gain_m'))->toBe(0.0);

    // the detail again, its lap with Strava's 0 m: the session climbed (corrected), so the lap's 0 is measured and stays
    $summary = editRawSummary((int) $a->strava_id, '2026-06-10');
    $lap = ['id' => 91, 'lap_index' => 1, 'name' => 'Lap 1', 'split' => 1, 'start_date_local' => '2026-06-10T18:52:53Z',
        'distance' => 5326.7, 'elapsed_time' => 3600, 'moving_time' => 3600, 'average_speed' => 1.48, 'max_speed' => 2.0,
        'total_elevation_gain' => 0, 'average_heartrate' => 132.0];
    $inbox = $this->raw.'/inbox';
    File::ensureDirectoryExists("{$inbox}/raw/activities");
    file_put_contents("{$inbox}/raw/activities/{$a->strava_id}.json", json_encode(['summary' => $summary, 'detail' => $summary + ['laps' => [$lap]],
        'fetched' => ['summary' => '2026-06-11T08:00:00Z', 'detail' => '2026-06-11T08:00:00Z']]));
    UserScope::actingAs($this->user, fn () => (new ActivityImporter)->import($this->user, new ImportContext($inbox, $this->raw, partial: true)));

    $a->refresh();
    expect($a->elevation_gain_m)->toBe(697.0)
        ->and(Lap::forUser($this->user)->where('activity_id', $a->id)->value('elevation_gain_m'))->toBe(0.0);
});

it('corrects only indoor sessions on foot, and never another user\'s', function () {
    $outdoor = F::run($this->user, '2026-06-09');
    $gym = F::gym($this->user, '2026-06-08');
    $this->actingAs($this->user)->patchJson("/api/v1/training/activities/{$outdoor->id}", ['distance_m' => 9000])
        ->assertUnprocessable()->assertJsonPath('errors.activity.0', 'not_editable');
    $this->patchJson("/api/v1/training/activities/{$gym->id}", ['name' => 'Noge'])
        ->assertUnprocessable()->assertJsonPath('errors.activity.0', 'not_editable');
    expect($outdoor->fresh()->distance_m)->toBe(10000.0);

    $other = F::user();
    $theirs = editTreadmill($other, $this->raw);
    $this->patchJson("/api/v1/training/activities/{$theirs->id}", ['distance_m' => 1000])->assertNotFound();
    expect($theirs->fresh()->distance_m)->toBe(5326.7)->and($theirs->fresh()->edited_distance_m)->toBeNull();
});

it('refuses a distance that is not one and says the screen may edit a treadmill session', function () {
    $a = editTreadmill($this->user, $this->raw);
    $this->actingAs($this->user)->patchJson("/api/v1/training/activities/{$a->id}", ['distance_m' => 0])->assertUnprocessable();
    $this->patchJson("/api/v1/training/activities/{$a->id}", ['elevation_gain_m' => -5])->assertUnprocessable();
    $this->patchJson("/api/v1/training/activities/{$a->id}", ['name' => str_repeat('x', 256)])->assertUnprocessable();
    expect($a->fresh()->edited_at)->toBeNull();

    $outdoor = F::run($this->user, '2026-06-09');
    $this->getJson("/api/v1/training/activities/{$outdoor->id}")->assertJsonPath('edit.editable', false);
});
