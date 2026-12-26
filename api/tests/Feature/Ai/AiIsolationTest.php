<?php

use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Ai\AiFixture as F;

/*
| Another user's conversations do not exist for you, and no answer of the AI API - nor any log
| line - ever carries a credential. A request without a session is a 401.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->owner = F::user();
    F::enable($this->owner);
    $this->actingAs($this->owner);
    $r = $this->postJson('/api/v1/ai/threads', ['message' => 'synthetic pitanje'])->assertStatus(202)->json();
    $this->thread = (int) $r['thread']['id'];
    $this->run = (int) $r['run']['id'];
    F::answer($this->run);
});
afterEach(fn () => F::cleanup());

it('answers 404 to every read and write of another user\'s thread, and lists none of theirs', function () {
    freshGuards();
    $other = F::user();
    F::enable($other, 'subscription');
    $this->actingAs($other);

    $this->getJson("/api/v1/ai/threads/{$this->thread}")->assertNotFound();
    $this->patchJson("/api/v1/ai/threads/{$this->thread}", ['title' => 'moje'])->assertNotFound();
    $this->patchJson("/api/v1/ai/threads/{$this->thread}", ['archived' => true])->assertNotFound();
    $this->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['text' => 'upad'])->assertNotFound();
    $this->postJson("/api/v1/ai/threads/{$this->thread}/regenerate")->assertNotFound();
    $this->getJson("/api/v1/ai/runs/{$this->run}")->assertNotFound();
    $this->getJson('/api/v1/ai/threads')->assertOk()->assertJsonCount(0, 'threads');
    $this->getJson('/api/v1/ai/threads?archived=1')->assertOk()->assertJsonCount(0, 'threads');
    $this->getJson('/api/v1/ai/settings')->assertOk()->assertJsonPath('usage.runs', 0);

    $thread = ChatThread::forUser($this->owner)->find($this->thread);
    expect($thread->title)->toBe('synthetic pitanje')->and($thread->archived_at)->toBeNull()
        ->and(ChatMessage::forUser($this->owner)->count())->toBe(2)
        ->and(ChatMessage::forUser($other)->count())->toBe(0);
});

it('answers 401 to every AI route without a session', function () {
    freshGuards();
    auth()->guard('web')->logout();
    $this->app['auth']->forgetGuards();
    $routes = [
        ['GET', '/api/v1/ai/settings'], ['PUT', '/api/v1/ai/settings'], ['PUT', '/api/v1/ai/settings/secret'],
        ['DELETE', '/api/v1/ai/settings/secret'], ['POST', '/api/v1/ai/settings/test'],
        ['GET', '/api/v1/ai/threads'], ['POST', '/api/v1/ai/threads'], ['GET', "/api/v1/ai/threads/{$this->thread}"],
        ['PATCH', "/api/v1/ai/threads/{$this->thread}"], ['POST', "/api/v1/ai/threads/{$this->thread}/messages"],
        ['POST', "/api/v1/ai/threads/{$this->thread}/regenerate"],
        ['GET', "/api/v1/ai/runs/{$this->run}"], ['GET', "/api/v1/ai/runs/{$this->run}/stream"], ['DELETE', "/api/v1/ai/runs/{$this->run}"],
        ['GET', '/api/v1/ai/processing'], ['POST', '/api/v1/ai/processing/all'], ['POST', '/api/v1/ai/processing/meals/1'],
        ['POST', '/api/v1/ai/processing/strength/1'],
        ['GET', '/api/v1/ai/proposals'], ['GET', '/api/v1/ai/proposals/1'], ['POST', '/api/v1/ai/proposals/1/accept'], ['POST', '/api/v1/ai/proposals/1/reject'],
    ];
    foreach ($routes as [$method, $uri]) {
        $this->json($method, $uri)->assertUnauthorized();
    }
});

it('never shows a credential in any answer of the AI API, nor in any log line', function () {
    $answers = [
        $this->getJson('/api/v1/ai/settings'),
        $this->getJson('/api/v1/ai/threads'),
        $this->getJson("/api/v1/ai/threads/{$this->thread}"),
        $this->getJson("/api/v1/ai/runs/{$this->run}"),
        $this->get("/api/v1/ai/runs/{$this->run}/stream"),
        $this->postJson('/api/v1/ai/settings/test'),
        $this->getJson('/api/v1/ai/processing'),
        $this->getJson('/api/v1/ai/proposals?status=all'),
    ];
    $token = F::starts()[0]['mcp']['token'];
    foreach ($answers as $r) {
        $body = $r->baseResponse instanceof StreamedResponse ? $r->streamedContent() : $r->getContent();
        expect($body)->not->toContain(F::API_KEY)->not->toContain(substr(F::API_KEY, 0, 16))->not->toContain($token);
    }
    $job = AiJob::forUser($this->owner)->find($this->run);
    expect(json_encode($job->toArray()))->not->toContain(F::API_KEY)->not->toContain($token);
    expect(collect(F::$log)->filter(fn ($l) => str_contains($l, F::API_KEY) || str_contains($l, $token)))->toBeEmpty();
});
