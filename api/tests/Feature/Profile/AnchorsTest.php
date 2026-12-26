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
| Settings -> Profile and zones, the anchors: GET /api/v1/profile/training shows what is on file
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
        ->and($out['max_hr_estimate'])->toBeNull()
        ->and($out['zones']['hr'])->toBe(['valid_from' => null, 'zones' => [], 'sets' => [], 'suggestion' => null, 'suggestion_reason' => 'no_max_hr',
            'scheme' => ['basis' => 'max_hr', 'shares' => [0.59, 0.78, 0.87, 0.97]]])
        ->and($out['zones']['pace'])->not->toHaveKey('scheme')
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

it('offers heart-rate zones from the maximum heart rate alone, and pace zones from the threshold pace', function () {
    $this->actingAs($this->user);
    $out = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 185])->assertOk()->json('zones');
    expect($out['hr']['suggestion']['basis'])->toBe('max_hr')
        ->and($out['hr']['suggestion']['anchor'])->toBe(185)
        ->and(array_map(fn ($z) => [$z['name'], $z['lo'], $z['hi']], $out['hr']['suggestion']['zones']))
        ->toBe([['Z1', 0, 109], ['Z2', 109, 144], ['Z3', 144, 161], ['Z4', 161, 179], ['Z5', 179, null]])
        ->and($out['hr']['suggestion_reason'])->toBeNull()
        ->and($out['pace']['suggestion'])->toBeNull();

    // a threshold heart rate on file changes nothing about the heart-rate zones offered
    $out = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 198, 'lthr' => 172, 'threshold_pace_s_per_km' => 270])->assertOk()->json('zones');
    expect($out['hr']['suggestion']['basis'])->toBe('max_hr')
        ->and($out['hr']['suggestion']['anchor'])->toBe(198)
        ->and(array_map(fn ($z) => [$z['lo'], $z['hi']], $out['hr']['suggestion']['zones']))
        ->toBe([[0, 117], [117, 154], [154, 172], [172, 192], [192, null]])
        ->and($out['pace']['suggestion']['basis'])->toBe('threshold_speed')
        ->and(array_map(fn ($z) => [$z['name'], $z['fast_s_per_km'], $z['slow_s_per_km']], $out['pace']['suggestion']['zones']))
        ->toEqual([['P1', 348, null], ['P2', 308, 348], ['P3', 286, 308], ['P4', 270, 286], ['P5', null, 270]])
        // a suggestion is never stored
        ->and(HrZone::forUser($this->user)->count())->toBe(0);

    // without a maximum there is nothing to compute from, whatever else is on file
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => null])->assertOk()
        ->assertJsonPath('zones.hr.suggestion', null)->assertJsonPath('zones.hr.suggestion_reason', 'no_max_hr');
});

it('sends the shares of the maximum the zones start at, and they give the suggestion to the beat', function (int $max, array $starts) {
    $out = $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['max_hr' => $max])->assertOk()->json('zones.hr');

    expect($out['scheme'])->toBe(['basis' => 'max_hr', 'shares' => [0.59, 0.78, 0.87, 0.97]])
        ->and(array_map(fn ($z) => $z['lo'], $out['suggestion']['zones']))->toBe([0, ...$starts])
        // what a screen computes from the scheme while the number is typed
        ->and(array_map(fn (float $share) => (int) round($max * $share), $out['scheme']['shares']))->toBe($starts);
})->with([
    'the lowest maximum' => [100, [59, 78, 87, 97]],
    // 88.5, 130.5 and 145.5 beats: a half rounds up
    'halves' => [150, [89, 117, 131, 146]],
    '136.5 beats' => [175, [103, 137, 152, 170]],
    'a common maximum' => [185, [109, 144, 161, 179]],
    'another one' => [198, [117, 154, 172, 192]],
    'the highest maximum' => [250, [148, 195, 218, 243]],
]);

it('estimates the maximum heart rate as 220 minus the age today, and never stores it', function () {
    $this->actingAs($this->user);
    // no birth date and no birth year: nothing to estimate from
    $this->putJson('/api/v1/profile/anchors', ['height_cm' => 180])->assertOk()->assertJsonPath('max_hr_estimate', null);

    // 34 on the day before the birthday, 35 on it
    $this->putJson('/api/v1/profile/anchors', ['birthdate' => '1991-06-18'])->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 186, 'age' => 34]);
    $this->putJson('/api/v1/profile/anchors', ['birthdate' => '1991-06-17'])->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 185, 'age' => 35]);
    $out = $this->getJson('/api/v1/profile/training')->assertOk()->json();
    expect($out['max_hr_estimate'])->toBe(['bpm' => 185, 'age' => 35])
        ->and($out['anchors']['max_hr'])->toBeNull()
        ->and($out['zones']['hr']['suggestion'])->toBeNull()
        ->and(anchorsRow($this->user)->max_hr)->toBeNull();

    // it is still sent beside a maximum on file: the screen decides when to offer it
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 192])->assertOk()
        ->assertJsonPath('max_hr_estimate', ['bpm' => 185, 'age' => 35])->assertJsonPath('anchors.max_hr', 192);
});

it('estimates from the birth year when only the year is on file, and from the date when both are', function () {
    AthleteProfile::factory()->for($this->user)->create(['birthdate' => null, 'birth_year' => 1980, 'max_hr' => null]);
    $this->actingAs($this->user)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 174, 'age' => 46]);

    anchorsRow($this->user)->forceFill(['birthdate' => '1980-12-01'])->save();
    $this->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 175, 'age' => 45]);
});

it('reads the age for the estimate on the user\'s own day', function () {
    // 22:30 UTC on the 17th is already the 18th in Belgrade, and still the 17th in Los Angeles
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC'));
    AthleteProfile::factory()->for($this->user)->create(['birthdate' => '1990-06-18', 'max_hr' => null]);
    $this->actingAs($this->user)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 184, 'age' => 36]);

    $west = F::user(['timezone' => 'America/Los_Angeles']);
    AthleteProfile::factory()->for($west)->create(['birthdate' => '1990-06-18', 'max_hr' => null]);
    $this->actingAs($west)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('max_hr_estimate', ['bpm' => 185, 'age' => 35]);
});

it('offers no estimate that could not be saved as a maximum heart rate', function (string $birthdate, ?array $estimate) {
    AthleteProfile::factory()->for($this->user)->create(['birthdate' => $birthdate, 'max_hr' => null]);

    $this->actingAs($this->user)->getJson('/api/v1/profile/training')->assertOk()->assertJsonPath('max_hr_estimate', $estimate);
})->with([
    'born today' => [F::TODAY, ['bpm' => 220, 'age' => 0]],
    'the oldest age with an estimate in range' => ['1906-06-17', ['bpm' => 100, 'age' => 120]],
    'a year older: under the lowest maximum' => ['1905-06-17', null],
    'the earliest birth date' => ['1900-01-01', null],
]);

it('offers no pace zones when the threshold pace would put a bound past what a zone may hold', function () {
    $this->actingAs($this->user);
    // 1.29 x 23:15 is past the 30:00 a pace bound may be
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 1396])->assertOk()
        ->assertJsonPath('zones.pace.suggestion', null)->assertJsonPath('zones.pace.suggestion_reason', 'threshold_pace_too_slow');
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 1395])->assertOk()
        ->assertJsonPath('zones.pace.suggestion.zones.0.fast_s_per_km', 1800)->assertJsonPath('zones.pace.suggestion_reason', null);
});

it('judges the basis of the zones in force again when the anchor they were computed from changes', function () {
    Bus::fake();
    $this->actingAs($this->user);
    $zones = $this->putJson('/api/v1/profile/anchors', ['max_hr' => 190, 'lthr' => 172, 'threshold_pace_s_per_km' => 270])->assertOk()->json('zones');
    // without a set there is nothing a basis could describe
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 191])->assertOk()->assertJsonPath('anchors.hr_basis', null);
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 190])->assertOk();

    $this->putJson('/api/v1/profile/zones/hr', ['mode' => 'new', 'zones' => $zones['hr']['suggestion']['zones']])->assertOk()->assertJsonPath('anchors.hr_basis', 'max_hr');
    $this->putJson('/api/v1/profile/zones/pace', ['mode' => 'new', 'zones' => $zones['pace']['suggestion']['zones']])->assertOk()->assertJsonPath('anchors.pace_basis', 'threshold_speed');

    // the other heart rates and the body are no anchor of the zones: both stay as they are
    $this->putJson('/api/v1/profile/anchors', ['resting_hr' => 48, 'lthr' => 176, 'weight_kg' => 70])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'max_hr')->assertJsonPath('anchors.pace_basis', 'threshold_speed');
    $this->putJson('/api/v1/profile/anchors', ['lthr' => null])->assertOk()->assertJsonPath('anchors.hr_basis', 'max_hr');

    // a new maximum: the bounds on file are no longer what it gives
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => 194])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'explicit')->assertJsonPath('anchors.pace_basis', 'threshold_speed');
    $this->putJson('/api/v1/profile/anchors', ['threshold_pace_s_per_km' => 265])->assertOk()->assertJsonPath('anchors.pace_basis', 'explicit');
    $out = McpFixture::read(McpFixture::token($this->user), 'athlete_profile');
    expect($out['anchors']['hr_basis'])->toBe('explicit')->and($out['anchors']['pace_basis'])->toBe('explicit');

    // back at the numbers the bounds were computed from, they are those numbers' again
    $this->actingAs($this->user)->putJson('/api/v1/profile/anchors', ['max_hr' => 190, 'threshold_pace_s_per_km' => 270])->assertOk()
        ->assertJsonPath('anchors.hr_basis', 'max_hr')->assertJsonPath('anchors.pace_basis', 'threshold_speed');
    // without a maximum nothing is suggested, so the bounds are the athlete's own
    $this->putJson('/api/v1/profile/anchors', ['max_hr' => null])->assertOk()->assertJsonPath('anchors.hr_basis', 'explicit');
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
