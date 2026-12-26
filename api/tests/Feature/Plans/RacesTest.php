<?php

use App\Models\Race;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Races added and edited on Season (/api/v1/plan/races): the list with every field, a create that
| is idempotent by the race itself, edits field by field (409 when `updated_at` is stale), a
| delete that leaves the plan and the result standing; nulls stay null, units are SI, the slug
| never changes, a request never reaches another user's race or the result link, and what was
| written is what Season, Records, Today and the coach's profile tool read. Synthetic races only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

/** The row as stored, read past every scope. */
function raceRow(int $id): ?object
{
    return DB::table('races')->where('id', $id)->first();
}

it('lists every race of the caller with all its fields, the cancelled and the old ones too', function () {
    $old = Race::factory()->for($this->user)->create(['local_date' => '2024-05-12', 'name' => 'Synthetic 10K', 'status' => 'done',
        'goal_time_s' => 2700, 'goal_note' => 'Under 45.', 'notes' => 'Flat course.']);
    $off = Race::factory()->for($this->user)->create(['local_date' => '2026-08-02', 'name' => 'Synthetic Trail', 'status' => 'cancelled', 'priority' => null]);
    $yard = Race::factory()->for($this->user)->backyard()->create(['local_date' => '2026-09-05']);
    $plan = TrainingPlan::factory()->for($this->user)->create(['race_id' => $yard->id, 'title' => 'Synthetic block']);
    Race::factory()->for(F::user())->create(['name' => 'Not mine']);

    $res = $this->actingAs($this->user)->getJson('/api/v1/plan/races')->assertOk()->json();

    expect($res['today'])->toBe(F::TODAY)
        ->and($res['count'])->toBe(3)
        ->and(array_column($res['races'], 'id'))->toBe([$old->id, $off->id, $yard->id])
        ->and($res['vocab'])->toBe(['priorities' => ['A', 'B', 'C'], 'statuses' => ['planned', 'done', 'dnf', 'dns', 'cancelled'], 'formats' => ['backyard']])
        ->and($res['races'][0])->toMatchArray(['slug' => $old->slug, 'name' => 'Synthetic 10K', 'date' => '2024-05-12', 'start_time' => '09:00',
            'sport_type' => 'Run', 'format' => null, 'distance_m' => 21097.5, 'elevation_gain_m' => 80, 'lap_distance_m' => null,
            'goal_laps' => null, 'goal_time_s' => 2700, 'goal_note' => 'Under 45.', 'priority' => 'A', 'status' => 'done',
            'notes' => 'Flat course.', 'result_activity_id' => null, 'plans' => []])
        ->and($res['races'][1])->toMatchArray(['status' => 'cancelled', 'priority' => null])
        ->and($res['races'][2])->toMatchArray(['format' => 'backyard', 'lap_distance_m' => 6706, 'goal_laps' => 20,
            'plans' => [['id' => $plan->id, 'title' => 'Synthetic block']]])
        ->and($res['races'][0]['updated_at'])->toBe($old->updated_at->toIso8601String());
});

it('creates a race from a name and a date alone: everything else stays null, the status is planned', function () {
    $made = $this->actingAs($this->user)->postJson('/api/v1/plan/races', ['name' => '  Šumski polumaraton ', 'date' => '2026-10-11'])
        ->assertCreated()->assertJsonPath('replayed', false)->json('race');

    expect($made)->toMatchArray(['slug' => 'sumski-polumaraton-2026-10-11', 'name' => 'Šumski polumaraton', 'date' => '2026-10-11',
        'start_time' => null, 'sport_type' => null, 'format' => null, 'distance_m' => null, 'elevation_gain_m' => null,
        'lap_distance_m' => null, 'goal_laps' => null, 'goal_time_s' => null, 'goal_note' => null, 'priority' => null,
        'status' => 'planned', 'notes' => null, 'result_activity_id' => null, 'plans' => []]);
    $row = raceRow($made['id']);
    expect($row->user_id)->toBe($this->user->id)
        ->and($row->distance_m)->toBeNull()
        ->and($row->goal_time_s)->toBeNull()
        ->and($row->activity_id)->toBeNull()
        ->and($row->strava_activity_id)->toBeNull();
});

it('stores metres, seconds, the date as typed and the start time, and cleans the text', function () {
    $made = $this->actingAs($this->user)->postJson('/api/v1/plan/races', [
        'name' => "Synthetic\tMarathon\u{0}", 'date' => '2026-10-11', 'start_time' => '08:30', 'sport_type' => 'TrailRun',
        'distance_m' => 42194.99999999999, 'elevation_gain_m' => 0, 'goal_time_s' => 12600, 'goal_note' => "Ispod 3:30.\r\nBez žurbe.\u{7}",
        'priority' => 'A', 'status' => 'planned', 'notes' => " Ravna staza.\n\nStart u centru. ",
    ])->assertCreated()->json('race');

    expect($made)->toMatchArray(['name' => 'Synthetic Marathon', 'date' => '2026-10-11', 'start_time' => '08:30', 'sport_type' => 'TrailRun',
        'distance_m' => 42195, 'elevation_gain_m' => 0, 'goal_time_s' => 12600, 'goal_note' => "Ispod 3:30.\nBez žurbe.",
        'priority' => 'A', 'notes' => "Ravna staza.\n\nStart u centru."]);
    $row = raceRow($made['id']);
    expect($row->local_date)->toBe('2026-10-11')
        ->and($row->start_time)->toBe('08:30:00')
        ->and((float) $row->distance_m)->toBe(42195.0)
        // a climb of zero is a value, not a missing one
        ->and((float) $row->elevation_gain_m)->toBe(0.0);
});

it('keeps the date a local date in a time zone far from UTC', function () {
    $user = F::user(['timezone' => 'Pacific/Auckland']);
    $made = $this->actingAs($user)->postJson('/api/v1/plan/races', ['name' => 'Synthetic 5K', 'date' => '2026-06-18'])->assertCreated()->json('race');

    expect($made['date'])->toBe('2026-06-18')->and(raceRow($made['id'])->local_date)->toBe('2026-06-18');
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['date' => '2026-06-19'])->assertOk()->assertJsonPath('race.date', '2026-06-19');
    expect(raceRow($made['id'])->local_date)->toBe('2026-06-19');
});

it('creates a backyard race with its lap and goal laps, and refuses laps on a normal race', function () {
    $this->actingAs($this->user);
    $made = $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic Backyard', 'date' => '2026-09-05', 'format' => 'backyard',
        'lap_distance_m' => 6706, 'goal_laps' => 24])->assertCreated()->json('race');
    expect($made)->toMatchArray(['format' => 'backyard', 'lap_distance_m' => 6706, 'goal_laps' => 24, 'distance_m' => null]);

    $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic Half', 'date' => '2026-09-06', 'goal_laps' => 3])
        ->assertStatus(422)->assertJsonPath('errors.goal_laps', ['backyard_only']);
    $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic Half', 'date' => '2026-09-06', 'format' => null, 'lap_distance_m' => 400])
        ->assertStatus(422)->assertJsonPath('errors.lap_distance_m', ['backyard_only']);

    // made a normal race, it keeps no laps; made a backyard again, they are not back
    $plain = $this->patchJson("/api/v1/plan/races/{$made['id']}", ['format' => null, 'distance_m' => 100000])->assertOk()->json('race');
    expect($plain)->toMatchArray(['format' => null, 'lap_distance_m' => null, 'goal_laps' => null, 'distance_m' => 100000]);
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['goal_laps' => 10])->assertStatus(422)->assertJsonPath('errors.goal_laps', ['backyard_only']);
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['format' => 'backyard', 'goal_laps' => 10])->assertOk()
        ->assertJsonPath('race.goal_laps', 10)->assertJsonPath('race.lap_distance_m', null);
});

it('keeps a goal time only on a race with a predictable finish', function () {
    $race = Race::factory()->for($this->user)->create(['name' => 'Synthetic Half', 'goal_time_s' => 5850]);
    $this->actingAs($this->user);

    // made a backyard, the goal time goes; on a backyard it cannot be set
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['format' => 'backyard', 'lap_distance_m' => 6706])->assertOk()
        ->assertJsonPath('race.format', 'backyard')->assertJsonPath('race.goal_time_s', null)->assertJsonPath('race.distance_m', 21097.5);
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['goal_time_s' => 3600])->assertStatus(422)->assertJsonPath('errors.goal_time_s', ['not_backyard']);
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['format' => 'backyard', 'goal_time_s' => 3600])->assertStatus(422)->assertJsonPath('errors.goal_time_s', ['not_backyard']);
    expect(raceRow($race->id)->goal_time_s)->toBeNull();

    // a normal race again may have one, in the same write
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['format' => null, 'goal_time_s' => 5700])->assertOk()
        ->assertJsonPath('race.goal_time_s', 5700)->assertJsonPath('race.lap_distance_m', null);

    // a backyard on file with a goal time (an imported one) keeps it through an edit of something else
    $imported = Race::factory()->for($this->user)->backyard()->create(['goal_time_s' => 86400]);
    $this->patchJson("/api/v1/plan/races/{$imported->id}", ['notes' => 'Synthetic notes.'])->assertOk()->assertJsonPath('race.goal_time_s', 86400);
    $this->patchJson("/api/v1/plan/races/{$imported->id}", ['goal_time_s' => null])->assertOk()->assertJsonPath('race.goal_time_s', null);
});

it('answers the same race again with the row it made, and gives a different race of the same name and day its own slug', function () {
    $this->actingAs($this->user);
    $body = ['name' => 'Synthetic Meeting', 'date' => '2026-07-04', 'distance_m' => 800, 'priority' => 'C'];
    $first = $this->postJson('/api/v1/plan/races', $body)->assertCreated()->json('race');

    // sent again (an outbox unsure of its first try), also with the defaults spelled out
    $this->postJson('/api/v1/plan/races', $body)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('race.id', $first['id']);
    $this->postJson('/api/v1/plan/races', $body + ['status' => 'planned', 'notes' => null, 'start_time' => null])
        ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('race.id', $first['id']);
    expect(Race::forUser($this->user)->count())->toBe(1);

    $second = $this->postJson('/api/v1/plan/races', ['distance_m' => 1500] + $body)->assertCreated()->json('race');
    expect($second['id'])->not->toBe($first['id'])
        ->and($first['slug'])->toBe('synthetic-meeting-2026-07-04')
        ->and($second['slug'])->toBe('synthetic-meeting-2026-07-04-2');
    $this->postJson('/api/v1/plan/races', ['distance_m' => 1500] + $body)->assertOk()->assertJsonPath('race.id', $second['id']);

    // another user's race of the same name and day neither blocks nor answers
    $other = F::user();
    $theirs = $this->actingAs($other)->postJson('/api/v1/plan/races', $body)->assertCreated()->json('race');
    expect($theirs['slug'])->toBe($first['slug'])->and($theirs['id'])->not->toBe($first['id']);
});

it('refuses one more race of a name and day once twenty share them', function () {
    $this->actingAs($this->user);
    $body = ['name' => 'Synthetic Meeting', 'date' => '2026-07-04'];
    foreach (range(1, 20) as $n) {
        $this->postJson('/api/v1/plan/races', $body + ['distance_m' => 100 * $n])->assertCreated();
    }

    $this->postJson('/api/v1/plan/races', $body + ['distance_m' => 2100])->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->assertJsonPath('errors.name', ['taken']);
    expect(Race::forUser($this->user)->count())->toBe(20)
        ->and(Race::forUser($this->user)->orderByDesc('id')->value('slug'))->toBe('synthetic-meeting-2026-07-04-20');
    // one of the twenty again is still the same race
    $this->postJson('/api/v1/plan/races', $body + ['distance_m' => 700])->assertOk()->assertJsonPath('replayed', true);
});

it('makes a slug that fits the column from any name', function () {
    $this->actingAs($this->user);
    $long = $this->postJson('/api/v1/plan/races', ['name' => str_repeat('Synthetic ultra ', 15).'end', 'date' => '2026-07-04'])->assertCreated()->json('race');
    $glyphs = $this->postJson('/api/v1/plan/races', ['name' => '★ ☆ ★', 'date' => '2026-07-04'])->assertCreated()->json('race');

    expect(strlen($long['slug']))->toBeLessThanOrEqual(96)
        ->and($long['slug'])->toEndWith('-2026-07-04')
        ->and($glyphs['slug'])->toBe('race-2026-07-04')
        ->and($glyphs['name'])->toBe('★ ☆ ★');
});

it('refuses with a code per field what the database would refuse, and writes nothing', function (array $body, string $field, string $code) {
    $this->actingAs($this->user)->postJson('/api/v1/plan/races', $body + ['name' => 'Synthetic Half', 'date' => '2026-10-11'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid')->assertJsonPath("errors.{$field}.0", $code);
    expect(Race::forUser($this->user)->count())->toBe(0);

    // the same body as an edit is refused the same way and leaves the row as it was
    $race = Race::factory()->for($this->user)->backyard()->create(['name' => 'Synthetic Backyard']);
    $before = (array) raceRow($race->id);
    $this->patchJson("/api/v1/plan/races/{$race->id}", $body)->assertStatus(422)->assertJsonPath("errors.{$field}.0", $code);
    expect((array) raceRow($race->id))->toBe($before);
})->with([
    'no name' => [['name' => null], 'name', 'required'],
    'a blank name' => [['name' => '   '], 'name', 'required'],
    'a name of control characters' => [['name' => "\u{1}\u{2}"], 'name', 'required'],
    'a name too long' => [['name' => str_repeat('a', 256)], 'name', 'max'],
    'a name that is a list' => [['name' => ['a']], 'name', 'string'],
    'no date' => [['date' => null], 'date', 'required'],
    'a date that does not exist' => [['date' => '2026-02-30'], 'date', 'date_format'],
    'a date with a time' => [['date' => '2026-10-11T08:00:00Z'], 'date', 'date_format'],
    'the year zero' => [['date' => '0000-01-01'], 'date', 'after_or_equal'],
    'a date centuries ahead' => [['date' => '9999-12-31'], 'date', 'before_or_equal'],
    'a start time past midnight' => [['start_time' => '24:00'], 'start_time', 'regex'],
    'a start time with seconds' => [['start_time' => '08:30:00'], 'start_time', 'regex'],
    'a sport with a space' => [['sport_type' => 'Trail Run'], 'sport_type', 'regex'],
    'a goal time on a backyard' => [['format' => 'backyard', 'goal_time_s' => 3600], 'goal_time_s', 'not_backyard'],
    'an unknown format' => [['format' => 'relay'], 'format', 'in'],
    'a distance of zero' => [['distance_m' => 0], 'distance_m', 'min'],
    'a distance that rounds to zero' => [['distance_m' => 0.0004], 'distance_m', 'min'],
    'a negative distance' => [['distance_m' => -5], 'distance_m', 'min'],
    'a distance in words' => [['distance_m' => 'far'], 'distance_m', 'numeric'],
    'a distance past the limit' => [['distance_m' => 1e9], 'distance_m', 'max'],
    'a negative climb' => [['elevation_gain_m' => -1], 'elevation_gain_m', 'min'],
    'a lap of zero' => [['format' => 'backyard', 'lap_distance_m' => 0], 'lap_distance_m', 'min'],
    'a lap under a metre' => [['format' => 'backyard', 'lap_distance_m' => 0.4], 'lap_distance_m', 'min'],
    'half a lap as the goal' => [['format' => 'backyard', 'goal_laps' => 2.5], 'goal_laps', 'integer'],
    'no laps as the goal' => [['format' => 'backyard', 'goal_laps' => 0], 'goal_laps', 'min'],
    'a goal time of zero' => [['goal_time_s' => 0], 'goal_time_s', 'min'],
    'a goal time past the integer column' => [['goal_time_s' => 3_000_000_000], 'goal_time_s', 'max'],
    'a goal time as text' => [['goal_time_s' => '1:37:30'], 'goal_time_s', 'integer'],
    'a goal note too long' => [['goal_note' => str_repeat('g', 2001)], 'goal_note', 'max'],
    'a lower-case priority' => [['priority' => 'a'], 'priority', 'in'],
    'an unknown priority' => [['priority' => 'D'], 'priority', 'in'],
    'an unknown status' => [['status' => 'finished'], 'status', 'in'],
    'no status' => [['status' => null], 'status', 'required'],
    'notes too long' => [['notes' => str_repeat('n', 5001)], 'notes', 'max'],
]);

it('edits field by field: a key sent is written, null clears it, a key not sent is left alone, and the slug stays', function () {
    $race = Race::factory()->for($this->user)->create(['slug' => 'synthetic-half-2026-10-11', 'name' => 'Synthetic Half', 'local_date' => '2026-10-11',
        'goal_time_s' => 5850, 'goal_note' => 'Under 1:37:30.', 'notes' => 'Synthetic notes.']);
    $this->actingAs($this->user);

    $one = $this->patchJson("/api/v1/plan/races/{$race->id}", ['goal_time_s' => 5700])->assertOk()->assertJsonPath('replayed', false)->json('race');
    expect($one)->toMatchArray(['goal_time_s' => 5700, 'goal_note' => 'Under 1:37:30.', 'name' => 'Synthetic Half', 'date' => '2026-10-11',
        'distance_m' => 21097.5, 'priority' => 'A', 'start_time' => '09:00']);

    $two = $this->patchJson("/api/v1/plan/races/{$race->id}", ['name' => 'Synthetic Half Marathon', 'date' => '2026-10-18', 'start_time' => null,
        'distance_m' => null, 'elevation_gain_m' => null, 'goal_time_s' => null, 'goal_note' => '  ', 'priority' => null, 'sport_type' => null,
        'notes' => null, 'status' => 'dns'])->assertOk()->json('race');
    expect($two)->toMatchArray(['slug' => 'synthetic-half-2026-10-11', 'name' => 'Synthetic Half Marathon', 'date' => '2026-10-18',
        'start_time' => null, 'distance_m' => null, 'elevation_gain_m' => null, 'goal_time_s' => null, 'goal_note' => null,
        'priority' => null, 'sport_type' => null, 'notes' => null, 'status' => 'dns']);
    $row = raceRow($race->id);
    expect($row->distance_m)->toBeNull()->and($row->goal_time_s)->toBeNull()->and($row->priority)->toBeNull()->and($row->start_time)->toBeNull();
});

it('refuses an edit made against an older state with 409 and the row as it is now, and writes nothing for the same values again', function () {
    $race = Race::factory()->for($this->user)->create(['name' => 'Synthetic Half', 'goal_time_s' => 5850]);
    $this->actingAs($this->user);
    $read = $this->getJson('/api/v1/plan/races')->json('races.0.updated_at');

    $this->travel(90)->seconds();
    $same = $this->patchJson("/api/v1/plan/races/{$race->id}", ['goal_time_s' => 5850, 'name' => 'Synthetic Half', 'start_time' => '09:00',
        'distance_m' => 21097.5, 'updated_at' => $read])->assertOk()->json('race');
    expect($same['updated_at'])->toBe($read);

    $edited = $this->patchJson("/api/v1/plan/races/{$race->id}", ['goal_time_s' => 5700, 'updated_at' => $read])->assertOk()->json('race');
    expect($edited['updated_at'])->not->toBe($read);

    $this->patchJson("/api/v1/plan/races/{$race->id}", ['name' => 'Stale name', 'updated_at' => $read])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.name', 'Synthetic Half')->assertJsonPath('current.goal_time_s', 5700)
        ->assertJsonPath('current.updated_at', $edited['updated_at']);
    expect(raceRow($race->id)->name)->toBe('Synthetic Half');

    $this->patchJson("/api/v1/plan/races/{$race->id}", ['name' => 'x', 'updated_at' => 'not a time'])->assertStatus(422)->assertJsonPath('errors.updated_at.0', 'date');
    // without updated_at the fields sent win
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['name' => 'Unchecked name'])->assertOk()->assertJsonPath('race.name', 'Unchecked name');
});

it('never lets a request choose the owner, the slug or the result', function () {
    $other = F::user();
    $theirRun = F::run($other, '2026-06-10');
    $myRun = F::run($this->user, '2026-06-10');
    $this->actingAs($this->user);

    $made = $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic 10K', 'date' => '2026-06-10', 'user_id' => $other->id, 'id' => 999_999,
        'slug' => 'chosen', 'activity_id' => $theirRun->id, 'result_activity_id' => $theirRun->id, 'strava_activity_id' => 42])->assertCreated()->json('race');
    $row = raceRow($made['id']);
    expect($row->user_id)->toBe($this->user->id)
        ->and($made['id'])->not->toBe(999_999)
        ->and($row->slug)->toBe('synthetic-10k-2026-06-10')
        ->and($row->activity_id)->toBeNull()
        ->and($row->strava_activity_id)->toBeNull();

    // a result the importer linked survives an edit that tries to move it
    DB::table('races')->where('id', $made['id'])->update(['activity_id' => $myRun->id]);
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['status' => 'done', 'user_id' => $other->id, 'slug' => 'moved', 'activity_id' => null,
        'result_activity_id' => $theirRun->id])->assertOk()->assertJsonPath('race.result_activity_id', $myRun->id)->assertJsonPath('race.slug', 'synthetic-10k-2026-06-10');
    expect(raceRow($made['id'])->user_id)->toBe($this->user->id)->and(raceRow($made['id'])->activity_id)->toBe($myRun->id);
});

it('gives another user\'s race a 404 that changes nothing, and an id that is not digits no route', function () {
    $theirs = Race::factory()->for(F::user())->create(['name' => 'Theirs']);
    $before = (array) raceRow($theirs->id);
    $this->actingAs($this->user);

    $this->patchJson("/api/v1/plan/races/{$theirs->id}", ['name' => 'Mine'])->assertNotFound();
    $this->deleteJson("/api/v1/plan/races/{$theirs->id}")->assertNotFound();
    $this->patchJson('/api/v1/plan/races/abc', ['name' => 'Mine'])->assertNotFound();
    $this->deleteJson("/api/v1/plan/races/{$theirs->id}%20or%201=1")->assertNotFound();
    $this->deleteJson('/api/v1/plan/races/9999999999999999999')->assertNotFound();
    expect($this->getJson('/api/v1/plan/races')->json('races'))->toBe([])
        ->and((array) raceRow($theirs->id))->toBe($before);
});

it('refuses a guest on every route', function () {
    $race = Race::factory()->for($this->user)->create();

    $this->getJson('/api/v1/plan/races')->assertUnauthorized();
    $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic 5K', 'date' => '2026-07-04'])->assertUnauthorized();
    $this->patchJson("/api/v1/plan/races/{$race->id}", ['name' => 'x'])->assertUnauthorized();
    $this->deleteJson("/api/v1/plan/races/{$race->id}")->assertUnauthorized();
    expect(DB::table('races')->count())->toBe(1)->and(raceRow($race->id)->name)->toBe('Synthetic Half Marathon');
});

it('deletes a race and leaves the plan that named it standing without a goal race', function () {
    $block = PlanFixture::block($this->user);
    $other = Race::factory()->for($this->user)->create(['local_date' => '2026-09-20', 'priority' => 'B', 'name' => 'Synthetic B race']);
    $this->actingAs($this->user);
    expect($this->getJson('/api/v1/plan/season')->json('goal_race.source'))->toBe('plan');

    $this->deleteJson("/api/v1/plan/races/{$block['race']->id}")->assertOk()->assertExactJson(['deleted' => $block['race']->id, 'plans_unlinked' => 1]);

    expect(raceRow($block['race']->id))->toBeNull()
        ->and(DB::table('training_plans')->where('id', $block['plan']->id)->value('race_id'))->toBeNull()
        ->and(DB::table('plan_sessions')->where('training_plan_id', $block['plan']->id)->count())->toBe(count($block['s']));

    $plan = $this->getJson('/api/v1/plan')->assertOk()->json();
    expect($plan['plan']['id'])->toBe($block['plan']->id)->and($plan['goal_race'])->toBeNull()->and($plan['goal_race_note'])->toBe('no_goal_race');
    // the season falls back to the next race on file
    $season = $this->getJson('/api/v1/plan/season')->assertOk()->json();
    expect($season['goal_race'])->toMatchArray(['id' => $other->id, 'source' => 'next_race'])
        ->and(array_column($season['races'], 'id'))->toBe([$other->id]);
    $this->getJson('/api/v1/training/records')->assertOk()->assertJsonCount(1, 'races.upcoming');
    $this->deleteJson("/api/v1/plan/races/{$block['race']->id}")->assertNotFound();
});

it('deletes a race that has a result: the activity stays, Records no longer lists the race', function () {
    $run = F::run($this->user, '2026-05-10', ['distance_m' => 10000.0]);
    $race = Race::factory()->for($this->user)->create(['local_date' => '2026-05-10', 'name' => 'Synthetic 10K', 'status' => 'done',
        'activity_id' => $run->id, 'distance_m' => 10000.0]);
    $this->actingAs($this->user);
    expect($this->getJson('/api/v1/plan/races')->json('races.0.result_activity_id'))->toBe($run->id)
        ->and($this->getJson('/api/v1/training/records')->json('races.past.0.result.activity_id'))->toBe($run->id);

    $this->deleteJson("/api/v1/plan/races/{$race->id}")->assertOk()->assertJsonPath('plans_unlinked', 0);

    expect(DB::table('activities')->where('id', $run->id)->exists())->toBeTrue();
    $this->getJson('/api/v1/training/records')->assertOk()->assertJsonCount(0, 'races.past');
});

it('writes what Season, Records, Today and the coach\'s profile tool read', function () {
    $this->actingAs($this->user);
    $made = $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic Autumn Half', 'date' => '2026-10-11', 'start_time' => '10:00',
        'sport_type' => 'Run', 'distance_m' => 21097.5, 'elevation_gain_m' => 120, 'goal_time_s' => 5850, 'goal_note' => 'Under 1:37:30.',
        'priority' => 'A', 'notes' => 'Synthetic notes.'])->assertCreated()->json('race');
    $yard = $this->postJson('/api/v1/plan/races', ['name' => 'Synthetic Backyard', 'date' => '2026-08-01', 'format' => 'backyard',
        'lap_distance_m' => 6706, 'goal_laps' => 12, 'priority' => 'C'])->assertCreated()->json('race');

    $season = $this->getJson('/api/v1/plan/season')->assertOk()->json();
    $inSeason = collect($season['races'])->keyBy('id');
    expect($season['goal_race'])->toMatchArray(['id' => $made['id'], 'source' => 'next_race', 'days_until' => 116])
        ->and($inSeason[$made['id']])->toMatchArray(['name' => 'Synthetic Autumn Half', 'date' => '2026-10-11', 'start_time' => '10:00',
            'priority' => 'A', 'distance_m' => 21097.5, 'elevation_gain_m' => 120, 'goal_time_s' => 5850, 'predictable' => true, 'is_goal' => true])
        ->and($inSeason[$yard['id']])->toMatchArray(['format' => 'backyard', 'predictable' => false, 'prediction' => null]);

    $records = $this->getJson('/api/v1/training/records')->assertOk()->json('races.upcoming');
    expect(array_column($records, 'id'))->toBe([$yard['id'], $made['id']])
        ->and($records[1])->toMatchArray(['slug' => $made['slug'], 'goal_time_s' => 5850, 'goal_note' => 'Under 1:37:30.', 'distance_m' => 21097.5])
        ->and($records[0])->toMatchArray(['lap_distance_m' => 6706, 'goal_laps' => 12, 'predictable' => false]);

    expect($this->getJson('/api/v1/training/today')->assertOk()->json('next_race'))->toMatchArray(['id' => $made['id'], 'priority' => 'A', 'days_until' => 116]);

    $tool = collect(McpFixture::read(McpFixture::token($this->user), 'athlete_profile')['races'])->keyBy('id');
    expect($tool[$made['id']])->toMatchArray(['name' => 'Synthetic Autumn Half', 'date' => '2026-10-11', 'start_time' => '10:00', 'sport_type' => 'Run',
        'distance_m' => 21097.5, 'elevation_gain_m' => 120, 'goal_time_s' => 5850, 'goal_note' => 'Under 1:37:30.', 'priority' => 'A',
        'status' => 'planned', 'notes' => 'Synthetic notes.', 'predictable_finish' => true, 'result_activity_id' => null])
        ->and($tool[$yard['id']])->toMatchArray(['format' => 'backyard', 'predictable_finish' => false, 'lap_distance_m' => 6706, 'goal_laps' => 12]);

    // cancelled, it leaves Season and Today, stays on file for the coach and the list, and comes back
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['status' => 'cancelled'])->assertOk();
    expect(array_column($this->getJson('/api/v1/plan/season')->json('races'), 'id'))->toBe([$yard['id']])
        ->and($this->getJson('/api/v1/training/today')->json('next_race.id'))->toBe($yard['id'])
        ->and(array_column($this->getJson('/api/v1/plan/races')->json('races'), 'status'))->toBe(['planned', 'cancelled']);
    $this->patchJson("/api/v1/plan/races/{$made['id']}", ['status' => 'planned'])->assertOk();
    expect($this->getJson('/api/v1/training/today')->json('next_race.id'))->toBe($made['id']);
});
