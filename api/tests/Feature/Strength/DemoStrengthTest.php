<?php

use App\Domain\Strength\Payloads\ExerciseSearchPayload;
use App\Domain\Strength\Payloads\MaxesPayload;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Domain\Training\Payloads\Context;
use App\Models\StrengthMax;
use App\Models\StrengthSession;
use App\Models\StrengthSet;
use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
| The demo season's gym half (Database\Seeders\DemoStrength via mp:demo-seed): manual sessions on
| the synthetic WeightTraining activities with every shape of set (bodyweight null kg, seconds,
| distance, per side), an exercise book with Serbian aliases, a pending sentence, a standalone
| session, and tested singles for squat and deadlift but not bench (both max-card variants). And
| the Strength page has every state to show: a rising, a level and a falling exercise, one done
| once, a session of ten sets, new records, muscles fresh, fading, stale and never trained; and
| one gym activity every kind of exercise card.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-demo-strength-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->travelTo(CarbonImmutable::parse('2026-11-13 20:00:00', 'Europe/Belgrade'));
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

it('fills the demo season with gym sessions, a book with Serbian aliases and both max-card variants', function () {
    User::factory()->create(['email' => 'e2e-anchor@example.com']);
    $user = User::factory()->withTwoFactor()->create(['email' => 'e2e-strength@example.com', 'timezone' => 'Europe/Belgrade']);
    expect(Artisan::call('mp:demo-seed', ['email' => $user->email, '--seed' => 7, '--days' => 112, '--today' => '2026-11-13', '--json' => true]))->toBe(0);
    $out = json_decode(Artisan::output(), true);
    expect($out['season']['strength']['sessions'])->toBeGreaterThan(5)
        ->and($out['season']['strength'])->toMatchArray(['pending' => 1, 'standalone' => 1, 'maxes' => 2]);

    $sets = StrengthSet::query()->forUser($user);
    expect((clone $sets)->whereNull('weight_kg')->whereNotNull('reps')->exists())->toBeTrue()   // bodyweight
        ->and((clone $sets)->whereNotNull('seconds')->exists())->toBeTrue()                     // plank
        ->and((clone $sets)->whereNotNull('distance_m')->whereNotNull('weight_kg')->exists())->toBeTrue()   // carry
        ->and((clone $sets)->where('per_side', true)->exists())->toBeTrue()
        ->and((clone $sets)->where('kind', 'warmup')->exists())->toBeTrue();
    expect(StrengthSession::query()->forUser($user)->where('status', 'pending')->count())->toBe(1)
        ->and(StrengthSession::query()->forUser($user)->whereNull('activity_id')->count())->toBe(1)
        ->and(StrengthSession::query()->forUser($user)->where('source', 'manual')->where('status', 'parsed')->count())->toBeGreaterThan(5)
        ->and(UserExercise::query()->forUser($user)->where('key', 'Back_Squat')->first()->aliases)->toContain('čučanj')
        ->and(StrengthMax::query()->forUser($user)->count())->toBe(2);

    $this->actingAs($user);
    $ctx = Context::for($user);
    $cards = collect(MaxesPayload::build($ctx)['cards'])->keyBy('exercise_id');
    expect($cards['Back_Squat']['one_rm']['weight_kg'])->toEqual(110)
        ->and($cards['Back_Squat']['percentages'])->toHaveCount(13)
        ->and($cards['Barbell_Deadlift']['one_rm']['weight_kg'])->toEqual(140)
        ->and($cards['Barbell_Bench_Press_-_Medium_Grip']['one_rm'])->toBeNull()
        ->and($cards['Barbell_Bench_Press_-_Medium_Grip']['percentages'])->toBe([])
        ->and($cards['Barbell_Bench_Press_-_Medium_Grip']['heaviest']['reps'])->toBeGreaterThan(1);
    expect(WeeksPayload::build($ctx, [])['first_logged_week'])->not->toBeNull();
    expect(ExerciseSearchPayload::search($ctx, ['q' => 'cucanj'])['results'][0]['exercise_id'])->toBe('Back_Squat');

    // the Strength page: every measure, and a line that rises, holds, falls or is not there
    $page = $this->getJson('/api/v1/strength/overview')->assertOk()->json();
    $rows = collect($page['exercises'])->keyBy('name');
    expect($rows['Back Squat'])->toMatchArray(['measure' => 'weight_reps', 'added_load' => false, 'direction' => 'up', 'regular' => true])
        ->and($rows['Barbell Deadlift']['direction'])->toBe('up')
        ->and($rows['Barbell Bench Press - Medium Grip']['direction'])->toBe('up')
        ->and($rows['Standing Military Press'])->toMatchArray(['direction' => 'down', 'regular' => true])
        ->and($rows["Farmer's Walk"])->toMatchArray(['measure' => 'distance', 'direction' => 'level'])
        ->and($rows['Plank'])->toMatchArray(['measure' => 'time', 'direction' => 'up'])
        ->and($rows['Pullups'])->toMatchArray(['measure' => 'reps', 'added_load' => true])
        ->and($rows['Weighted Pull Ups'])->toMatchArray(['measure' => 'weight_reps', 'added_load' => true, 'direction' => 'up'])
        ->and($rows['Bulgarian Split Squat'])->toMatchArray(['per_side' => true, 'limb' => 'leg'])
        // done once: no direction, no line, not a regular
        ->and($rows['Front Squat (Clean Grip)'])->toMatchArray(['direction' => null, 'trend' => null, 'regular' => false]);
    $squatTrend = $rows['Back Squat']['trend'];
    $pressTrend = $rows['Standing Military Press']['trend'];
    expect(end($squatTrend))->toBeGreaterThan($squatTrend[0])
        ->and(end($pressTrend))->toBeLessThan($pressTrend[0]);

    // the last session is the one at home, and the lifts that climbed set records in the last six weeks
    expect($page['last_session'])->toMatchArray(['activity_id' => null, 'time' => '07:15'])
        ->and($page['last_session']['user_exercise_ids'])->toHaveCount(3)
        ->and(array_column($page['new_records'], 'name'))->toContain('Back Squat', 'Barbell Deadlift', 'Barbell Bench Press - Medium Grip')
        ->and(array_column($page['new_records'], 'name'))->not->toContain('Standing Military Press', 'Front Squat (Clean Grip)');

    // one gym activity of the last days has every kind of exercise card
    $gym = StrengthSession::query()->where('status', 'parsed')->whereNotNull('activity_id')
        ->whereHas('exercises', fn ($q) => $q->where('name', 'Band Pull Apart'))->sole();
    expect($gym->local_date->diffInDays(CarbonImmutable::parse('2026-11-13')))->toBeLessThan(14);
    $cards = collect($this->getJson("/api/v1/strength/activities/{$gym->activity_id}")->assertOk()->json('session.cards'))->keyBy('name');
    expect($cards->map(fn (array $c) => [$c['count'], $c['load'], $c['limb'], $c['per_side']])->all())->toBe([
        'Barbell Deadlift' => ['reps', 'weight', null, false],
        'Barbell Bench Press - Medium Grip' => ['reps', 'weight', null, false],
        'Weighted Pull Ups' => ['reps', 'weight', 'arm', false],
        'Bulgarian Split Squat' => ['reps', 'weight', 'leg', true],
        "Farmer's Walk" => ['distance', 'weight', 'arm', false],
        'Pushups' => ['reps', 'bodyweight', 'arm', false],
        'Plank' => ['time', 'bodyweight', 'side', false],
        'Band Pull Apart' => ['reps', 'band', 'arm', false],
    ])
        ->and($cards['Weighted Pull Ups']['added_load'])->toBeTrue()
        // the ladder ends on the heaviest set it was ever done with, the carry never changes
        ->and($cards['Barbell Bench Press - Medium Grip']['headline'])->toMatchArray(['unit' => 'kg', 'record' => true])
        ->and($cards['Barbell Bench Press - Medium Grip']['sets'])->toHaveCount(10)
        ->and($cards["Farmer's Walk"]['headline'])->toBe(['unit' => 'kg', 'value' => 48, 'record' => false]);

    // muscles in every state, and some never trained: a dash, not a zero
    $muscles = collect($page['muscles'])->keyBy('muscle');
    expect($muscles->pluck('state')->unique()->filter()->sort()->values()->all())->toBe(['fading', 'fresh', 'stale'])
        ->and($muscles['lats']['state'])->toBe('fresh')
        ->and($muscles['neck'])->toMatchArray(['last_date' => null, 'days' => null, 'hard_sets' => null, 'state' => null])
        ->and($muscles['glutes']['state'])->toBeNull()
        ->and($muscles->where('pinned', true))->toHaveCount(5);

    // the exercise screens: an estimate beside what was lifted, ten sets, a hold, a first time
    $progress = fn (string $name) => $this->getJson('/api/v1/strength/exercises/'.$rows[$name]['user_exercise_id'].'/progress')->assertOk()->json();
    $squat = $progress('Back Squat');
    expect($squat['chart']['kind'])->toBe('estimate')
        ->and($squat['estimate']['kg'])->toBeGreaterThan(90)->toBeLessThan(115)
        // the tested single is a record and a point of the line, and no session
        ->and($squat['records'][0])->toMatchArray(['reps' => 1, 'set' => ['weight_kg' => 110, 'reps' => 1, 'seconds' => null, 'distance_m' => null, 'per_side' => false]])
        ->and(collect($squat['chart']['points'])->firstWhere('value', 110)['top']['reps'])->toBe(1)
        ->and(collect($squat['last']['sets'])->where('kind', 'warmup')->where('top', true)->all())->toBe([]);
    $bench = $progress('Barbell Bench Press - Medium Grip');
    expect($bench['last']['sets'])->toHaveCount(10)
        ->and(array_column($bench['last']['sets'], 'top'))->toBe([false, false, false, false, false, false, false, false, false, true])
        ->and($bench['last']['top']['weight_kg'])->toEqual($bench['last']['sets'][9]['weight_kg']);
    $plank = $progress('Plank');
    expect($plank['chart'])->toMatchArray(['kind' => 'top', 'unit' => 's'])
        ->and($plank['estimate'])->toBeNull()
        ->and($plank['records'])->toHaveCount(1);
    $front = $progress('Front Squat (Clean Grip)');
    expect($front['sessions'])->toBe([])
        ->and($front['records'])->toBe([])
        ->and($front['last']['sets'])->toHaveCount(3);
});
