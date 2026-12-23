<?php

use App\Domain\Ai\ProposalDecisions;
use App\Domain\Plans\Writes\PlanWrites;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Plans\PlanFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| The plan's hand edits (PATCH /api/v1/plan/sessions and the writer behind it): move, skip with a reason and
| undo, re-dose a session ahead, link an activity explicitly, add and remove; versions and 409;
| a day that is over is never rewritten; another user's session is a 404 that changes nothing;
| an accepted AI proposal goes through the same writer.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    $this->block = PlanFixture::block($this->user);
    $this->s = $this->block['s'];
});

/** The status and the error codes a writer refuses with. */
function planRefusal(Closure $write): array
{
    try {
        $write();
    } catch (HttpResponseException $e) {
        return [$e->getResponse()->getStatusCode(), $e->getResponse()->getData(true)['errors'] ?? null];
    }

    return [200, null];
}

it('moves a session ahead to another day, keeps the date first planned and counts it moved once done', function () {
    $id = $this->s['wed2']->id;
    $res = $this->actingAs($this->user)->patchJson("/api/v1/plan/sessions/{$id}", ['date' => '2026-06-19', 'version' => 1])
        ->assertOk()->json();

    expect($res['session']['date'])->toBe('2026-06-19')
        ->and($res['session']['planned_date'])->toBe('2026-06-17')
        ->and($res['session']['moved_by_hand_days'])->toBe(2)
        ->and($res['session']['status'])->toBe('pending')
        ->and($res['written']['version'])->toBe(2)
        ->and($res['session']['version'])->toBe(2)
        ->and($res['session']['edited_at'])->not->toBeNull()
        ->and($res['plan']['week']['week_index'])->toBe(2);

    // run on the new day: moved (+2 from the plan), counted as done too
    F::run($this->user, '2026-06-19', ['distance_m' => 10000.0]);
    $this->travelTo(CarbonImmutable::parse('2026-06-19 20:00:00', 'UTC'));
    $s = collect($this->getJson('/api/v1/plan')->json('week.sessions'))->firstWhere('id', $id);
    expect($s['status'])->toBe('moved')->and($s['day_offset'])->toBe(2);

    // moving it back to its first day clears the mark
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $back = $this->patchJson("/api/v1/plan/sessions/{$id}", ['date' => '2026-06-17'])->assertOk()->json('session');
    expect($back['planned_date'])->toBeNull();
});

it('never rewrites a day that is over, and never moves onto one or out of the plan', function () {
    $this->actingAs($this->user);
    $past = $this->s['tue']->id;
    $ahead = $this->s['thu2']->id;

    $this->patchJson("/api/v1/plan/sessions/{$past}", ['date' => '2026-06-19'])->assertStatus(422)->assertJsonPath('errors.date.0', 'day_is_over');
    $this->patchJson("/api/v1/plan/sessions/{$past}", ['dose' => '5km'])->assertStatus(422)->assertJsonPath('errors.dose.0', 'day_is_over');
    $this->patchJson("/api/v1/plan/sessions/{$ahead}", ['date' => '2026-06-16'])->assertStatus(422)->assertJsonPath('errors.date.0', 'day_is_over');
    $this->patchJson("/api/v1/plan/sessions/{$ahead}", ['date' => '2026-07-05'])->assertStatus(422)->assertJsonPath('errors.date.0', 'no_week');
    expect(planRefusal(fn () => PlanWrites::remove(Context::for($this->user), PlanSession::query()->findOrFail($past))))
        ->toBe([422, ['session' => ['day_is_over']]]);

    expect(PlanSession::query()->find($past)->local_date->format('Y-m-d'))->toBe('2026-06-09')
        ->and(PlanSession::query()->find($ahead)->local_date->format('Y-m-d'))->toBe('2026-06-18');
});

it('skips a session with a reason, past or ahead, and undoes it; never a rest day', function () {
    $this->actingAs($this->user);
    $missed = $this->s['tue']->id;
    $res = $this->patchJson("/api/v1/plan/sessions/{$missed}", ['skip_reason' => 'injury', 'skip_note' => 'List.'])->assertOk()->json();
    expect($res['session']['status'])->toBe('skipped')
        ->and($res['session']['skip_note'])->toBe('List.')
        ->and($res['plan']['week']['counts']['missed'])->toBe(0)
        ->and($res['plan']['week']['counts']['skipped'])->toBe(2);

    $undo = $this->patchJson("/api/v1/plan/sessions/{$missed}", ['skip_reason' => null])->assertOk()->json('session');
    expect($undo['status'])->toBe('missed')->and($undo['skip_note'])->toBeNull();

    $this->patchJson("/api/v1/plan/sessions/{$missed}", ['skip_reason' => 'tired'])->assertStatus(422)->assertJsonPath('errors.skip_reason.0', 'in');
    $this->patchJson("/api/v1/plan/sessions/{$this->s['wed']->id}", ['skip_reason' => 'travel'])
        ->assertStatus(422)->assertJsonPath('errors.skip_reason.0', 'rest_session');
    $this->patchJson("/api/v1/plan/sessions/{$this->s['wed2']->id}", ['skip_note' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.skip_note.0', 'not_skipped');
});

it('edits the dose and words of a session ahead field by field; a dash stays null', function () {
    $this->actingAs($this->user);
    $id = $this->s['sat2']->id;
    $res = $this->patchJson("/api/v1/plan/sessions/{$id}", ['dose' => '<=14km', 'load_planned' => null, 'note' => 'Po osećaju.'])
        ->assertOk()->json('session');

    expect($res['dose_text'])->toBe('<=14km')
        ->and($res['is_ceiling'])->toBeTrue()
        ->and($res['distance_min_m'])->toBeNull()
        ->and($res['distance_max_m'])->toEqual(14000.0)
        ->and($res['load_planned'])->toBeNull()
        ->and($res['note'])->toBe('Po osećaju.')
        ->and($res['title'])->toBe('Long 16'); // not sent, left alone

    $this->patchJson("/api/v1/plan/sessions/{$id}", ['dose' => 'a lot'])->assertStatus(422)->assertJsonPath('errors.dose.0', 'dose_format');
    $this->patchJson("/api/v1/plan/sessions/{$id}", ['load_planned' => '95,5'])->assertOk()->assertJsonPath('session.load_planned', 95.5);
});

it('answers 409 with the row as it is when the version is stale, and writes nothing', function () {
    $this->actingAs($this->user);
    $id = $this->s['sat2']->id;
    $this->patchJson("/api/v1/plan/sessions/{$id}", ['note' => 'one', 'version' => 1])->assertOk();
    $res = $this->patchJson("/api/v1/plan/sessions/{$id}", ['note' => 'two', 'version' => 1])->assertStatus(409)->json();

    expect($res['code'])->toBe('stale')
        ->and($res['version'])->toBe(2)
        ->and($res['current']['note'])->toBe('one')
        ->and(PlanSession::query()->find($id)->note)->toBe('one');
});

it('links a session to an activity explicitly and unlinks it; never another user\'s activity', function () {
    $this->actingAs($this->user);
    $missed = $this->s['tue']->id;
    $ride = Activity::query()->where('local_date', '2026-06-16')->first();

    $res = $this->patchJson("/api/v1/plan/sessions/{$missed}", ['activity_id' => $ride->id])->assertOk()->json('session');
    expect($res['status'])->toBe('done')
        ->and($res['linked_activity_id'])->toBe($ride->id)
        ->and($res['links'][0]['method'])->toBe('explicit');

    $foreign = F::run(F::user(), '2026-06-09');
    $this->patchJson("/api/v1/plan/sessions/{$this->s['mon']->id}", ['activity_id' => $foreign->id])
        ->assertStatus(422)->assertJsonPath('errors.activity_id.0', 'not_found');
    $this->patchJson("/api/v1/plan/sessions/{$this->s['mon']->id}", ['activity_id' => $ride->id])
        ->assertStatus(422)->assertJsonPath('errors.activity_id.0', 'linked_elsewhere');

    $off = $this->patchJson("/api/v1/plan/sessions/{$missed}", ['activity_id' => null])->assertOk()->json('session');
    expect($off['linked_activity_id'])->toBeNull()->and($off['status'])->toBe('missed');
});

it('adds a session ahead and removes it, never on a day that is over', function () {
    $this->actingAs($this->user);
    $ctx = Context::for($this->user);
    $fields = fn (string $date) => PlanWrites::validated(['date' => $date, 'sport_type' => 'Run', 'dose' => '6km', 'title' => 'Shakeout']);

    $made = PlanWrites::add($ctx, $this->block['plan'], $fields('2026-06-19'), 'c-11111111-aaaa');
    expect(PlanSession::query()->where('client_id', 'c-11111111-aaaa')->sole())
        ->id->toBe($made->id)->dose_text->toBe('6km')->title->toBe('Shakeout');

    expect(planRefusal(fn () => PlanWrites::add($ctx, $this->block['plan'], $fields('2026-06-16'), 'c-22222222-bbbb')))
        ->toBe([422, ['date' => ['day_is_over']]]);

    PlanWrites::remove($ctx, $made);
    expect(PlanSession::query()->whereKey($made->id)->exists())->toBeFalse();
});

it('gives another user\'s session a 404 that changes nothing', function () {
    $other = F::user();
    $theirs = PlanFixture::block($other)['s']['sat2'];
    freshGuards();
    $this->actingAs($this->user);

    $this->patchJson("/api/v1/plan/sessions/{$theirs->id}", ['note' => 'mine now'])->assertNotFound();

    $raw = (array) DB::table('plan_sessions')->where('id', $theirs->id)->first();
    expect($raw['note'])->toBeNull()->and($raw['user_id'])->toBe($other->id);
});

it('applies an accepted AI proposal through the same writer and its rules', function () {
    $this->actingAs($this->user);
    $session = PlanSession::query()->findOrFail($this->s['sat2']->id);
    $proposal = PlanProposal::factory()->for($this->user)->create([
        'kind' => 'training_plan', 'training_plan_id' => $this->block['plan']->id, 'status' => 'pending',
        'payload' => ['version' => 1, 'plan_id' => $this->block['plan']->id, 'changes' => [
            ['op' => 'move', 'session_id' => $session->id, 'before' => ProposalDecisions::sessionValues($session), 'after' => ['date' => '2026-06-21']],
            ['op' => 'add', 'session_id' => null, 'before' => null, 'after' => ['date' => '2026-06-19', 'sport_type' => 'Run', 'dose' => '5km', 'title' => 'Easy']],
        ]],
    ]);
    $this->postJson("/api/v1/ai/proposals/{$proposal->id}/accept")->assertOk()->assertJsonPath('applied.moved', 1)->assertJsonPath('applied.added', 1);

    $moved = PlanSession::query()->findOrFail($session->id);
    expect($moved->local_date->format('Y-m-d'))->toBe('2026-06-21')
        ->and($moved->planned_date->format('Y-m-d'))->toBe('2026-06-20')
        ->and($moved->version)->toBe(2)
        ->and($moved->edited_at)->not->toBeNull()
        ->and(PlanSession::query()->where('local_date', '2026-06-19')->value('dose_text'))->toBe('5km');
});
