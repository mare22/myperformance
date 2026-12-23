<?php

use App\Models\AthleteProfile;
use App\Models\HrZone;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The migration that judges `athlete_profiles.hr_basis` again by the maximum heart rate, run over
| profiles as an earlier version left them: `max_hr` where the bounds in force today are exactly
| 59, 78, 87 and 97 % of the maximum on file, `explicit` everywhere else, and nothing but that
| word changed. Synthetic athletes only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
});

/** The migration as the migrator loads it. */
function hrBasisMigration(): object
{
    return require database_path('migrations/2026_12_23_150000_judge_hr_basis_by_max_hr.php');
}

/** A user whose profile says `$basis`, with one heart-rate set per date: valid_from => where its zones start. */
function hrBasisAthlete(?int $max, ?string $basis, array $sets, array $user = []): User
{
    $athlete = F::user($user);
    AthleteProfile::factory()->for($athlete)->create(['max_hr' => $max, 'lthr' => null, 'hr_basis' => $basis]);
    foreach ($sets as $from => $starts) {
        foreach ($starts as $i => $lo) {
            HrZone::factory()->for($athlete)->create(['valid_from' => $from, 'zone_index' => $i, 'name' => 'Z'.($i + 1), 'label' => $i === 1 ? 'Aerobna' : null,
                'min_bpm' => $lo, 'max_bpm' => $starts[$i + 1] ?? null]);
        }
    }

    return $athlete;
}

function hrBasisOf(User $user): ?string
{
    return AthleteProfile::forUser($user)->value('hr_basis');
}

it('calls the bounds in force max_hr when they are what the maximum gives, and explicit otherwise', function () {
    // bounds that are the new shares of 185 and of 198, whatever the row said before
    $computed = hrBasisAthlete(185, 'threshold_hr', ['2026-01-01' => [0, 109, 144, 161, 179]]);
    $unnamed = hrBasisAthlete(198, null, ['2026-01-01' => [0, 117, 154, 172, 192]]);
    $typed = hrBasisAthlete(185, 'explicit', ['2026-01-01' => [0, 109, 144, 161, 179]]);
    // ten-percent bands of 190, and shares of a threshold of 172: no longer what any anchor gives
    $bands = hrBasisAthlete(190, 'max_hr', ['2026-01-01' => [0, 114, 133, 152, 171]]);
    $threshold = hrBasisAthlete(190, 'threshold_hr', ['2026-01-01' => [0, 146, 155, 163, 172]]);
    // one beat off, fewer zones, and no maximum to compute from
    $near = hrBasisAthlete(185, 'max_hr', ['2026-01-01' => [0, 109, 145, 161, 179]]);
    $three = hrBasisAthlete(185, 'max_hr', ['2026-01-01' => [0, 144, 179]]);
    $noMax = hrBasisAthlete(null, 'threshold_hr', ['2026-01-01' => [0, 109, 144, 161, 179]]);

    hrBasisMigration()->up();

    expect(hrBasisOf($computed))->toBe('max_hr')
        ->and(hrBasisOf($unnamed))->toBe('max_hr')
        ->and(hrBasisOf($typed))->toBe('max_hr')
        ->and(hrBasisOf($bands))->toBe('explicit')
        ->and(hrBasisOf($threshold))->toBe('explicit')
        ->and(hrBasisOf($near))->toBe('explicit')
        ->and(hrBasisOf($three))->toBe('explicit')
        ->and(hrBasisOf($noMax))->toBe('explicit');
});

it('judges by the set in force today in the user\'s own time zone, not by an older or a later one', function () {
    // the computed bounds are in an older set; the one in force is the athlete's own
    $older = hrBasisAthlete(185, 'threshold_hr', ['2026-01-01' => [0, 109, 144, 161, 179], '2026-05-01' => [0, 120, 148, 163, 178]]);
    // and the other way round
    $newer = hrBasisAthlete(185, 'explicit', ['2026-01-01' => [0, 120, 148, 163, 178], '2026-05-01' => [0, 109, 144, 161, 179]]);
    // a set dated after today is not in force yet; with nothing before it, the earliest one is
    $later = hrBasisAthlete(185, 'max_hr', ['2026-01-01' => [0, 120, 148, 163, 178], '2026-07-01' => [0, 109, 144, 161, 179]]);
    $only = hrBasisAthlete(185, null, ['2026-07-01' => [0, 109, 144, 161, 179]]);

    hrBasisMigration()->up();
    expect(hrBasisOf($older))->toBe('explicit')
        ->and(hrBasisOf($newer))->toBe('max_hr')
        ->and(hrBasisOf($later))->toBe('explicit')
        ->and(hrBasisOf($only))->toBe('max_hr');

    // 22:30 UTC on the 17th is already the 18th in Belgrade, and still the 17th in Los Angeles
    $this->travelTo(CarbonImmutable::parse('2026-06-17 22:30:00', 'UTC'));
    $sets = ['2026-01-01' => [0, 120, 148, 163, 178], '2026-06-18' => [0, 109, 144, 161, 179]];
    $east = hrBasisAthlete(185, null, $sets);
    $west = hrBasisAthlete(185, null, $sets, ['timezone' => 'America/Los_Angeles']);

    hrBasisMigration()->up();
    expect(hrBasisOf($east))->toBe('max_hr')->and(hrBasisOf($west))->toBe('explicit');
});

it('changes that one word only: no bound, no label, no time stamp, and no profile without a set', function () {
    $athlete = hrBasisAthlete(190, 'threshold_hr', ['2026-01-01' => [0, 146, 155, 163, 172], '2026-05-01' => [0, 130, 150, 163, 176]]);
    $without = hrBasisAthlete(190, 'threshold_hr', []);
    $nobody = F::user();
    $this->travel(3)->days();
    $zones = fn () => HrZone::forUser($athlete)->orderBy('id')->get()->map->getAttributes()->all();
    $before = [$zones(), AthleteProfile::forUser($athlete)->first()->getAttributes()];

    hrBasisMigration()->up();

    $after = AthleteProfile::forUser($athlete)->first()->getAttributes();
    expect($zones())->toBe($before[0])
        ->and($after)->toBe(array_merge($before[1], ['hr_basis' => 'explicit']))
        ->and($after['updated_at'])->toBe($before[1]['updated_at'])
        ->and(hrBasisOf($without))->toBe('threshold_hr')
        ->and(AthleteProfile::forUser($nobody)->exists())->toBeFalse();

    // run again, it finds nothing to change
    hrBasisMigration()->up();
    expect(AthleteProfile::forUser($athlete)->first()->getAttributes())->toBe($after);
});

it('leaves the profile as the API then describes it', function () {
    $athlete = hrBasisAthlete(185, 'threshold_hr', ['2026-01-01' => [0, 109, 144, 161, 179]]);
    hrBasisMigration()->up();

    $out = $this->actingAs($athlete)->getJson('/api/v1/profile/training')->assertOk()->json();
    expect($out['anchors']['hr_basis'])->toBe('max_hr')
        ->and(array_map(fn ($z) => [$z['lo'], $z['hi']], $out['zones']['hr']['zones']))
        ->toBe(array_map(fn ($z) => [$z['lo'], $z['hi']], $out['zones']['hr']['suggestion']['zones']));
});
