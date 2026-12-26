<?php

use App\Domain\Training\Derive\Deriver;
use App\Domain\Training\Derive\TrainingProfiles;
use App\Domain\Training\Payloads\ZoneSets;
use App\Jobs\DeriveActivityJob;
use App\Models\Activity;
use App\Models\ActivityZoneTime;
use App\Models\AthleteProfile;
use App\Models\DailyLoad;
use App\Models\HrZone;
use App\Models\PaceZone;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\HrZoneFactory;
use Database\Factories\PaceZoneFactory;
use Illuminate\Bus\Dispatcher;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Derive\DeriveFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Settings -> Profile and zones, the zone sets: PUT /api/v1/profile/zones/{hr|pace} writes a whole
| set of explicit bounds (a new one from today, or the one in force rewritten), DELETE removes a
| set that is not the only one. What is written is what ZoneSets, TrainingProfiles and the
| coach's athlete_profile tool read, and the activities the set judges are derived again.
| Synthetic athletes only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    Bus::fake();
});

/** @return list<array<string, mixed>> five heart-rate zones in the API's shape */
function zonesHr(array $starts = [0, 130, 150, 163, 176]): array
{
    $zones = [];
    foreach ($starts as $i => $lo) {
        $zones[] = ['lo' => $lo, 'hi' => $starts[$i + 1] ?? null];
    }

    return $zones;
}

/** @return list<array<string, mixed>> pace zones, slowest first, from the bounds between them (descending seconds) */
function zonesPace(array $bounds = [370, 315, 284, 262]): array
{
    $zones = [];
    for ($i = 0; $i <= count($bounds); $i++) {
        $zones[] = ['fast_s_per_km' => $bounds[$i] ?? null, 'slow_s_per_km' => $i === 0 ? null : $bounds[$i - 1]];
    }

    return $zones;
}

/** A user's stored sets: valid_from => [[low, high]...] by zone_index. */
function zonesStored(User $user, string $kind): array
{
    $out = [];
    $rows = $kind === 'hr' ? HrZone::forUser($user)->orderBy('valid_from')->orderBy('zone_index')->get() : PaceZone::forUser($user)->orderBy('valid_from')->orderBy('zone_index')->get();
    foreach ($rows as $row) {
        $out[$row->valid_from->format('Y-m-d')][] = $kind === 'hr' ? [$row->min_bpm, $row->max_bpm] : [$row->fast_s_per_km, $row->slow_s_per_km];
    }

    return $out;
}

it('dates the first set ever on today without an activity, whatever the mode, with the importer\'s names', function () {
    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => zonesHr()])->assertOk()->json();

    expect($out['zones']['hr']['valid_from'])->toBe(F::TODAY)
        ->and($out['zones']['hr']['sets'])->toBe([F::TODAY])
        ->and($out['zones']['hr']['zones'][0])->toBe(['zone_index' => 0, 'name' => 'Z1', 'label' => null, 'unit' => 'bpm', 'lo' => 0, 'hi' => 130])
        ->and($out['zones']['hr']['zones'][4])->toBe(['zone_index' => 4, 'name' => 'Z5', 'label' => null, 'unit' => 'bpm', 'lo' => 176, 'hi' => null])
        ->and($out['zones']['pace']['zones'])->toBe([])
        ->and($out['anchors']['hr_basis'])->toBe('explicit')
        ->and($out['rederive'])->toBe(['activities' => 0, 'queued' => false])
        ->and(zonesStored($this->user, 'hr'))->toBe([F::TODAY => [[0, 130], [130, 150], [150, 163], [163, 176], [176, null]]])
        ->and(HrZone::forUser($this->user)->pluck('user_id')->unique()->all())->toBe([$this->user->id]);
});

it('dates the first set on the earliest activity, deleted ones included, and derives everything again', function () {
    F::run($this->user, '2026-03-02')->delete();
    $runs = [F::run($this->user, '2026-04-10'), F::run($this->user, '2026-06-10')];

    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => zonesPace()])->assertOk()->json();

    expect($out['zones']['pace']['valid_from'])->toBe('2026-03-02')
        ->and($out['zones']['pace']['zones'][0])->toBe(['zone_index' => 0, 'name' => 'P1', 'label' => null, 'unit' => 's_per_km', 'fast_s_per_km' => 370, 'slow_s_per_km' => null])
        ->and($out['zones']['pace']['zones'][4]['fast_s_per_km'])->toBeNull()
        ->and($out['anchors']['pace_basis'])->toBe('explicit')
        ->and($out['rederive'])->toBe(['activities' => 2, 'queued' => true])
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(2);
    Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->map(fn (DeriveActivityJob $job) => $job->activityId)->sort()->values()->all() === [$runs[0]->id, $runs[1]->id]);
});

it('writes a new set from today and keeps the old one for the days before, deriving only today onward', function () {
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => '2026-01-01']);
    $old = F::run($this->user, '2026-06-01');
    $today = F::run($this->user, F::TODAY);

    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertOk()->json();

    expect($out['zones']['hr']['valid_from'])->toBe(F::TODAY)
        ->and($out['zones']['hr']['sets'])->toBe(['2026-01-01', F::TODAY])
        ->and($out['rederive'])->toBe(['activities' => 1, 'queued' => true])
        ->and(zonesStored($this->user, 'hr')['2026-01-01'])->toBe(HrZoneFactory::LADDER)
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->pluck('id')->all())->toBe([$today->id])
        ->and($old->fresh()->derived_at)->not->toBeNull();

    // the readers: yesterday by the old set, today by the new one
    $profiles = TrainingProfiles::for($this->user);
    expect($profiles->on('2026-06-16')->hrZones[0]->hi)->toBe(127.0)
        ->and($profiles->on(F::TODAY)->hrZones[0]->hi)->toBe(130.0)
        ->and($profiles->on(F::TODAY)->hrZones[4]->hi)->toBe(INF);
    $sets = UserScope::actingAs($this->user, fn () => ZoneSets::load());
    expect($sets->on('hr', '2026-06-16')['valid_from'])->toBe('2026-01-01')
        ->and($sets->on('hr', F::TODAY)['zones'][1])->toMatchArray(['lo' => 130, 'hi' => 150]);
});

it('rewrites the same day\'s set on a second save, with fewer zones too', function () {
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => '2026-01-01']);
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertOk();
    $ids = HrZone::forUser($this->user)->where('valid_from', F::TODAY)->orderBy('zone_index')->pluck('id')->all();

    $out = $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr([0, 140, 165])])->assertOk()->json();

    expect($out['zones']['hr']['sets'])->toBe(['2026-01-01', F::TODAY])
        ->and(zonesStored($this->user, 'hr')[F::TODAY])->toBe([[0, 140], [140, 165], [165, null]])
        // rows are updated in place, the surplus removed
        ->and(HrZone::forUser($this->user)->where('valid_from', F::TODAY)->orderBy('zone_index')->pluck('id')->all())->toBe(array_slice($ids, 0, 3));
});

it('rewrites the set in force in place on replace: the earliest set changes every activity', function () {
    PaceZone::factory()->count(5)->sequence(fn ($s) => PaceZoneFactory::ladder($s->index))->for($this->user)
        ->create(['valid_from' => '2026-01-01', 'pct_threshold_speed_min' => 70.0, 'pct_threshold_speed_max' => 80.0, 'label' => 'Staro']);
    F::run($this->user, '2025-12-20');
    F::run($this->user, '2026-06-01');

    $zones = zonesPace();
    $zones[1]['label'] = 'Izdržljivost';
    $zones[1]['name'] = 'E';
    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/pace', ['mode' => 'replace', 'zones' => $zones])->assertOk()->json();

    expect($out['zones']['pace']['sets'])->toBe(['2026-01-01'])
        ->and($out['rederive']['activities'])->toBe(2)
        ->and(zonesStored($this->user, 'pace'))->toEqual(['2026-01-01' => [[370, null], [315, 370], [284, 315], [262, 284], [null, 262]]])
        ->and($out['zones']['pace']['zones'][1])->toMatchArray(['name' => 'E', 'label' => 'Izdržljivost'])
        ->and($out['zones']['pace']['zones'][0])->toMatchArray(['name' => 'P1', 'label' => null])
        // typed bounds: the percentages no longer describe them
        ->and(PaceZone::forUser($this->user)->whereNotNull('pct_threshold_speed_min')->count())->toBe(0);
});

it('rewrites a later set in place on replace, deriving only what it judges', function () {
    foreach (['2026-01-01', '2026-05-01'] as $from) {
        HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => $from]);
    }
    F::run($this->user, '2026-04-30');
    $judged = F::run($this->user, '2026-05-01');

    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => zonesHr()])->assertOk()->json();

    expect($out['zones']['hr']['valid_from'])->toBe('2026-05-01')
        ->and($out['zones']['hr']['sets'])->toBe(['2026-01-01', '2026-05-01'])
        ->and(zonesStored($this->user, 'hr')['2026-01-01'])->toBe(HrZoneFactory::LADDER)
        ->and(zonesStored($this->user, 'hr')['2026-05-01'][0])->toBe([0, 130])
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->pluck('id')->all())->toBe([$judged->id]);
});

it('writes nothing and derives nothing when the same bounds are saved again', function () {
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => '2026-01-01']);
    F::run($this->user, '2026-06-01');
    $same = array_map(fn (array $z) => ['lo' => $z[0], 'hi' => $z[1]], HrZoneFactory::LADDER);

    $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => $same])->assertOk()
        ->assertJsonPath('rederive', ['activities' => 0, 'queued' => false]);

    expect(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0);
    Bus::assertNothingBatched();
});

it('saves a new label over the same bounds without deriving anything again, and keeps what described those bounds', function () {
    PaceZone::factory()->count(5)->sequence(fn ($s) => PaceZoneFactory::ladder($s->index))->for($this->user)
        ->create(['valid_from' => '2026-01-01', 'pct_threshold_speed_min' => 70.0, 'pct_threshold_speed_max' => 80.0, 'label' => 'Staro']);
    F::run($this->user, '2026-06-01');
    $same = array_map(fn (array $z) => ['fast_s_per_km' => $z[0], 'slow_s_per_km' => $z[1], 'label' => 'Novo'], PaceZoneFactory::LADDER);

    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/zones/pace', ['mode' => 'replace', 'zones' => $same])->assertOk()->json();

    expect($out['rederive'])->toBe(['activities' => 0, 'queued' => false])
        ->and($out['zones']['pace']['zones'][2]['label'])->toBe('Novo')
        ->and(PaceZone::forUser($this->user)->where('label', 'Novo')->where('pct_threshold_speed_min', 70.0)->count())->toBe(5)
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0);
    Bus::assertNothingBatched();
});

it('records where the bounds in force came from: the suggestion\'s basis when they are the suggestion, else explicit', function () {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 185, 'resting_hr' => 50, 'lthr' => 172, 'threshold_pace_s_per_km' => 270.0,
        'hr_basis' => null, 'pace_basis' => null]);
    $this->actingAs($this->user);
    $suggested = $this->getJson('/api/v1/profile/training')->assertOk()->json('zones');

    // the bounds computed from the maximum heart rate, saved as they are
    $out = $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $suggested['hr']['suggestion']['zones']])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'max_hr')->json();
    expect(zonesStored($this->user, 'hr')[F::TODAY])->toBe([[0, 109], [109, 144], [144, 161], [161, 179], [179, null]])
        ->and($out['zones']['hr']['zones'])->toBe($suggested['hr']['suggestion']['zones']);
    $this->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => $suggested['pace']['suggestion']['zones']])->assertOk()
        ->assertJsonPath('anchors.pace_basis', 'threshold_speed')->assertJsonPath('anchors.hr_basis', 'max_hr');

    // one bound moved by hand: the set is the athlete's own
    $edited = $suggested['hr']['suggestion']['zones'];
    $edited[1]['hi'] = $edited[2]['lo'] = 146;
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $edited])->assertOk()->assertJsonPath('anchors.hr_basis', 'explicit');
    // and moved back, it is the computed one again
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $suggested['hr']['suggestion']['zones']])->assertOk()->assertJsonPath('anchors.hr_basis', 'max_hr');
});

it('calls a set explicit when no maximum heart rate is on file to compute one from', function () {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => null, 'lthr' => 172, 'hr_basis' => null]);

    $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr([0, 146, 155, 163, 172])])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'explicit')->assertJsonPath('zones.hr.suggestion', null);
});

it('refuses bounds that are not ascending, contiguous and open at the ends', function (string $kind, callable $zones, string $field, string ...$codes) {
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create();
    PaceZone::factory()->count(5)->sequence(fn ($s) => PaceZoneFactory::ladder($s->index))->for($this->user)->create();
    F::run($this->user, '2026-06-01');
    $before = [zonesStored($this->user, 'hr'), zonesStored($this->user, 'pace')];

    $errors = $this->actingAs($this->user)->putJson("/api/v1/profile/zones/{$kind}", ['mode' => 'new', 'zones' => $zones()])->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->json('errors');

    expect($errors[$field] ?? null)->toBe($codes)
        ->and([zonesStored($this->user, 'hr'), zonesStored($this->user, 'pace')])->toBe($before)
        ->and(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0);
})->with([
    'two zones' => ['hr', fn () => zonesHr([0, 150]), 'zones', 'min'],
    'six zones' => ['hr', fn () => zonesHr([0, 110, 130, 150, 163, 176]), 'zones', 'max'],
    'no zones' => ['hr', fn () => [], 'zones', 'required'],
    'zones keyed by name' => ['hr', fn () => ['a' => ['lo' => 0, 'hi' => 130], 'b' => ['lo' => 130, 'hi' => 150], 'c' => ['lo' => 150, 'hi' => null]], 'zones', 'list'],
    'a zone that is not an object' => ['hr', fn () => [130, 150, 170], 'zones.0', 'array'],
    'a gap between two zones' => ['hr', fn () => array_replace_recursive(zonesHr(), [2 => ['lo' => 152]]), 'zones.2.lo', 'not_contiguous'],
    'an overlap between two zones' => ['hr', fn () => array_replace_recursive(zonesHr(), [2 => ['lo' => 148]]), 'zones.2.lo', 'not_contiguous'],
    'an upper bound at the lower one' => ['hr', fn () => zonesHr([0, 130, 130, 163, 176]), 'zones.1.hi', 'not_above_lower_bound'],
    'descending bounds' => ['hr', fn () => zonesHr([0, 150, 130, 163, 176]), 'zones.1.hi', 'not_above_lower_bound'],
    'a closed top zone' => ['hr', fn () => array_replace_recursive(zonesHr(), [4 => ['hi' => 200]]), 'zones.4.hi', 'must_be_open'],
    'an open middle zone' => ['hr', fn () => array_replace_recursive(zonesHr(), [1 => ['hi' => null]]), 'zones.1.hi', 'required'],
    'a zone without a lower bound' => ['hr', fn () => [['hi' => 130], ['lo' => 130, 'hi' => 150], ['lo' => 150, 'hi' => null]], 'zones.0.lo', 'required'],
    'a negative bound' => ['hr', fn () => zonesHr([-1, 130, 150, 163, 176]), 'zones.0.lo', 'between'],
    'a bound past any heart' => ['hr', fn () => zonesHr([0, 130, 150, 163, 251]), 'zones.4.lo', 'between'],
    'a bound past the column' => ['hr', fn () => zonesHr([0, 130, 150, 163, 40000]), 'zones.4.lo', 'between'],
    'a bound with decimals' => ['hr', fn () => zonesHr([0, 130.5, 150, 163, 176]), 'zones.1.lo', 'integer'],
    'a bound sent as true' => ['hr', fn () => array_replace_recursive(zonesHr([0, 1, 150, 163, 176]), [1 => ['lo' => true]]), 'zones.1.lo', 'integer'],
    'an upper bound sent as true' => ['hr', fn () => array_replace_recursive(zonesHr([0, 1, 150, 163, 176]), [0 => ['hi' => true]]), 'zones.0.hi', 'integer'],
    'pace: a bound sent as false' => ['pace', fn () => array_replace_recursive(zonesPace(), [1 => ['fast_s_per_km' => false]]), 'zones.1.fast_s_per_km', 'integer'],
    'a name longer than the column' => ['hr', fn () => array_replace_recursive(zonesHr(), [0 => ['name' => str_repeat('Z', 17)]]), 'zones.0.name', 'max'],
    'a label that is too long' => ['hr', fn () => array_replace_recursive(zonesHr(), [0 => ['label' => str_repeat('a', 61)]]), 'zones.0.label', 'max'],
    'pace: two zones' => ['pace', fn () => zonesPace([300]), 'zones', 'min'],
    'pace: a closed slowest zone' => ['pace', fn () => array_replace_recursive(zonesPace(), [0 => ['slow_s_per_km' => 600]]), 'zones.0.slow_s_per_km', 'must_be_open'],
    'pace: a closed fastest zone' => ['pace', fn () => array_replace_recursive(zonesPace(), [4 => ['fast_s_per_km' => 200]]), 'zones.4.fast_s_per_km', 'must_be_open'],
    'pace: an open middle zone' => ['pace', fn () => array_replace_recursive(zonesPace(), [2 => ['fast_s_per_km' => null]]), 'zones.2.fast_s_per_km', 'required'],
    'pace: a zone with no bounds at all' => ['pace', fn () => array_replace(zonesPace(), [2 => []]), 'zones.2.fast_s_per_km', 'required'],
    'pace: a gap between two zones' => ['pace', fn () => array_replace_recursive(zonesPace(), [2 => ['slow_s_per_km' => 310]]), 'zones.2.slow_s_per_km', 'not_contiguous'],
    'pace: bounds in the wrong order' => ['pace', fn () => zonesPace([370, 315, 320, 262]), 'zones.2.fast_s_per_km', 'not_faster_than_slow_bound'],
    'pace: a zone of no width' => ['pace', fn () => zonesPace([370, 315, 315, 262]), 'zones.2.fast_s_per_km', 'not_faster_than_slow_bound'],
    'pace: a bound faster than any runner' => ['pace', fn () => zonesPace([370, 315, 284, 59]), 'zones.3.fast_s_per_km', 'between'],
    'pace: a bound slower than the range' => ['pace', fn () => zonesPace([1801, 315, 284, 262]), 'zones.0.fast_s_per_km', 'between'],
    'pace: a bound that is not a number' => ['pace', fn () => zonesPace(['5:10', 300, 284, 262]), 'zones.0.fast_s_per_km', 'numeric', 'between'],
]);

it('refuses a missing or unknown mode, and a kind that is neither hr nor pace', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/zones/hr', ['zones' => zonesHr()])->assertStatus(422)->assertJsonPath('errors.mode', ['required']);
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'merge', 'zones' => zonesHr()])->assertStatus(422)->assertJsonPath('errors.mode', ['in']);
    $this->putJson('/api/v1/profile/zones/power', ['mode' => 'new', 'zones' => zonesHr()])->assertNotFound();
    $this->deleteJson('/api/v1/profile/zones/power/2026-01-01')->assertNotFound();
    expect(HrZone::forUser($this->user)->count())->toBe(0);
});

it('takes three zones, the edges of the ranges and pace bounds with decimals', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr([0, 1, 250])])->assertOk();
    $this->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => zonesPace([1800, '346,2', 60])])->assertOk();

    expect(zonesStored($this->user, 'hr')[F::TODAY])->toBe([[0, 1], [1, 250], [250, null]])
        ->and(zonesStored($this->user, 'pace')[F::TODAY])->toBe([[1800.0, null], [346.2, 1800.0], [60.0, 346.2], [null, 60.0]]);
});

it('dates a new set by the user\'s own day', function () {
    // 22:30 UTC on the 17th is already the 18th in Belgrade, and still the 17th in Los Angeles
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC'));
    $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertOk()
        ->assertJsonPath('zones.hr.valid_from', '2026-06-18');

    $west = F::user(['timezone' => 'America/Los_Angeles']);
    $this->actingAs($west)->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertOk()
        ->assertJsonPath('zones.hr.valid_from', '2026-06-17');
});

it('deletes a set that is not the only one, and derives what falls to another set', function () {
    foreach (['2026-01-01', '2026-05-01', F::TODAY] as $from) {
        HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => $from]);
    }
    AthleteProfile::factory()->for($this->user)->create(['hr_basis' => 'explicit']);
    $early = F::run($this->user, '2026-04-30');
    $late = F::run($this->user, '2026-05-02');
    $this->actingAs($this->user);

    // a middle set: only the activities from its date on are judged anew
    $out = $this->deleteJson('/api/v1/profile/zones/hr/2026-05-01')->assertOk()->json();
    expect($out['zones']['hr']['sets'])->toBe(['2026-01-01', F::TODAY])
        ->and($out['rederive'])->toBe(['activities' => 1, 'queued' => true])
        ->and($out['anchors']['hr_basis'])->toBe('explicit')
        ->and($early->fresh()->derived_at)->not->toBeNull()
        ->and($late->fresh()->derived_at)->toBeNull();

    // the set in force today: the basis on file described it
    $out = $this->deleteJson('/api/v1/profile/zones/hr/'.F::TODAY)->assertOk()->json();
    expect($out['zones']['hr']['valid_from'])->toBe('2026-01-01')
        ->and($out['zones']['hr']['sets'])->toBe(['2026-01-01'])
        ->and($out['anchors']['hr_basis'])->toBeNull();

    // the only set stays; a date without a set, or one that is no date, is a 404
    $this->deleteJson('/api/v1/profile/zones/hr/2026-01-01')->assertStatus(409)->assertJsonPath('code', 'last_set');
    $this->deleteJson('/api/v1/profile/zones/hr/2026-02-02')->assertNotFound();
    $this->deleteJson('/api/v1/profile/zones/hr/2026-13-45')->assertNotFound();
    $this->deleteJson('/api/v1/profile/zones/hr/yesterday')->assertNotFound();
    $this->deleteJson('/api/v1/profile/zones/pace/2026-01-01')->assertNotFound();
    expect(zonesStored($this->user, 'hr'))->toHaveCount(1);
});

it('derives every activity again when the earliest set is deleted', function () {
    foreach (['2026-01-01', '2026-05-01'] as $from) {
        HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => $from]);
    }
    F::run($this->user, '2025-12-01');
    F::run($this->user, '2026-06-02');

    $this->actingAs($this->user)->deleteJson('/api/v1/profile/zones/hr/2026-01-01')->assertOk()->assertJsonPath('rederive.activities', 2);
});

it('reads and writes only the caller\'s own zones', function () {
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => '2026-01-01']);
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create(['valid_from' => '2026-05-01']);
    $mine = F::run($this->user, '2026-06-01');
    $before = zonesStored($this->user, 'hr');
    $other = F::user();

    $this->actingAs($other)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('zones.hr.sets', [])->assertJsonPath('zones.hr.zones', []);
    // the first user's set dates do not exist for this caller
    $this->deleteJson('/api/v1/profile/zones/hr/2026-05-01')->assertNotFound();
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => zonesHr(), 'user_id' => $this->user->id])->assertOk()
        ->assertJsonPath('zones.hr.sets', [F::TODAY]);

    expect(zonesStored($this->user, 'hr'))->toBe($before)
        ->and(HrZone::forUser($other)->pluck('user_id')->unique()->all())->toBe([$other->id])
        ->and($mine->fresh()->derived_at)->not->toBeNull()
        ->and(AthleteProfile::forUser($this->user)->exists())->toBeFalse();
});

it('needs a signed-in user', function () {
    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertUnauthorized();
    $this->deleteJson('/api/v1/profile/zones/hr/2026-01-01')->assertUnauthorized();
});

it('hands the coach the zones that were written', function () {
    $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => zonesHr()])->assertOk();
    $this->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => zonesPace()])->assertOk();

    $out = McpFixture::read(McpFixture::token($this->user), 'athlete_profile');
    expect($out['zones']['hr']['valid_from'])->toBe(F::TODAY)
        ->and(array_map(fn ($z) => [$z['lo'], $z['hi']], $out['zones']['hr']['zones']))->toBe([[0, 130], [130, 150], [150, 163], [163, 176], [176, null]])
        ->and($out['zones']['pace']['zones'][1])->toMatchArray(['name' => 'P2', 'fast_s_per_km' => 315, 'slow_s_per_km' => 370])
        ->and($out['caveats'])->not->toContain('no_hr_zones')->not->toContain('no_pace_zones');
});

it('judges an activity by the corrected zones once the queued derive has run', function () {
    Bus::swap(app(Dispatcher::class));
    $raw = sys_get_temp_dir().'/mp-profile-zones-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $raw]);
    DeriveFixture::profile($this->user, DeriveFixture::profileJson('A'), '2026-01-01');
    $run = DeriveFixture::activity($this->user, DeriveFixture::cases()['flat_run'], '2026-03-01');
    $deriver = app(Deriver::class);
    $deriver->run($this->user, $deriver->select($this->user, Deriver::ALL), null, F::TODAY);
    $z1 = fn () => ActivityZoneTime::forUser($this->user)->where('activity_id', $run->id)->where('model', 'hr')->where('zone_index', 0)->value('seconds');
    expect($z1())->toBe(512.0)->and($run->fresh()->derived_at)->not->toBeNull();

    // the lowest zone now ends at 120 instead of 135: less of the run falls in it
    $zones = array_map(fn ($z) => ['lo' => $z['lo'], 'hi' => $z['hi']], UserScope::actingAs($this->user, fn () => ZoneSets::load())->on('hr', F::TODAY)['zones']);
    $zones[0]['hi'] = $zones[1]['lo'] = 120;
    $this->actingAs($this->user)->putJson('/api/v1/profile/zones/hr', ['mode' => 'replace', 'zones' => $zones])->assertOk()
        ->assertJsonPath('rederive', ['activities' => 1, 'queued' => true]);

    // the test queue is sync: the batch and the daily load after it ran inside the request
    expect($z1())->toBeLessThan(512.0)
        ->and($run->fresh()->derived_at)->not->toBeNull()
        ->and(DailyLoad::forUser($this->user)->where('local_date', '2026-03-01')->exists())->toBeTrue();
    File::deleteDirectory($raw);
});
