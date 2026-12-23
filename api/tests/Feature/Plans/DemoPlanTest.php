<?php

use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\Payloads\SeasonPayload;
use App\Domain\Training\Payloads\Context;
use App\Domain\Wellness\Inbox;
use App\Models\JournalEntry;
use App\Models\LifeEvent;
use App\Models\Scopes\UserScope;
use App\Models\User;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
| The demo season (mp:demo-seed) carries every state the plan, season and wellness screens draw:
| weeks of every kind, a skipped, a moved and a missed session, races, two life events, six weeks
| of check-ins with gaps, ratings and a niggle; with --unsynced, the unknown state.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-demo-plan-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->travelTo(CarbonImmutable::parse('2026-11-13 20:00:00', 'Europe/Belgrade'));
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

function demoPlanSeed(array $extra = []): User
{
    User::factory()->create(); // the first test user is id 1, and the seed never fills id 1
    $user = User::factory()->withTwoFactor()->create(['email' => 'e2e-shots-plan-'.bin2hex(random_bytes(3)).'@example.com']);
    $code = Artisan::call('mp:demo-seed', ['email' => $user->email, '--seed' => 7, '--days' => 70, '--today' => '2026-11-13'] + $extra);
    expect($code)->toBe(0, Artisan::output());

    return $user;
}

it('seeds a plan with weeks of every kind and sessions skipped, moved and missed', function () {
    $user = demoPlanSeed();
    [$plan, $season, $inbox] = UserScope::actingAs($user, function () use ($user) {
        $ctx = Context::for($user);
        $weeks = [];
        $plan = PlanPayload::build($ctx);
        foreach ($plan['weeks'] as $w) {
            $weeks[] = PlanPayload::build($ctx, ['week' => (string) $w['week_index']])['week'];
        }

        return [['payload' => $plan, 'weeks' => $weeks], SeasonPayload::build($ctx), Inbox::build($ctx)];
    });
    $statuses = collect($plan['weeks'])->flatMap(fn ($w) => $w['sessions'])->pluck('status')->countBy();

    expect(collect($plan['payload']['weeks'])->pluck('kind')->unique()->sort()->values()->all())
        ->toBe(['build', 'deload', 'peak', 'race', 'recovery', 'taper'])
        ->and($statuses['skipped'] ?? 0)->toBe(1)
        ->and($statuses['moved'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($statuses['missed'] ?? 0)->toBe(1)
        ->and($statuses['done'] ?? 0)->toBeGreaterThan(5)
        ->and($plan['payload']['goal_race']['priority'])->toBe('A')
        ->and($plan['payload']['focus']['reason'])->toBe('today');

    // the season starts with the plan: the 10K seven weeks ago is before it
    expect(collect($season['races'])->pluck('priority')->all())->toBe(['C', 'A'])
        ->and($season['events'])->toHaveCount(2)
        ->and(collect($season['weeks'])->last()['kind'])->toBe('recovery')
        ->and($season['projection']['tier'])->toBe('C');

    UserScope::actingAs($user, function () {
        expect(LifeEvent::query()->count())->toBe(2)
            ->and(WellnessCheckin::query()->where('local_date', '>=', '2026-10-03')->count())->toBeGreaterThan(20)->toBeLessThan(42)
            ->and(JournalEntry::query()->where('type', 'injury')->where('resolved', false)->count())->toBe(1);
    });
    expect($inbox['rules']['cap'])->toBe(5);
});

it('shows the unknown state when the watch has not synced for two days', function () {
    $user = demoPlanSeed(['--unsynced' => 2]);
    $plan = UserScope::actingAs($user, fn () => PlanPayload::build(Context::for($user), ['date' => '2026-11-12']));
    $yesterday = collect($plan['week']['sessions'])->where('date', '2026-11-12')->reject(fn ($s) => $s['is_rest'])->first();

    expect($plan['freshness']['last_activity_date'])->toBeLessThan('2026-11-12')
        ->and($yesterday)->not->toBeNull()
        ->and($yesterday['is_key'])->toBeTrue()
        ->and($yesterday['status'])->toBe('unknown');
});
