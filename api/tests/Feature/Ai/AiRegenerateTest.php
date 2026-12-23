<?php

use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\PlanProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Ai\AiFixture as F;

/*
| "Ponovi" in the coach chat: the thread's last answer is asked again. The old answer is replaced
| by a new run on the same athlete's message (its run and cost stay on ai_jobs), its pending
| proposals are superseded, and nothing else in the thread moves. Only the last answer, only once
| it has ended, never while a run is going, never after one of its proposals was accepted.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->user = F::user();
    F::enable($this->user);
    $this->actingAs($this->user);
    $r = $this->postJson('/api/v1/ai/threads', ['message' => 'kako mi ide nedelja?', 'client_id' => $this->cid = (string) Str::uuid()])->assertStatus(202)->json();
    $this->thread = (int) $r['thread']['id'];
    $this->run = (int) $r['run']['id'];
    $this->userMessage = (int) $r['user_message']['id'];
    $this->answer = (int) $r['assistant_message']['id'];
});
afterEach(fn () => F::cleanup());

it('replaces the last answer with a new run on the same message, and keeps the old run\'s cost', function () {
    F::answer($this->run, 'Stari odgovor. ', 'Kraj.');

    $r = $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(202)
        ->assertJsonPath('user_message.id', $this->userMessage)
        ->assertJsonPath('assistant_message.status', 'streaming')
        ->assertJsonPath('run.kind', 'chat')
        ->assertJsonPath('thread.active_run_id', fn ($id) => is_int($id));
    $newRun = (int) $r->json('run.id');
    expect($newRun)->not->toBe($this->run)
        ->and(ChatMessage::forUser($this->user)->find($this->answer))->toBeNull()
        ->and(AiJob::forUser($this->user)->find($this->run)->cost_usd)->not->toBeNull();

    // the worker is asked the same question again, without the answer it replaces
    $start = F::starts()[1];
    expect($start['run_id'])->toBe((string) $newRun)
        ->and($start['prompt'])->toContain('<newest_message role="athlete"')->toContain('kako mi ide nedelja?')
        ->not->toContain('Stari odgovor.');

    F::answer($newRun, 'Novi odgovor. ', 'Drugačije rečeno.');
    $show = $this->getJson("/api/v1/ai/threads/{$this->thread}")->assertOk()->assertJsonCount(2, 'messages');
    expect($show->json('messages.0.id'))->toBe($this->userMessage)
        ->and($show->json('messages.1'))->toMatchArray(['role' => 'assistant', 'status' => 'complete', 'run_id' => $newRun])
        ->and($show->json('messages.1.text'))->toBe("Novi odgovor.\n\nDrugačije rečeno.");
    $this->getJson('/api/v1/ai/settings')->assertJsonPath('usage.runs', 2);

    // a resent client_id of the athlete's message now replays the newest answer
    $this->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['text' => 'kako mi ide nedelja?', 'client_id' => $this->cid])->assertOk()
        ->assertJsonPath('replayed', true)->assertJsonPath('run.id', $newRun)->assertJsonPath('assistant_message.run_id', $newRun);
});

it('refuses while the answer is still being written, and when the last message is not an ended answer', function () {
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(409)
        ->assertJsonPath('code', 'run_in_progress')->assertJsonPath('run.id', $this->run);

    $empty = $this->postJson('/api/v1/ai/threads', ['title' => 'Prazno'])->assertCreated()->json('thread.id');
    $this->postJson("/api/v1/ai/threads/{$empty}/regenerate")->assertStatus(409)->assertJsonPath('code', 'nothing_to_regenerate');

    F::answer($this->run);
    $this->patchJson("/api/v1/ai/threads/{$this->thread}", ['archived' => true])->assertOk();
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(409)->assertJsonPath('code', 'thread_archived');
    expect(F::starts())->toHaveCount(1)->and(ChatMessage::forUser($this->user)->find($this->answer))->not->toBeNull();
});

it('supersedes the replaced answer\'s pending proposals, and refuses once one of them was accepted', function () {
    F::answer($this->run);
    $pending = PlanProposal::factory()->for($this->user)->create(['ai_job_id' => $this->run, 'chat_thread_id' => $this->thread]);
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(202);
    expect(PlanProposal::forUser($this->user)->find($pending->id)->status->value)->toBe('superseded');

    F::answer(F::lastRun($this->user)->id);
    $last = F::lastRun($this->user)->id;
    PlanProposal::factory()->for($this->user)->create(['ai_job_id' => $last, 'chat_thread_id' => $this->thread, 'status' => 'accepted', 'decided_at' => now()]);
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(409)->assertJsonPath('code', 'proposal_accepted');
    expect(F::starts())->toHaveCount(2);
});

it('is refused before anything changes when the AI is off', function () {
    F::answer($this->run);
    $this->putJson('/api/v1/ai/settings', ['provider' => 'disabled'])->assertOk();
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(409)->assertJsonPath('code', 'ai_not_configured');
    expect(ChatMessage::forUser($this->user)->find($this->answer))->not->toBeNull();
});

it('counts against the hourly limit of chat runs', function () {
    config(['ai.limits.chat_runs_per_hour' => 1]);
    F::answer($this->run);
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');
    expect(ChatMessage::forUser($this->user)->find($this->answer))->not->toBeNull()->and(F::starts())->toHaveCount(1);
});
