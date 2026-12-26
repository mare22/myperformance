<?php

use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\TrainingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\AiFixture as F;
use Tests\Feature\Ai\McpFixture;

/*
| A plan change the coach proposed is a stored row until the athlete taps Prihvati: accepting
| applies the exact diff through the plan writers, all or nothing, and only while the plan is as
| the proposal saw it (409 stale / day_is_over otherwise); Odbij closes it. Each proposal links
| back to the chat message whose run made it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    // Wednesday 10 June 2026, morning in Belgrade
    $this->travelTo(CarbonImmutable::parse('2026-06-10 07:00', 'UTC'));
    $this->user = F::user();
    F::enable($this->user);
    $this->plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-06-08', 'end_date' => '2026-06-21', 'status' => 'active']);
    $this->w1 = PlanWeek::factory()->for($this->plan)->create(['user_id' => $this->user->id, 'week_index' => 1, 'start_date' => '2026-06-08', 'end_date' => '2026-06-14']);
    $this->w2 = PlanWeek::factory()->for($this->plan)->create(['user_id' => $this->user->id, 'week_index' => 2, 'start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    $s = fn (PlanWeek $w, string $date, array $a = []) => PlanSession::factory()->create($a + [
        'plan_week_id' => $w->id, 'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'local_date' => $date, 'seq' => 1,
    ]);
    $this->past = $s($this->w1, '2026-06-09');
    $this->tempo = $s($this->w1, '2026-06-11', ['title' => 'Tempo.', 'dose_text' => '13km', 'load_planned' => 90.0, 'is_key' => true]);
    $this->long = $s($this->w1, '2026-06-13', ['title' => 'Long run.', 'dose_text' => '20km', 'load_planned' => 120.0]);
    $this->easy = $s($this->w2, '2026-06-16');
    $this->spare = $s($this->w2, '2026-06-18');

    // the chat run that proposes: a thread, its assistant message, a chat token
    $this->thread = ChatThread::factory()->for($this->user)->create();
    $this->token = McpFixture::token($this->user, AiRunToken::SCOPE_CHAT, null, ['chat_thread_id' => $this->thread->id]);
    $this->job = AiJob::forUser($this->user)->latest('id')->first();
    $this->message = ChatMessage::factory()->for($this->user)->create(['chat_thread_id' => $this->thread->id, 'ai_job_id' => $this->job->id, 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Predlog.']]]);
});
afterEach(fn () => F::cleanup());

function proposeTraining(array $changes): int
{
    $out = McpFixture::read(test()->token, 'propose_plan_change', [
        'summary' => 'Pomeri tempo, skrati dugi.', 'why' => 'Umor 71.', 'gives_up' => 'Manje obima ove nedelje.', 'changes' => $changes,
    ]);
    test()->flushHeaders();
    test()->actingAs(test()->user);

    return (int) $out['proposal_id'];
}

it('lists a pending proposal with its link to the chat message, and applies it all on Prihvati', function () {
    $id = proposeTraining([
        ['op' => 'move', 'session_id' => $this->tempo->id, 'date' => '2026-06-12'],
        ['op' => 'change', 'session_id' => $this->long->id, 'dose' => '16km', 'load_planned' => 100],
        ['op' => 'add', 'date' => '2026-06-17', 'sport_type' => 'Run', 'dose' => '8km', 'title' => 'Lagano.'],
        ['op' => 'remove', 'session_id' => $this->spare->id],
        ['op' => 'skip', 'session_id' => $this->easy->id, 'skip_reason' => 'travel'],
    ]);

    $list = $this->getJson('/api/v1/ai/proposals')->assertOk();
    expect($list->json('proposals.0'))->toMatchArray([
        'id' => $id, 'kind' => 'training_plan', 'status' => 'pending', 'applicable' => true, 'problems' => [],
        'thread_id' => $this->thread->id, 'run_id' => $this->job->id, 'message_id' => $this->message->id, 'training_plan_id' => $this->plan->id,
    ]);
    $this->getJson("/api/v1/ai/threads/{$this->thread->id}")->assertJsonPath('messages.0.proposal_ids', [$id])->assertJsonPath('thread.pending_proposals', 1);
    expect(PlanSession::forUser($this->user)->find($this->tempo->id)->local_date->format('Y-m-d'))->toBe('2026-06-11');

    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertOk()
        ->assertJsonPath('proposal.status', 'accepted')
        ->assertJsonPath('applied', ['moved' => 1, 'changed' => 1, 'added' => 1, 'removed' => 1, 'skipped' => 1]);

    $tempo = PlanSession::forUser($this->user)->find($this->tempo->id);
    $long = PlanSession::forUser($this->user)->find($this->long->id);
    $added = PlanSession::forUser($this->user)->where('local_date', '2026-06-17')->first();
    expect($tempo->local_date->format('Y-m-d'))->toBe('2026-06-12')->and($tempo->is_key)->toBeTrue()
        ->and($long->dose_text)->toBe('16km')->and($long->distance_max_m)->toBe(16000.0)->and($long->load_planned)->toBe(100.0)
        ->and($added)->not->toBeNull()->and($added->plan_week_id)->toBe($this->w2->id)->and($added->distance_min_m)->toBe(8000.0)
        ->and($added->load_planned)->toBeNull()
        ->and(PlanSession::forUser($this->user)->find($this->spare->id))->toBeNull()
        ->and(PlanSession::forUser($this->user)->find($this->easy->id)->skip_reason->value)->toBe('travel');

    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertStatus(409)->assertJson(['code' => 'not_pending', 'status' => 'accepted']);
    $this->postJson("/api/v1/ai/proposals/{$id}/reject")->assertStatus(409);
});

it('refuses Prihvati with 409 when the plan changed since, and applies nothing', function () {
    $id = proposeTraining([
        ['op' => 'change', 'session_id' => $this->long->id, 'dose' => '16km'],
        ['op' => 'move', 'session_id' => $this->tempo->id, 'date' => '2026-06-12'],
    ]);
    PlanSession::forUser($this->user)->whereKey($this->long->id)->update(['dose_text' => '22km']);

    $this->getJson("/api/v1/ai/proposals/{$id}")->assertOk()->assertJsonPath('proposal.applicable', false)
        ->assertJsonPath('proposal.problems', [['index' => 0, 'op' => 'change', 'problem' => 'changed', 'fields' => ['dose']]]);
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertStatus(409)->assertJsonPath('code', 'stale');

    expect(PlanSession::forUser($this->user)->find($this->tempo->id)->local_date->format('Y-m-d'))->toBe('2026-06-11')
        ->and(PlanProposal::forUser($this->user)->find($id)->status->value)->toBe('pending');

    // a session deleted since: gone
    $other = proposeTraining([['op' => 'remove', 'session_id' => $this->easy->id]]);
    PlanSession::forUser($this->user)->whereKey($this->easy->id)->delete();
    $this->postJson("/api/v1/ai/proposals/{$other}/accept")->assertStatus(409)->assertJsonPath('problems.0.problem', 'gone');
});

it('refuses Prihvati for a day that is over by now', function () {
    $id = proposeTraining([['op' => 'move', 'session_id' => $this->tempo->id, 'date' => '2026-06-12']]);
    $this->travelTo(CarbonImmutable::parse('2026-06-12 10:00', 'UTC'));

    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertStatus(409)->assertJsonPath('code', 'day_is_over');
    expect(PlanSession::forUser($this->user)->find($this->tempo->id)->local_date->format('Y-m-d'))->toBe('2026-06-11');
});

it('applies a meal plan proposal through the meal plan\'s writer, and never moves an entry a logged meal points at', function () {
    $plan = MealPlan::factory()->for($this->user)->create(['week_start' => '2026-06-08', 'week_end' => '2026-06-14']);
    $e = fn (string $date, string $slot, int $n, array $a = []) => MealPlanEntry::factory()->create($a + [
        'meal_plan_id' => $plan->id, 'user_id' => $this->user->id, 'local_date' => $date, 'slot' => $slot, 'n' => $n,
        'entry_key' => MealPlanEntry::keyFor($date, $slot, $n),
    ]);
    $lunch = $e('2026-06-11', 'lunch', 1);
    $dinner = $e('2026-06-11', 'dinner', 1);
    $snack = $e('2026-06-12', 'snack', 1);
    $today = $e('2026-06-10', 'dinner', 1);
    Meal::factory()->for($this->user)->create(['local_date' => '2026-06-10', 'meal_plan_entry_id' => $today->id]);

    $out = McpFixture::read($this->token, 'propose_meal_plan_change', ['summary' => 'Više proteina.', 'why' => 'Fali 30 g.', 'week' => '2026-06-10', 'changes' => [
        ['op' => 'add', 'date' => '2026-06-12', 'slot' => 'breakfast', 'sentence' => '3 synthetic jaja'],
        ['op' => 'change', 'entry_id' => $lunch->id, 'servings' => 1.5],
        ['op' => 'change', 'entry_id' => $dinner->id, 'slot' => 'lunch', 'title' => 'Pomereno'],
        ['op' => 'remove', 'entry_id' => $snack->id],
    ]]);
    $this->flushHeaders();
    $this->actingAs($this->user);
    $id = (int) $out['proposal_id'];

    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertOk()->assertJsonPath('applied', ['added' => 1, 'changed' => 2, 'removed' => 1, 'skipped' => 0]);
    expect(MealPlanEntry::forUser($this->user)->where('local_date', '2026-06-12')->where('slot', 'breakfast')->value('sentence'))->toBe('3 synthetic jaja')
        ->and(MealPlanEntry::forUser($this->user)->find($lunch->id)->servings)->toBe(1.5)
        ->and(MealPlanEntry::forUser($this->user)->find($dinner->id))->toBeNull()
        ->and(MealPlanEntry::forUser($this->user)->where('local_date', '2026-06-11')->where('slot', 'lunch')->where('title', 'Pomereno')->exists())->toBeTrue()
        ->and(MealPlanEntry::forUser($this->user)->find($snack->id))->toBeNull();

    // today's dinner has a logged meal pointing at it: it can change servings, never move
    $this->actingAs($this->user);
    $out = McpFixture::read($this->token, 'propose_meal_plan_change', ['summary' => 'Kasnije.', 'why' => 'Trening.', 'changes' => [
        ['op' => 'change', 'entry_id' => $today->id, 'slot' => 'snack'],
    ]]);
    $this->flushHeaders();
    $this->actingAs($this->user);
    $this->postJson("/api/v1/ai/proposals/{$out['proposal_id']}/accept")->assertStatus(409)->assertJsonPath('code', 'entry_in_use');
    expect(MealPlanEntry::forUser($this->user)->find($today->id)->slot->value)->toBe('dinner');
});

it('closes a proposal on Odbij with the athlete\'s note', function () {
    $id = proposeTraining([['op' => 'skip', 'session_id' => $this->long->id, 'skip_reason' => 'choice']]);

    $this->postJson("/api/v1/ai/proposals/{$id}/reject", ['note' => 'ipak trčim'])->assertOk()
        ->assertJsonPath('proposal.status', 'rejected')->assertJsonPath('proposal.decision_note', 'ipak trčim');
    expect(PlanSession::forUser($this->user)->find($this->long->id)->skip_reason)->toBeNull();
    $this->getJson('/api/v1/ai/proposals')->assertJsonCount(0, 'proposals');
    $this->getJson('/api/v1/ai/proposals?status=all')->assertJsonCount(1, 'proposals');
    $this->getJson('/api/v1/ai/proposals?status=nope')->assertStatus(422);
});

it('answers 404 to another user\'s proposal and changes nothing of theirs', function () {
    $id = proposeTraining([['op' => 'remove', 'session_id' => $this->long->id]]);
    freshGuards();
    $other = F::user();
    $this->actingAs($other);

    $this->getJson("/api/v1/ai/proposals/{$id}")->assertNotFound();
    $this->postJson("/api/v1/ai/proposals/{$id}/accept")->assertNotFound();
    $this->postJson("/api/v1/ai/proposals/{$id}/reject")->assertNotFound();
    $this->getJson('/api/v1/ai/proposals?status=all')->assertOk()->assertJsonCount(0, 'proposals');
    expect(PlanSession::forUser($this->user)->find($this->long->id))->not->toBeNull()
        ->and(PlanProposal::forUser($this->user)->find($id)->status->value)->toBe('pending');
});
