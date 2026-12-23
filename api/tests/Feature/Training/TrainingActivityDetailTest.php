<?php

use App\Models\ActivityStream;
use App\Models\ActivityZoneTime;
use App\Models\BestEffort;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\Lap;
use App\Models\SessionRpe;
use App\Models\Split;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\Training\TrainingFixture as F;

/*
| GET /api/v1/training/activities/{id} and /{id}/streams: one activity's screen, shaped like its
| card, with the zone bounds valid on its date, best-effort ranks, the day's journal and the
| neighbours; the chart series cut from a synthetic stream file. Another user's id is a 404.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->raw = sys_get_temp_dir().'/mp-training-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->user = F::user();
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

/** A synthetic stream file for an activity: $n samples a second apart, steady 3 m/s, HR rising. */
function trainingStreamFile(string $root, $activity, int $n, bool $withHr = true): void
{
    $time = range(0, $n - 1);
    $streams = [
        'time' => ['data' => $time],
        'distance' => ['data' => array_map(fn ($t) => $t * 3.0, $time)],
        'velocity_smooth' => ['data' => array_fill(0, $n, 3.0)],
        'altitude' => ['data' => array_map(fn ($t) => 100 + ($t % 100) / 10, $time)],
        'grade_smooth' => ['data' => array_fill(0, $n, 0.0)],
        'cadence' => ['data' => array_fill(0, $n, 85)],
        'moving' => ['data' => array_fill(0, $n, true)],
        'latlng' => ['data' => array_map(fn ($t) => [0.0 + $t / 100000, -30.0], $time)],
    ];
    if ($withHr) {
        $streams['heartrate'] = ['data' => array_map(fn ($t) => $t < $n / 2 ? 125 : 155, $time)];
    }
    $dir = $root.'/'.$activity->user_id.'/streams';
    File::ensureDirectoryExists($dir);
    file_put_contents($dir.'/'.$activity->id.'.json.gz', gzencode(json_encode(['streams' => $streams])));
    ActivityStream::factory()->for($activity)->create(['path' => "streams/{$activity->id}.json.gz", 'sample_count' => $n]);
}

it('answers 404 for another user\'s activity, on the detail and on its streams', function () {
    $other = F::user();
    $theirs = F::run($other, '2026-06-10');

    $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$theirs->id}")->assertNotFound();
    $this->getJson("/api/v1/training/activities/{$theirs->id}/streams")->assertNotFound();
    $this->getJson('/api/v1/training/activities/999999')->assertNotFound();
    // past bigint: a 404, never a query Postgres refuses (out of range is a 500)
    $this->getJson('/api/v1/training/activities/99999999999999999999')->assertNotFound();
    $this->getJson('/api/v1/training/activities/99999999999999999999/streams')->assertNotFound();
    $this->getJson('/api/v1/training/activities/999999999999999999')->assertNotFound(); // 18 digits: in range, not found
    $this->getJson('/api/v1/training/activities/abc')->assertNotFound();
});

it('shapes the activity exactly like its card and carries every block of the screen', function () {
    F::hrZones($this->user, '2026-01-01', 130);
    F::hrZones($this->user, '2026-06-12', 135); // a newer set, after this run
    $prev = F::run($this->user, '2026-06-08');
    $run = F::run($this->user, '2026-06-10');
    $next = F::gym($this->user, '2026-06-11');
    F::track($run);
    Split::factory()->for($run)->create(['split_index' => 1, 'distance_m' => 1000.0, 'moving_time_s' => 300, 'avg_speed_mps' => 1000 / 300, 'avg_gap_speed_mps' => 1000 / 290]);
    Lap::factory()->for($run)->create(['lap_index' => 1, 'distance_m' => 10000.0, 'moving_time_s' => 3000, 'avg_speed_mps' => 10000 / 3000]);
    foreach ([[0, 600], [1, 1800], [2, 600]] as [$i, $s]) {
        ActivityZoneTime::factory()->for($run)->create(['model' => 'hr', 'zone_index' => $i, 'zone_name' => 'Z'.($i + 1), 'seconds' => $s]);
    }
    SessionRpe::factory()->for($run)->create(['rpe' => 6, 'note' => 'synthetic']);
    JournalEntry::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'type' => 'note', 'note' => 'synthetic day note']);
    // best efforts: this run's 5k is the second fastest on file
    BestEffort::factory()->for($run)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1500, 'pr_rank' => 2]);
    BestEffort::factory()->for($prev)->create(['name' => '5k', 'distance_m' => 5000.0, 'elapsed_time_s' => 1450]);

    $res = $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$run->id}")->assertOk()->json();
    $card = collect($this->getJson('/api/v1/training/activities')->json('activities'))->firstWhere('id', $run->id);

    foreach (['distance_m', 'moving_time_s', 'pace_s_per_km', 'gap_s_per_km', 'elevation_gain_m', 'load', 'not_applicable'] as $k) {
        expect($res['activity'][$k])->toEqual($card[$k]);
    }
    expect($res['metrics']['load_source'])->toBe('hrtss')
        ->and($res['metrics']['load_basis'])->toContain('heart-rate')
        ->and($res['metrics']['elevation_per_km'])->toEqual(10.0)
        ->and($res['splits'][0]['pace_s_per_km'])->toEqual(300.0)
        ->and($res['splits'][0]['gap_s_per_km'])->toEqual(290.0)
        ->and($res['laps'][0]['pace_s_per_km'])->toEqual(300.0)
        ->and($res['best_efforts'][0])->toMatchArray(['name' => '5k', 'pr_rank' => 2, 'rank' => 2, 'of' => 2, 'is_best' => false])
        ->and($res['zones']['hr']['valid_from'])->toBe('2026-01-01') // the set in force on the run's date
        ->and($res['zones']['hr']['zones'][1]['lo'])->toBe(130)
        ->and($res['zones']['hr']['zones'][1]['seconds'])->toEqual(1800.0)
        ->and($res['zones']['hr']['zones'][1]['share_pct'])->toEqual(60.0)
        ->and($res['zones']['hr']['zones'][3]['seconds'])->toEqual(0.0) // zone time on file: a real zero
        ->and($res['zones']['pace']['available'])->toBeFalse()
        ->and($res['zones']['pace']['reason'])->toBe('no_zones_configured')
        ->and($res['route']['track'])->toHaveCount(5)
        ->and($res['route']['bounds'])->toHaveCount(4)
        ->and($res['rpe'])->toMatchArray(['value' => 6, 'source' => 'session', 'note' => 'synthetic', 'srpe_load' => 300.0])
        ->and($res['day']['journal'][0]['note'])->toBe('synthetic day note')
        ->and($res['neighbours'])->toBe(['prev_id' => $prev->id, 'next_id' => $next->id])
        ->and($res['streams']['available'])->toBeFalse()
        ->and($res['spike']['distance']['ratio'])->toEqual(1.0)
        ->and($res['spike']['distance']['max30_date'])->toBe('2026-06-08');
});

it('lists what was written that day under an injury or an illness, each row with its record\'s name', function () {
    $run = F::run($this->user, '2026-06-10');
    $knee = JournalEntry::factory()->for($this->user)->injury()->create(['local_date' => '2026-06-08', 'area' => 'knee', 'side' => 'left', 'label' => 'Knee, outside']);
    $cold = JournalEntry::factory()->for($this->user)->illness()->create(['local_date' => '2026-06-09', 'label' => 'Cold']);
    JournalFollowup::factory()->for($knee)->create(['local_date' => '2026-06-09', 'rating' => 6]); // the day before
    $first = JournalFollowup::factory()->for($knee)->create(['local_date' => '2026-06-10', 'rating' => 4, 'training' => 'shortened', 'note' => 'Cut the run short.']);
    $second = JournalFollowup::factory()->for($cold)->create(['local_date' => '2026-06-10', 'rating' => null, 'symptoms' => ['throat', 'cough'], 'note' => null]);
    $closing = JournalFollowup::factory()->for($cold)->closed()->create(['local_date' => '2026-06-10', 'note' => 'Gone by the evening.']);
    $theirs = JournalEntry::factory()->for(F::user())->injury()->create(['local_date' => '2026-06-10']);
    JournalFollowup::factory()->for($theirs)->create(['local_date' => '2026-06-10']);

    $day = $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$run->id}")->assertOk()->json('day');

    expect($day['followups'])->toBe([
        ['id' => $first->id, 'entry_id' => $knee->id, 'type' => 'injury', 'area' => 'knee', 'side' => 'left', 'label' => 'Knee, outside',
            'kind' => 'log', 'rating' => 4, 'training' => 'shortened', 'symptoms' => [], 'note' => 'Cut the run short.'],
        ['id' => $second->id, 'entry_id' => $cold->id, 'type' => 'illness', 'area' => null, 'side' => null, 'label' => 'Cold',
            'kind' => 'log', 'rating' => null, 'training' => null, 'symptoms' => ['throat', 'cough'], 'note' => null],
        ['id' => $closing->id, 'entry_id' => $cold->id, 'type' => 'illness', 'area' => null, 'side' => null, 'label' => 'Cold',
            'kind' => 'closed', 'rating' => null, 'training' => null, 'symptoms' => [], 'note' => 'Gone by the evening.'],
    ])
        // the entries themselves began on other days
        ->and($day['journal'])->toBe([]);

    // a day nothing was written for has the key, empty
    $quiet = F::run($this->user, '2026-06-12');
    expect($this->getJson("/api/v1/training/activities/{$quiet->id}")->json('day.followups'))->toBe([]);
});

it('says whether this install has a basemap to draw a route on', function () {
    $gym = F::gym($this->user, '2026-06-11');
    $root = sys_get_temp_dir().'/mp-basemap-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($root);
    config(['maps.basemap_root' => $root]);

    try {
        expect($this->actingAs($this->user)->getJson("/api/v1/training/activities/{$gym->id}")->assertOk()->json('route.basemap'))->toBeFalse();

        file_put_contents($root.'/basemap.pmtiles', 'synthetic bytes, not a map');

        expect($this->getJson("/api/v1/training/activities/{$gym->id}")->assertOk()->json('route.basemap'))->toBeTrue();
    } finally {
        File::deleteDirectory($root);
    }
});

it('blanks what a gym session does not have and leaves the rest missing, not zero', function () {
    $gym = F::gym($this->user, '2026-06-11');

    $res = $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$gym->id}")->assertOk()->json();

    expect($res['not_applicable'])->toBe(['distance', 'pace', 'gap', 'elevation', 'decoupling', 'span'])
        ->and($res['activity']['distance_m'])->toBeNull()
        ->and($res['metrics']['gap_s_per_km'])->toBeNull()
        ->and($res['metrics']['elevation_per_km'])->toBeNull()
        ->and($res['zones']['pace']['applies'])->toBeFalse()
        ->and($res['zones']['pace']['reason'])->toBe('not_on_foot')
        ->and($res['spike'])->toBeNull()
        ->and($res['route']['track'])->toBeNull()
        ->and($res['route']['reason'])->toBe('derive_pending')
        ->and($res['rpe']['rated'])->toBeFalse();
});

it('cuts the stream into chart bins with the HR zone per bin and pace on foot only', function () {
    F::hrZones($this->user, '2026-01-01', 130);
    $run = F::run($this->user, '2026-06-10');
    trainingStreamFile($this->raw, $run, 3000);

    $detail = $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$run->id}")->assertOk()->json('streams');
    expect($detail)->toMatchArray(['available' => true, 'source_samples' => 3000]);

    $s = $this->getJson("/api/v1/training/activities/{$run->id}/streams?points=100")->assertOk()->json();
    expect($s['available'])->toBeTrue()
        ->and($s['points'])->toBe(100)
        ->and($s['source_samples'])->toBe(3000)
        ->and($s['series']['time_s'])->toHaveCount(100)
        ->and($s['series']['pace_s_per_km'][0])->toEqual(333.3)
        ->and($s['series']['gap_s_per_km'][0])->toEqual(333.3)
        ->and($s['series']['hr_zone'][0])->toBe(0)   // 125 bpm, under 130
        ->and($s['series']['hr_zone'][99])->toBe(2)  // 155 bpm, 150-165
        ->and($s['series']['watts'])->toBeNull()     // not recorded: null as a channel
        ->and($s['series']['latlng'][0])->toEqual([0.0, -30.0])
        ->and($s['cadence_steps_factor'])->toBe(2)
        ->and($s['zones']['valid_from'])->toBe('2026-01-01');

    // too many points asked: clamped and named
    expect($this->getJson("/api/v1/training/activities/{$run->id}/streams?points=99999")->json('unreadable'))->toBe(['points']);
});

it('has no pace on a stream off foot, and says why a stream is missing', function () {
    $ride = F::run($this->user, '2026-06-10', ['sport_type' => 'Ride']);
    trainingStreamFile($this->raw, $ride, 500, false);
    $none = F::run($this->user, '2026-06-11', ['streams_synced_at' => null]);

    $s = $this->actingAs($this->user)->getJson("/api/v1/training/activities/{$ride->id}/streams")->assertOk()->json();
    expect($s['series']['pace_s_per_km'])->toBeNull()
        ->and($s['series']['hr'])->toBeNull()
        ->and($s['series']['velocity_mps'][0])->toEqual(3.0)
        ->and($s['points'])->toBe(500);

    $missing = $this->getJson("/api/v1/training/activities/{$none->id}/streams")->assertOk()->json();
    expect($missing['available'])->toBeFalse()->and($missing['reason'])->toBe('not_synced')->and($missing['series'])->toBeNull();
});
