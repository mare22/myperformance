<?php

use App\Jobs\DeriveActivityJob;
use App\Jobs\DeriveDailyLoadJob;
use App\Models\Activity;
use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Database\Factories\HrZoneFactory;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Podešavanja -> Profil i zone, the anchors: GET /api/v1/profile/training shows what is on file
| (null where nothing is) and PUT /api/v1/profile/anchors writes field by field, within the
| ranges the database enforces, under the row's updated_at. A changed derive anchor marks every
| activity for a new derive and queues it. Synthetic athletes only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

/** The one profile row of a user, read past the scope. */
function anchorsRow(User $user): ?AthleteProfile
{
    return AthleteProfile::forUser($user)->first();
}

it('shows every anchor as null before anything was written, without making a row', function () {
    $out = $this->actingAs($this->user)->getJson('/api/v1/profile/training')->assertOk()->json();

    expect($out['today'])->toBe(F::TODAY)
        ->and($out['timezone'])->toBe('Europe/Belgrade')
        ->and($out['anchors'])->toBe([
            'sex' => null, 'birthdate' => null, 'birth_year' => null, 'height_cm' => null, 'weight_kg' => null,
            'max_hr' => null, 'resting_hr' => null, 'lthr' => null, 'threshold_pace_s_per_km' => null,
            'pace_use_gap' => true, 'hr_basis' => null, 'pace_basis' => null, 'updated_at' => null,
        ])
        ->and($out['logged_weight'])->toBeNull()
        ->and($out['zones']['hr'])->toBe(['valid_from' => null, 'zones' => [], 'sets' => [], 'suggestion' => null, 'suggestion_reason' => 'no_threshold_or_max_hr'])
        ->and($out['zones']['pace']['suggestion_reason'])->toBe('no_threshold_pace')
        ->and($out['limits']['max_hr'])->toBe([100, 250])
        ->and($out['limits']['zone_count'])->toBe([3, 5])
        ->and($out['limits']['birthdate'])->toBe(['1900-01-01', F::TODAY])
        ->and(anchorsRow($this->user))->toBeNull();
});

it('writes the anchors as the columns hold them and shows them again', function () {
    $saved = $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', [
        'sex' => 'F', 'birthdate' => '1990-05-04', 'height_cm' => 168, 'weight_kg' => '61,4',
        'max_hr' => 188, 'resting_hr' => 48, 'lthr' => 171, 'threshold_pace_s_per_km' => 285, 'pace_use_gap' => false,
    ])->assertOk()->json();

    expect($saved['anchors'])->toMatchArray([
        'sex' => 'F', 'birthdate' => '1990-05-04', 'birth_year' => 1990, 'height_cm' => 168, 'weight_kg' => 61.4,
        'max_hr' => 188, 'resting_hr' => 48, 'lthr' => 171, 'threshold_pace_s_per_km' => 285, 'pace_use_gap' => false,
    ])->and($saved['anchors']['updated_at'])->toBeString()
        ->and($saved['rederive'])->toBe(['activities' => 0, 'queued' => false]);

    $row = anchorsRow($this->user);
    expect($row->user_id)->toBe($this->user->id)
        ->and($row->max_hr)->toBe(188)->and($row->weight_kg)->toBe(61.4)->and($row->threshold_pace_s_per_km)->toBe(285.0)
        ->and($row->birthdate->format('Y-m-d'))->toBe('1990-05-04')->and($row->pace_use_gap)->toBeFalse()
        ->and(AthleteProfile::forUser($this->user)->count())->toBe(1);

    $this->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('anchors.lthr', 171)->assertJsonPath('anchors.sex', 'F');
});

it('writes only the keys that are present: null clears a field, an absent one stays', function () {
    AthleteProfile::factory()->for($this->user)->create([
        'sex' => 'M', 'birthdate' => '1988-02-03', 'birth_year' => 1988, 'height_cm' => 181.0, 'weight_kg' => 74.0,
        'max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172, 'threshold_pace_s_per_km' => 270.0, 'about_md' => '## Ko sam', 'about_version' => 2,
    ]);

    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['weight_kg' => null, 'lthr' => null, 'birthdate' => null])->assertOk()->json();

    expect($out['anchors'])->toMatchArray(['weight_kg' => null, 'lthr' => null, 'birthdate' => null, 'birth_year' => null,
        'sex' => 'M', 'height_cm' => 181, 'max_hr' => 190, 'resting_hr' => 50, 'threshold_pace_s_per_km' => 270]);
    $row = anchorsRow($this->user);
    expect($row->weight_kg)->toBeNull()->and($row->lthr)->toBeNull()->and($row->max_hr)->toBe(190)
        ->and($row->about_md)->toBe('## Ko sam')->and($row->about_version)->toBe(2);
});

it('keeps a birth year an import left when the date is not touched, and replaces it with the date\'s year', function () {
    AthleteProfile::factory()->for($this->user)->create(['birthdate' => null, 'birth_year' => 1985]);
    $this->actingAs($this->user);

    $this->putJson('/api/v1/profile/anchors', ['height_cm' => 180])->assertOk()->assertJsonPath('anchors.birth_year', 1985);
    $this->putJson('/api/v1/profile/anchors', ['birthdate' => '1986-01-02'])->assertOk()
        ->assertJsonPath('anchors.birthdate', '1986-01-02')->assertJsonPath('anchors.birth_year', 1986);
});

it('refuses what the columns and their check constraints would refuse', function (array $body, string $field, string ...$codes) {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172, 'weight_kg' => 74.0]);
    $before = anchorsRow($this->user)->getAttributes();

    $errors = $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', $body)->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->json('errors');

    expect($errors[$field] ?? null)->toBe($codes)
        ->and(anchorsRow($this->user)->getAttributes())->toBe($before);
})->with([
    'max heart rate under the range' => [['max_hr' => 99], 'max_hr', 'between'],
    'max heart rate over the range' => [['max_hr' => 251], 'max_hr', 'between'],
    'resting heart rate under the range' => [['resting_hr' => 19], 'resting_hr', 'between'],
    'resting heart rate over the range' => [['resting_hr' => 121], 'resting_hr', 'between'],
    'threshold heart rate under the range' => [['lthr' => 79], 'lthr', 'between'],
    'threshold heart rate over the range' => [['lthr' => 241], 'lthr', 'between'],
    'a heart rate with decimals' => [['max_hr' => 187.5], 'max_hr', 'integer'],
    'a heart rate that is not a number' => [['max_hr' => 'visok'], 'max_hr', 'integer', 'between'],
    'a heart rate past the column' => [['max_hr' => 40000], 'max_hr', 'between'],
    'a sex outside M, F, X' => [['sex' => 'Z'], 'sex', 'in'],
    'a lower-case sex' => [['sex' => 'm'], 'sex', 'in'],
    'a height under the range' => [['height_cm' => 49.9], 'height_cm', 'between'],
    'a weight over the range' => [['weight_kg' => 400.1], 'weight_kg', 'between'],
    'a weight that is not a number' => [['weight_kg' => 'oko 70'], 'weight_kg', 'numeric', 'between'],
    'a pace under the range' => [['threshold_pace_s_per_km' => 59], 'threshold_pace_s_per_km', 'between'],
    'a pace over the range' => [['threshold_pace_s_per_km' => 1801], 'threshold_pace_s_per_km', 'between'],
    'a date that does not exist' => [['birthdate' => '1990-02-30'], 'birthdate', 'date_format'],
    'a date in another format' => [['birthdate' => '04.05.1990.'], 'birthdate', 'date_format'],
    'a birth date before 1900' => [['birthdate' => '1899-12-31'], 'birthdate', 'after_or_equal'],
    'a birth date after today' => [['birthdate' => '2026-06-18'], 'birthdate', 'before_or_equal'],
    'the grade-adjusted switch cleared' => [['pace_use_gap' => null], 'pace_use_gap', 'boolean'],
    'the grade-adjusted switch as text' => [['pace_use_gap' => 'da'], 'pace_use_gap', 'boolean'],
    'a resting heart rate at the threshold' => [['resting_hr' => 100, 'lthr' => 100], 'resting_hr', 'resting_not_below_threshold'],
    'a threshold above the maximum' => [['lthr' => 191], 'lthr', 'threshold_above_max'],
    'a maximum under the threshold' => [['max_hr' => 171], 'max_hr', 'threshold_above_max'],
    'a resting heart rate at the maximum' => [['resting_hr' => 120, 'lthr' => null, 'max_hr' => 120], 'resting_hr', 'resting_not_below_max'],
]);

it('takes the edges of every range', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 250, 'resting_hr' => 20, 'lthr' => 240, 'height_cm' => 50, 'weight_kg' => 400,
        'threshold_pace_s_per_km' => 1800, 'birthdate' => F::TODAY, 'sex' => 'X'])->assertOk();
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 100, 'resting_hr' => 20, 'lthr' => 80, 'height_cm' => 260, 'weight_kg' => 20,
        'threshold_pace_s_per_km' => 60, 'birthdate' => '1900-01-01'])->assertOk()->assertJsonPath('anchors.birth_year', 1900);
    // a threshold equal to the maximum is in order
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 100])->assertOk();
});

it('lets heart rates already out of order on file stand while another field is written', function () {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 150, 'resting_hr' => 60, 'lthr' => 170]);
    $this->actingAs($this->user);

    $this->putJson('/api/v1/profile/anchors', ['weight_kg' => 70])->assertOk()->assertJsonPath('anchors.weight_kg', 70);
    // the threshold above the maximum is on file and not named: it does not block the third heart rate
    $this->putJson('/api/v1/profile/anchors', ['resting_hr' => 55])->assertOk()->assertJsonPath('anchors.resting_hr', 55);
    // naming one of the pair is what checks it, and the error is on the field that was named
    $errors = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 160])->assertStatus(422)->json('errors');
    expect($errors)->toBe(['max_hr' => ['threshold_above_max']]);
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 170])->assertOk();
});

it('refuses a number written past what can be compared, and a boolean where a number goes, with 422', function () {
    $this->actingAs($this->user);

    // an exponent the validator's size rules cannot compare is out of range, never a server error
    $errors = $this->putJson('/api/v1/profile/anchors', ['weight_kg' => '1e1001', 'max_hr' => '1e1001', 'height_cm' => 180])->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->json('errors');
    expect($errors)->toEqual(['max_hr' => ['integer', 'between'], 'weight_kg' => ['between']]);

    $errors = $this->putJson('/api/v1/profile/anchors', ['max_hr' => true, 'weight_kg' => false])->assertStatus(422)->json('errors');
    expect($errors)->toBe(['max_hr' => ['integer'], 'weight_kg' => ['integer']])
        ->and(anchorsRow($this->user))->toBeNull();
});

it('reads "today" for the birth date in the user\'s time zone', function () {
    // 22:30 UTC on the 17th is already the 18th in Belgrade, and still the 17th in Los Angeles
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC'));
    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['birthdate' => '2026-06-18'])->assertOk();

    $west = F::user(['timezone' => 'America/Los_Angeles']);
    $this->actingAs($west)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('today', '2026-06-17');
    $this->putJson('/api/v1/profile/anchors', ['birthdate' => '2026-06-18'])->assertStatus(422);
});

it('refuses a stale updated_at with 409 and the profile as it is now, writing nothing', function () {
    $this->actingAs($this->user);
    $first = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 188])->assertOk()->json('anchors.updated_at');
    $this->travel(5)->seconds();
    $second = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 189, 'updated_at' => $first])->assertOk()->json('anchors.updated_at');
    expect($second)->not->toBe($first);

    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 170, 'updated_at' => $first])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('current.anchors.max_hr', 189)->assertJsonPath('current.anchors.updated_at', $second);
    expect(anchorsRow($this->user)->max_hr)->toBe(189);

    // without updated_at the fields merge unchecked
    $this->putJson('/api/v1/profile/anchors', ['resting_hr' => 47])->assertOk()->assertJsonPath('anchors.max_hr', 189);
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 170, 'updated_at' => 'juče'])->assertStatus(422)->assertJsonPath('errors.updated_at', ['date']);
});

it('marks every activity for a new derive and queues it when a derive anchor changes, and only then', function () {
    Bus::fake();
    AthleteProfile::factory()->for($this->user)->create(['sex' => 'M', 'max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172,
        'threshold_pace_s_per_km' => 270.0, 'weight_kg' => 74.0, 'height_cm' => 181.0]);
    $runs = [F::run($this->user, '2026-06-01'), F::run($this->user, '2026-06-10')];
    $other = F::user();
    $theirs = F::run($other, '2026-06-10');
    $this->actingAs($this->user);

    // body fields and the same values again: nothing is derived again
    $this->putJson('/api/v1/profile/anchors', ['weight_kg' => 73.2, 'height_cm' => 180, 'birthdate' => '1990-01-01', 'max_hr' => 190, 'sex' => 'M'])
        ->assertOk()->assertJsonPath('rederive', ['activities' => 0, 'queued' => false]);
    expect(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0);
    Bus::assertNothingBatched();

    $this->putJson('/api/v1/profile/anchors', ['lthr' => 174])->assertOk()->assertJsonPath('rederive', ['activities' => 2, 'queued' => true]);
    expect(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(2)
        ->and(Activity::forUser($other)->whereKey($theirs->id)->whereNotNull('derived_at')->exists())->toBeTrue();
    Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->map(fn (DeriveActivityJob $job) => [$job->userId, $job->activityId])->sortBy(1)->values()->all()
        === [[$this->user->id, $runs[0]->id], [$this->user->id, $runs[1]->id]]);
    Bus::assertNotDispatched(DeriveDailyLoadJob::class);
});

it('marks on each of the derive anchors', function (array $body) {
    Bus::fake();
    AthleteProfile::factory()->for($this->user)->create(['sex' => 'M', 'max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172,
        'threshold_pace_s_per_km' => 270.0, 'pace_use_gap' => true]);
    F::run($this->user, '2026-06-01');

    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', $body)->assertOk()->assertJsonPath('rederive.activities', 1);
})->with([
    'max_hr' => [['max_hr' => 191]],
    'resting_hr' => [['resting_hr' => 51]],
    'lthr' => [['lthr' => null]],
    'threshold pace' => [['threshold_pace_s_per_km' => 268.5]],
    'grade-adjusted pace' => [['pace_use_gap' => false]],
    'sex' => [['sex' => 'F']],
]);

it('rolls the marks back with a refused write', function () {
    Bus::fake();
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172]);
    F::run($this->user, '2026-06-01');

    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['max_hr' => 185, 'lthr' => 186])->assertStatus(422);

    expect(Activity::forUser($this->user)->whereNull('derived_at')->count())->toBe(0)
        ->and(anchorsRow($this->user)->max_hr)->toBe(190);
    Bus::assertNothingBatched();
});

it('offers heart-rate zones from the threshold, else from the maximum, and pace zones from the threshold pace', function () {
    $this->actingAs($this->user);
    $out = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 190])->assertOk()->json('zones');
    expect($out['hr']['suggestion']['basis'])->toBe('max_hr')
        ->and($out['hr']['suggestion']['anchor'])->toBe(190)
        ->and(array_map(fn ($z) => [$z['name'], $z['lo'], $z['hi']], $out['hr']['suggestion']['zones']))
        ->toBe([['Z1', 0, 114], ['Z2', 114, 133], ['Z3', 133, 152], ['Z4', 152, 171], ['Z5', 171, null]])
        ->and($out['hr']['suggestion_reason'])->toBeNull()
        ->and($out['pace']['suggestion'])->toBeNull();

    $out = $this->putJson('/api/v1/profile/anchors', ['lthr' => 172, 'threshold_pace_s_per_km' => 270])->assertOk()->json('zones');
    expect($out['hr']['suggestion']['basis'])->toBe('threshold_hr')
        ->and(array_map(fn ($z) => [$z['lo'], $z['hi']], $out['hr']['suggestion']['zones']))
        ->toBe([[0, 146], [146, 155], [155, 163], [163, 172], [172, null]])
        ->and($out['pace']['suggestion']['basis'])->toBe('threshold_speed')
        ->and(array_map(fn ($z) => [$z['name'], $z['fast_s_per_km'], $z['slow_s_per_km']], $out['pace']['suggestion']['zones']))
        ->toEqual([['P1', 348, null], ['P2', 308, 348], ['P3', 286, 308], ['P4', 270, 286], ['P5', null, 270]])
        // a suggestion is never stored
        ->and(HrZone::forUser($this->user)->count())->toBe(0);
});

it('offers no pace zones when the threshold pace would put a bound past what a zone may hold', function () {
    $this->actingAs($this->user);
    // 1.29 x 23:15 is past the 30:00 a pace bound may be
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 1396])->assertOk()
        ->assertJsonPath('zones.pace.suggestion', null)->assertJsonPath('zones.pace.suggestion_reason', 'threshold_pace_too_slow');
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 1395])->assertOk()
        ->assertJsonPath('zones.pace.suggestion.zones.0.fast_s_per_km', 1800)->assertJsonPath('zones.pace.suggestion_reason', null);
});

it('judges the basis of the zones in force again when the threshold they were computed from changes', function () {
    Bus::fake();
    $this->actingAs($this->user);
    $zones = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 190, 'lthr' => 172, 'threshold_pace_s_per_km' => 270])->assertOk()->json('zones');
    // without a set there is nothing a basis could describe
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 173])->assertOk()->assertJsonPath('anchors.hr_basis', null);
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 172])->assertOk();

    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $zones['hr']['suggestion']['zones']])->assertOk()->assertJsonPath('anchors.hr_basis', 'threshold_hr');
    $this->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => $zones['pace']['suggestion']['zones']])->assertOk()->assertJsonPath('anchors.pace_basis', 'threshold_speed');

    // a field that is no threshold leaves both as they are
    $this->putJson('/api/v1/profile/anchors', ['resting_hr' => 48, 'weight_kg' => 70])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'threshold_hr')->assertJsonPath('anchors.pace_basis', 'threshold_speed');

    // a new threshold: the bounds on file are no longer what it gives
    $this->putJson('/api/v1/profile/anchors', ['lthr' => 176])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'explicit')->assertJsonPath('anchors.pace_basis', 'threshold_speed');
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 265])->assertOk()->assertJsonPath('anchors.pace_basis', 'explicit');
    $out = McpFixture::read(McpFixture::token($this->user), 'athlete_profile');
    expect($out['anchors']['hr_basis'])->toBe('explicit')->and($out['anchors']['pace_basis'])->toBe('explicit');

    // back at the threshold the bounds were computed from, they are that threshold's again
    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['lthr' => 172, 'threshold_pace_s_per_km' => 270])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'threshold_hr')->assertJsonPath('anchors.pace_basis', 'threshold_speed');
    // without a threshold the suggestion comes from the maximum, which these bounds are not
    $this->putJson('/api/v1/profile/anchors', ['lthr' => null])->assertOk()->assertJsonPath('anchors.hr_basis', 'explicit');
});

it('shows the last weight logged beside the profile weight, the journal\'s on a day with both', function () {
    AthleteProfile::factory()->for($this->user)->create(['weight_kg' => 74.0]);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'weight_kg' => 73.1]);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-15', 'weight_kg' => null]);
    $this->actingAs($this->user);
    $this->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('logged_weight', ['kg' => 73.1, 'date' => '2026-06-10', 'source' => 'checkin'])
        ->assertJsonPath('anchors.weight_kg', 74);

    JournalEntry::factory()->for($this->user)->create(['type' => 'weight', 'local_date' => '2026-06-10', 'value' => 72.8]);
    JournalEntry::factory()->for($this->user)->create(['type' => 'weight', 'local_date' => '2026-06-20', 'value' => 70.0]); // after today
    $this->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('logged_weight', ['kg' => 72.8, 'date' => '2026-06-10', 'source' => 'journal']);
});

it('reads and writes only the caller\'s own profile', function () {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 190, 'resting_hr' => 50, 'lthr' => 172, 'weight_kg' => 74.0]);
    HrZone::factory()->count(5)->sequence(fn ($s) => HrZoneFactory::ladder($s->index))->for($this->user)->create();
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'weight_kg' => 73.1]);
    $mine = F::run($this->user, '2026-06-01');
    $stamp = anchorsRow($this->user)->updated_at->toIso8601String();
    $other = F::user();
    Bus::fake();

    $seen = $this->actingAs($other)->getJson('/api/v1/profile/training')->assertOk()->json();
    expect($seen['anchors']['max_hr'])->toBeNull()->and($seen['zones']['hr']['zones'])->toBe([])->and($seen['logged_weight'])->toBeNull();

    // the first user's updated_at names no row of this caller, and a user id in the body is not a field
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 160, 'updated_at' => $stamp])->assertStatus(409);
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 160, 'user_id' => $this->user->id, 'id' => anchorsRow($this->user)->id])->assertOk();

    expect(anchorsRow($this->user)->max_hr)->toBe(190)
        ->and(anchorsRow($other)->max_hr)->toBe(160)->and(anchorsRow($other)->user_id)->toBe($other->id)
        ->and(Activity::forUser($this->user)->whereKey($mine->id)->whereNotNull('derived_at')->exists())->toBeTrue();
});

it('needs a signed-in user', function () {
    $this->getJson('/api/v1/profile/training')->assertUnauthorized();
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 180])->assertUnauthorized();
});

it('hands the coach the anchors that were written, and stays read-only for it', function () {
    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', [
        'sex' => 'F', 'birthdate' => '1990-05-04', 'height_cm' => 168, 'weight_kg' => 61.4, 'max_hr' => 188, 'resting_hr' => 48,
        'lthr' => 171, 'threshold_pace_s_per_km' => 285, 'pace_use_gap' => false,
    ])->assertOk();

    $out = McpFixture::read(McpFixture::token($this->user), 'athlete_profile');
    expect($out['anchors'])->toMatchArray(['sex' => 'F', 'age' => 36, 'age_basis' => 'birthdate', 'height_cm' => 168, 'weight_kg' => 61.4,
        'max_hr' => 188, 'resting_hr' => 48, 'lthr' => 171, 'threshold_pace_s_per_km' => 285, 'pace_use_gap' => false])
        ->and($out['caveats'])->not->toContain('no_profile');
});
