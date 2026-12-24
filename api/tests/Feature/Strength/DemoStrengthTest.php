<?php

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
| session, and tested singles for squat and deadlift but not bench (both max-card variants).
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
    expect($this->getJson('/api/v1/strength/exercises?q=cucanj')->json('results.0.exercise_id'))->toBe('Back_Squat');
});
