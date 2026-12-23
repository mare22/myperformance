<?php

use App\Domain\Plans\Payloads\PlanPayload;
use App\Domain\Plans\Payloads\SeasonPayload;
use App\Domain\Training\Payloads\Context;
use App\Domain\Wellness\Inbox;
use App\Domain\Wellness\Journal;
use App\Domain\Wellness\Payloads\BodyPayload;
use App\Models\Activity;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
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
| of check-ins with gaps, ratings, an open injury with its thread, a closed one and a cold; with
| --unsynced, the unknown state.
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

it('seeds an injury that is still open with its thread, one that is over with its closing note, and a short cold', function () {
    $user = demoPlanSeed();
    [$body, $closed, $rows, $trained] = UserScope::actingAs($user, function () use ($user) {
        $ctx = Context::for($user);

        return [BodyPayload::build($ctx, []), Journal::closed($ctx), JournalFollowup::query()->orderBy('id')->get(),
            Activity::query()->pluck('local_date')->map(fn ($d) => $d->format('Y-m-d'))->unique()->values()->all()];
    });

    // the Achilles since 8 November: four rows, one day left out, today still to be written
    $card = $body['open'][0];
    expect($body['open'])->toHaveCount(1)
        ->and($card['entry'])->toMatchArray(['type' => 'injury', 'area' => 'achilles', 'side' => 'right', 'date' => '2026-11-08', 'day' => 6, 'followups' => 4])
        ->and($card['entry']['last'])->toBe(['date' => '2026-11-12', 'rating' => 2])
        ->and(array_column($card['series'], 'rating'))->toBe([4, 5, 3, null, 2, null])
        ->and([$card['ask'], $card['quiet_days']])->toBe([null, 1])
        ->and($body['closed'])->toBe(['count' => 2]);
    // its first row opens it in the diary, so the entry is not listed a second time
    $began = collect($body['days'])->firstWhere('date', '2026-11-08')['items'];
    expect(array_column($began, 'kind'))->toBe(['followup'])
        ->and($began[0]['followup'])->toMatchArray(['opens' => true, 'rating' => 4])
        ->and($began[0]['entry']['area'])->toBe('achilles');

    // the calf: ten days, closed with a note; the cold: five days, closed on a day at 0
    $over = collect($closed['entries'])->keyBy('type');
    expect($closed['entries'])->toHaveCount(2)
        ->and($over['injury'])->toMatchArray(['area' => 'calf', 'side' => 'left', 'date' => '2026-09-14', 'resolved' => true, 'resolved_on' => '2026-09-23', 'day' => 10, 'followups' => 8])
        ->and($over['injury']['last'])->toBe(['date' => '2026-09-22', 'rating' => 0])
        ->and($over['illness'])->toMatchArray(['resolved' => true, 'day' => 5, 'followups' => 6])
        ->and($over['illness']['last'])->toBe(['date' => $over['illness']['resolved_on'], 'rating' => 0]);
    $closings = $rows->filter(fn ($r) => $r->kind->value === 'closed');
    expect($rows)->toHaveCount(18)
        ->and($closings->map(fn ($r) => [$r->journal_entry_id, $r->local_date->format('Y-m-d'), $r->rating, $r->training])->values()->all())->toBe([
            [$over['injury']['id'], '2026-09-23', null, null], [$over['illness']['id'], $over['illness']['resolved_on'], null, null]])
        ->and($closings->pluck('note')->filter()->count())->toBe(2)
        ->and($rows->where('journal_entry_id', $over['illness']['id'])->pluck('symptoms')->filter()->first())->toBe(['throat', 'nose'])
        ->and($rows->where('journal_entry_id', $over['injury']['id'])->pluck('symptoms')->filter()->all())->toBe([]);

    // a day's training agrees with the season: something only on a day that has an activity
    foreach ($rows->filter(fn ($r) => $r->kind->value === 'log') as $row) {
        expect(in_array($row->training->value, ['none', 'could_not'], true))->toBe(! in_array($row->local_date->format('Y-m-d'), $trained, true));
    }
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
