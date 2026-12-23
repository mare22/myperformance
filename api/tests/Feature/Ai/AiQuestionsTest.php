<?php

use App\Models\AiRunToken;
use App\Models\ChatMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\AiFixture as F;
use Tests\Feature\Ai\McpFixture;

/*
| The coach's questions as a form (ask_athlete): stored on the answer that asks and kept when that
| answer's text is stored, answered by the athlete's next message in the form's own words, and
| closed by any other message.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->user = F::user();
    F::enable($this->user);
    $this->actingAs($this->user);
    $r = $this->postJson('/api/v1/ai/threads', ['message' => 'napravi mi plan'])->assertStatus(202)->json();
    $this->thread = (int) $r['thread']['id'];
    $this->run = (int) $r['run']['id'];
    $this->token = F::starts()[0]['mcp']['token'];
});
afterEach(fn () => F::cleanup());

function questions(): array
{
    return ['questions' => [
        ['header' => 'Dani', 'question' => 'Koliko dana nedeljno?', 'options' => [['label' => '4 dana'], ['label' => '5 dana', 'description' => 'kao do sada']]],
        ['header' => 'Usponi', 'question' => "Gde radiš\nuspone?", 'multi' => true, 'options' => [['label' => 'Traka'], ['label' => 'Stepenice'], ['label' => 'Brdo']]],
        ['header' => 'Bolovi', 'question' => 'Da li te nešto boli?', 'options' => [['label' => 'Ne'], ['label' => 'Da']]],
    ]];
}

/** The coach asks, ends its answer, and the browser is the athlete's again. Returns the message id. */
function asked(): int
{
    McpFixture::read(test()->token, 'ask_athlete', questions());
    test()->flushHeaders();
    F::answer(test()->run);

    return (int) ChatMessage::forUser(test()->user)->where('ai_job_id', test()->run)->where('role', 'assistant')->sole()->id;
}

it('keeps the form on the answer that asked it, once per answer', function () {
    expect(McpFixture::read($this->token, 'ask_athlete', questions())['asked'])->toBe(3)
        ->and(McpFixture::error($this->token, 'ask_athlete', questions()))->toContain('already_asked');
    $this->flushHeaders();
    F::answer($this->run);

    $blocks = $this->actingAs($this->user)->getJson("/api/v1/ai/threads/{$this->thread}")->assertOk()->json('messages.1.blocks');
    $form = end($blocks);
    expect($blocks[0]['type'])->toBe('text')->and($form['type'])->toBe('questions')
        ->and(array_column($form['items'], 'id'))->toBe(['q1', 'q2', 'q3'])
        ->and($form['items'][0]['options'][1])->toBe(['label' => '5 dana', 'description' => 'kao do sada'])
        ->and($form['items'][1])->toMatchArray(['question' => 'Gde radiš uspone?', 'multi' => true]);
});

it('takes the answers as the athlete\'s next message, in the form\'s words', function () {
    $message = asked();
    $r = $this->actingAs($this->user)->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['answers' => ['message_id' => $message, 'items' => [
        ['id' => 'q1', 'picked' => [1]],
        ['id' => 'q2', 'picked' => [2, 0], 'other' => ' most preko reke '],
    ]]])->assertStatus(202);

    expect($r->json('user_message.text'))->toBe("Koliko dana nedeljno?\n→ 5 dana\n\nGde radiš uspone?\n→ Traka; Brdo; most preko reke\n\nDa li te nešto boli?\n→ (preskočeno)")
        ->and($r->json('user_message.blocks.1'))->toMatchArray(['type' => 'answers', 'message_id' => $message])
        ->and($r->json('user_message.blocks.1.items.1'))->toMatchArray(['header' => 'Usponi', 'labels' => ['Traka', 'Brdo'], 'other' => 'most preko reke'])
        ->and($r->json('user_message.blocks.1.items.2'))->toMatchArray(['labels' => [], 'other' => null]);
    // the next run reads what was asked and what was said
    expect(F::starts()[1]['prompt'])->toContain('- Koliko dana nedeljno? [4 dana | 5 dana]')->toContain('→ Traka; Brdo; most preko reke');
});

it('closes the form when the conversation goes on without it', function () {
    $message = asked();
    $this->actingAs($this->user)->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['text' => 'pet dana, ostalo ti odluči'])->assertStatus(202);
    expect(F::starts()[1]['prompt'])->toContain('(asked as a form)');
    F::answer((int) $this->getJson("/api/v1/ai/threads/{$this->thread}")->json('thread.active_run_id'));
    $this->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['answers' => ['message_id' => $message, 'items' => [['id' => 'q1', 'picked' => [0]]]]])
        ->assertStatus(409)->assertJsonPath('code', 'questions_closed');
});

it('refuses answers the form does not have', function (array $items) {
    $message = asked();
    $this->actingAs($this->user)->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['answers' => ['message_id' => $message, 'items' => $items]])->assertStatus(422);
    expect(ChatMessage::forUser($this->user)->count())->toBe(2);
})->with([
    'an option that is not there' => [[['id' => 'q1', 'picked' => [4]]]],
    'two answers to a single choice' => [[['id' => 'q1', 'picked' => [0, 1]]]],
    'a choice and other words to a single choice' => [[['id' => 'q1', 'picked' => [0], 'other' => 'tri']]],
]);

it('asks only in a conversation, and only the athlete\'s own', function () {
    $other = F::user();
    F::enable($other);
    expect(McpFixture::error(McpFixture::token($other, AiRunToken::SCOPE_CHAT), 'ask_athlete', questions()))->toContain('not_in_chat');
    $this->flushHeaders();
    $message = asked();
    $this->actingAs($other)->postJson("/api/v1/ai/threads/{$this->thread}/messages", ['answers' => ['message_id' => $message, 'items' => []]])->assertNotFound();
});
