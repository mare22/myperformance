<?php

use App\Models\Activity;
use App\Models\InboxState;
use App\Models\SessionRpe;
use App\Models\StrengthSession;
use App\Models\WellnessCheckin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Training\TrainingFixture as F;

/*
| Za upis (GET /api/v1/wellness/inbox, PUT/DELETE /api/v1/wellness/inbox/{kind}/{ident}): what is
| open is derived on the server from the rules it ships - unrated sessions over five minutes from
| the last 48 h counted from the activity's START (never from when it arrived), a gym session
| with no exercises, today's check-in from 04:00 to 14:00 - and only what the user closed is
| stored. Skip is undoable. Another user's sessions never appear and their keys are a 404.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    // Wednesday 2026-06-17, 10:00 in Belgrade: inside the check-in hours
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
});

it('asks about sessions from their start for 48 hours, not from when they arrived', function () {
    $inside = F::run($this->user, '2026-06-16');                     // started yesterday 07:30
    $outside = F::run($this->user, '2026-06-15');                    // started 50.5 h ago: backlog
    // synced just now, but run ten days ago: never a card (a backfill must not flood the sheet)
    F::run($this->user, '2026-06-07', ['created_at' => now(), 'detail_synced_at' => now()]);
    F::run($this->user, '2026-06-16', ['moving_time_s' => 240]);     // under five minutes
    F::run($this->user, '2026-06-16', ['commute' => true]);          // a commute

    $res = $this->actingAs($this->user)->getJson('/api/v1/wellness/inbox')->assertOk()->json();
    $activities = collect($res['items'])->where('kind', 'activity');

    expect($activities->pluck('activity.id')->all())->toBe([$inside->id])
        ->and($activities->first()['needs'])->toBe(['rpe'])
        ->and($activities->first()['figures'])->toBe(['distance', 'moving_time', 'pace', 'elevation', 'average_heartrate'])
        ->and($res['backlog']['sessions'][0]['id'])->toBe($outside->id)
        ->and($res['rules'])->toMatchArray(['window_hours' => 48, 'min_moving_s' => 300, 'checkin_hours' => [4, 14], 'cap' => 5,
            'window_from' => 'activity_start'])
        ->and($res['checkin']['due'])->toBeTrue()
        // chronological: yesterday's run, then the check-in that opened at 04:00 today
        ->and(collect($res['items'])->pluck('kind')->all())->toBe(['activity', 'checkin'])
        ->and($res['pending'])->toBe(2);
});

it('asks a gym session for its exercises until a strength session exists, and leaves when the data answers', function () {
    $gym = F::gym($this->user, '2026-06-16');
    $run = F::run($this->user, '2026-06-16');
    $this->actingAs($this->user);

    $item = collect($this->getJson('/api/v1/wellness/inbox')->json('items'))->firstWhere('key', "activity/{$gym->id}");
    expect($item['needs'])->toBe(['rpe', 'strength'])
        ->and($item['figures'])->not->toContain('distance', 'pace', 'elevation');

    StrengthSession::factory()->for($this->user)->create(['activity_id' => $gym->id, 'local_date' => '2026-06-16', 'sentence' => "čučanj 5x5 80\nplank"]);
    SessionRpe::factory()->for($this->user)->create(['activity_id' => $run->id, 'rpe' => 4, 'local_date' => '2026-06-16']);
    $res = $this->getJson('/api/v1/wellness/inbox')->json();
    $gymItem = collect($res['items'])->firstWhere('key', "activity/{$gym->id}");

    expect($gymItem['needs'])->toBe(['rpe'])
        ->and($gymItem['have']['strength_line'])->toBe('čučanj 5x5 80')
        ->and(collect($res['settled'])->firstWhere('key', "activity/{$run->id}")['have']['rpe'])->toBe(4);
});

it('stores only what the user closed; skip is undoable and Save does not need the rating', function () {
    $run = F::run($this->user, '2026-06-16');
    $this->actingAs($this->user);

    $this->putJson("/api/v1/wellness/inbox/activity/{$run->id}", ['state' => 'skipped'])->assertCreated()
        ->assertJsonPath('mark.state', 'skipped')->assertJsonPath('inbox.counts.activities', 0);
    $this->putJson("/api/v1/wellness/inbox/activity/{$run->id}", ['state' => 'skipped'])->assertOk();
    expect(InboxState::query()->count())->toBe(1);

    $this->deleteJson("/api/v1/wellness/inbox/activity/{$run->id}")->assertOk()->assertJsonPath('reopened', true)
        ->assertJsonPath('inbox.counts.activities', 1);

    $this->putJson('/api/v1/wellness/inbox/checkin/'.F::TODAY, ['state' => 'saved'])->assertCreated();
    $res = $this->getJson('/api/v1/wellness/inbox')->json();
    expect($res['checkin']['due'])->toBeFalse()->and($res['checkin']['done'])->toBe('saved')
        ->and(collect($res['settled'])->firstWhere('kind', 'checkin')['done'])->toBe('saved');

    $this->putJson("/api/v1/wellness/inbox/activity/{$run->id}", ['state' => 'later'])->assertStatus(422)->assertJsonPath('errors.state.0', 'in');
});

it('opens the check-in from 04:00 to 14:00 while nothing of today is answered, and always says its state', function () {
    $this->actingAs($this->user);
    WellnessCheckin::factory()->for($this->user)->create(['local_date' => F::TODAY, 'sleep_quality' => 4, 'fatigue' => null,
        'soreness' => null, 'stress' => null, 'mood' => null]);
    $res = $this->getJson('/api/v1/wellness/inbox')->json('checkin');
    expect($res['logged'])->toBeTrue()->and($res['answered'])->toBe(1)->and($res['due'])->toBeFalse();

    WellnessCheckin::query()->delete();
    $this->travelTo(CarbonImmutable::parse('2026-06-17 13:30:00', 'UTC')); // 15:30 in Belgrade
    $late = $this->getJson('/api/v1/wellness/inbox')->json();
    expect($late['checkin']['due'])->toBeFalse()
        ->and($late['checkin']['window']['passed'])->toBeTrue()
        ->and(collect($late['items'])->where('kind', 'checkin'))->toBeEmpty();
});

it('never shows another user\'s sessions and answers 404 for their keys', function () {
    $theirs = F::run(F::user(), '2026-06-16');
    $this->actingAs($this->user);

    expect(collect($this->getJson('/api/v1/wellness/inbox')->json('items'))->where('kind', 'activity'))->toBeEmpty();
    $this->putJson("/api/v1/wellness/inbox/activity/{$theirs->id}", ['state' => 'skipped'])->assertNotFound();
    $this->deleteJson("/api/v1/wellness/inbox/activity/{$theirs->id}")->assertNotFound();
    $this->putJson('/api/v1/wellness/inbox/checkin/2026-02-30', ['state' => 'saved'])->assertNotFound();
    expect(DB::table('inbox_states')->count())->toBe(0)
        ->and(Activity::query()->count())->toBe(0);
});
