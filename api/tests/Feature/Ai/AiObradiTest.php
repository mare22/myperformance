<?php

use App\Domain\Ai\Runs\RunStarter;
use App\Domain\Ai\RunTokens;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Meal;
use App\Models\StrengthSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Ai\AiFixture as F;
use Tests\Feature\Ai\McpFixture;

/*
| Obradi: one waiting meal or gym sentence processed by the AI through the same writers as the
| manual flows, one run per item and one at a time per user, ending parsed, needs_input (with
| the question) or failed (with the reason); an answer to the question runs it again with the
| answer.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->user = F::user();
    F::enable($this->user);
    $this->actingAs($this->user);
    $this->today = now('Europe/Belgrade')->format('Y-m-d');
});
afterEach(fn () => F::cleanup());

function meal(array $attributes = []): Meal
{
    return Meal::factory()->for(test()->user)->create($attributes + ['local_date' => test()->today, 'sentence' => 'tanjir synthetic supe', 'client_id' => (string) Str::uuid()]);
}

it('processes one meal on a token that reaches that meal only, and a second tap gets the same run', function () {
    $meal = meal();
    $other = meal(['sentence' => 'druga synthetic stvar']);

    $r = $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->assertStatus(202)
        ->assertJsonPath('existing', false)->assertJsonPath('run.kind', 'obradi_meal')
        ->assertJsonPath('run.subject', ['type' => 'meal', 'id' => $meal->id]);
    $run = (int) $r->json('run.id');
    $this->postJson("/api/v1/ai/obradi/meals/{$meal->client_id}")->assertOk()->assertJsonPath('existing', true)->assertJsonPath('run.id', $run);

    $start = F::starts()[0];
    expect(F::starts())->toHaveCount(1)
        ->and($start['kind'])->toBe('obradi_meal')
        ->and($start['prompt'])->toContain('meal_to_cost')->not->toContain('tanjir')
        ->and($start['max_turns'])->toBe(15);
    [$mcp] = RunTokens::resolve($start['mcp']['token']);
    expect($mcp->scope())->toBe(AiRunToken::SCOPE_OBRADI_MEAL)->and($mcp->mealId())->toBe($meal->id);

    $seen = McpFixture::read($start['mcp']['token'], 'meal_to_cost');
    expect(json_encode($seen))->toContain('tanjir synthetic supe')->not->toContain('druga synthetic stvar');
    $this->flushHeaders();
    expect($other->refresh()->status->value)->toBe('pending');
});

it('runs one Obradi at a time per user and starts the next when one ends', function () {
    $first = meal();
    $second = meal(['sentence' => 'drugi synthetic obrok']);
    $a = $this->postJson("/api/v1/ai/obradi/meals/{$first->id}")->assertStatus(202)->json('run');
    $b = $this->postJson("/api/v1/ai/obradi/meals/{$second->id}")->assertStatus(202)->json('run');

    expect(AiJob::forUser($this->user)->find($a['id'])->status->value)->toBe('running')
        ->and(AiJob::forUser($this->user)->find($b['id'])->status->value)->toBe('queued')
        ->and($b['queue_position'])->toBe(2)
        ->and(F::starts())->toHaveCount(1);
    $this->getJson('/api/v1/ai/obradi')->assertOk()->assertJsonCount(2, 'runs');

    F::events($a['id'], 1, [F::result()])->assertOk();
    expect(AiJob::forUser($this->user)->find($a['id']))->status->value->toBe('succeeded')
        ->result->toMatchArray(['outcome' => 'failed', 'reason' => 'not_written'])
        ->and(AiJob::forUser($this->user)->find($b['id'])->status->value)->toBe('running')
        ->and(F::starts())->toHaveCount(2)
        ->and(F::starts()[1]['run_id'])->toBe((string) $b['id']);
});

it('ends needs_input with the question, and an answer runs the meal again with it', function () {
    $meal = meal(['sentence' => 'udon synthetic kutija']);
    $run = (int) $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->json('run.id');
    $token = F::starts()[0]['mcp']['token'];

    McpFixture::read($token, 'cost_meal', ['question' => 'Kolika je kutija - mala ili velika?']);
    $this->flushHeaders();
    F::events($run, 1, [F::result()])->assertOk();

    $this->getJson('/api/v1/ai/obradi')->assertOk()->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.id', $run)
        ->assertJsonPath('runs.0.obradi', ['outcome' => 'needs_input', 'question' => 'Kolika je kutija - mala ili velika?', 'reason' => null]);
    // an answer with no question open, or while running, is refused below; this one is stored and run
    $again = $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}", ['answer' => 'velika, ona od 400 g'])->assertStatus(202);
    $second = (int) $again->json('run.id');
    expect($second)->not->toBe($run)
        ->and($again->json('run.answered'))->toBe(['question' => 'Kolika je kutija - mala ili velika?', 'answer' => 'velika, ona od 400 g'])
        ->and(F::starts()[1]['prompt'])->toContain('<athlete_answer>velika, ona od 400 g</athlete_answer>')->toContain('<question>Kolika je kutija');
    $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}", ['answer' => 'ipak mala'])->assertStatus(409)->assertJsonPath('code', 'run_in_progress');

    McpFixture::read(F::starts()[1]['mcp']['token'], 'cost_meal', ['items' => [[
        'line' => 'udon synthetic kutija', 'name' => 'udon', 'kcal' => 640, 'confidence' => 'low', 'assumption' => 'velika kutija ~400 g',
    ]]]);
    $this->flushHeaders();
    F::events($second, 1, [F::result()])->assertOk();
    expect(AiJob::forUser($this->user)->find($second)->result)->toMatchArray(['outcome' => 'parsed', 'question' => null])
        ->and($meal->refresh()->status->value)->toBe('parsed');
    $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->assertStatus(409)->assertJson(['code' => 'not_processable', 'reason' => 'already_costed']);
    $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}", ['answer' => 'x'])->assertStatus(409);
});

it('says why a run failed, and refuses what cannot be processed', function () {
    $meal = meal();
    $run = (int) $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->json('run.id');
    F::events($run, 1, [F::result(['status' => 'failed', 'error_kind' => 'rate_limited'])])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertJsonPath('run.status', 'failed')
        ->assertJsonPath('run.obradi', ['outcome' => 'failed', 'question' => null, 'reason' => 'rate_limited'])
        ->assertJsonPath('run.error.kind', 'rate_limited');

    $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}", ['answer' => 'nema pitanja'])->assertStatus(409)->assertJsonPath('code', 'no_question');
    $manual = StrengthSession::factory()->for($this->user)->create(['source' => 'manual']);
    $this->postJson("/api/v1/ai/obradi/strength/{$manual->id}")->assertStatus(409)->assertJsonPath('reason', 'not_manual');

    // the meal is deleted while its run waits: the run fails, nothing is sent for it
    F::agent(429, ['error' => 'busy']);
    $gone = meal();
    $waiting = (int) $this->postJson("/api/v1/ai/obradi/meals/{$gone->id}")->json('run.id');
    $gone->delete();
    F::agent();
    (new StartAgentRunJob($waiting))->handle(app(RunStarter::class));
    expect(AiJob::forUser($this->user)->find($waiting))->status->value->toBe('failed')->error_kind->toBe('subject_gone');
});

it('processes a gym sentence on an obradi_strength token', function () {
    $session = StrengthSession::factory()->for($this->user)->create(['local_date' => $this->today]);
    $r = $this->postJson("/api/v1/ai/obradi/strength/{$session->id}")->assertStatus(202)
        ->assertJsonPath('run.kind', 'obradi_strength')->assertJsonPath('run.subject.type', 'strength_session');
    [$mcp] = RunTokens::resolve(F::starts()[0]['mcp']['token']);
    expect($mcp->scope())->toBe(AiRunToken::SCOPE_OBRADI_STRENGTH)->and($mcp->strengthSessionId())->toBe($session->id)
        ->and(F::starts()[0]['prompt'])->toContain('session_to_parse');
    $this->getJson('/api/v1/ai/obradi')->assertOk()->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.id', $r->json('run.id'));
});

it('queues every waiting sentence of a day with "Obradi sve", one run each', function () {
    $a = meal();
    $b = meal(['sentence' => 'drugi']);
    meal(['local_date' => now('Europe/Belgrade')->subDays(3)->format('Y-m-d')]);
    meal(['status' => 'needs_input', 'question' => 'koliko?']);
    $gym = StrengthSession::factory()->for($this->user)->create(['local_date' => $this->today]);
    $this->postJson("/api/v1/ai/obradi/meals/{$a->id}")->assertStatus(202);

    $all = $this->postJson('/api/v1/ai/obradi/all', ['date' => $this->today])->assertStatus(202);
    expect(collect($all->json('runs'))->pluck('subject')->all())->toBe([['type' => 'meal', 'id' => $b->id], ['type' => 'strength_session', 'id' => $gym->id]])
        ->and(collect($all->json('existing'))->pluck('subject.id')->all())->toBe([$a->id])
        ->and(AiJob::forUser($this->user)->count())->toBe(3)
        ->and(F::starts())->toHaveCount(1);

    $this->postJson('/api/v1/ai/obradi/all', ['date' => $this->today])->assertOk()->assertJsonCount(0, 'runs')->assertJsonCount(3, 'existing');
    $this->postJson('/api/v1/ai/obradi/all', ['kinds' => ['soup']])->assertStatus(422);
    $this->postJson('/api/v1/ai/obradi/all', [])->assertStatus(202)->assertJsonCount(1, 'runs');
});

it('processes what an import brought in like anything else', function () {
    $meal = meal(['source' => 'import']);
    $session = StrengthSession::factory()->for($this->user)->create(['source' => 'import', 'local_date' => $this->today, 'sentence' => 'synthetic 3x5']);

    $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->assertStatus(202)->assertJsonPath('run.subject', ['type' => 'meal', 'id' => $meal->id]);
    $all = $this->postJson('/api/v1/ai/obradi/all', ['date' => $this->today])->assertStatus(202);
    expect(collect($all->json('runs'))->pluck('subject')->all())->toBe([['type' => 'strength_session', 'id' => $session->id]])
        ->and(collect($all->json('existing'))->pluck('subject.id')->all())->toBe([$meal->id])
        ->and($all->json('skipped'))->toBe([]);
});

it('answers 404 to another user\'s meal or session, by id and by client id', function () {
    $meal = meal();
    $session = StrengthSession::factory()->for($this->user)->create(['client_id' => (string) Str::uuid()]);
    freshGuards();
    $other = F::user();
    F::enable($other);
    $this->actingAs($other);

    foreach ([$meal->id, $meal->client_id] as $ref) {
        $this->postJson("/api/v1/ai/obradi/meals/{$ref}")->assertNotFound();
        $this->postJson("/api/v1/ai/obradi/meals/{$ref}", ['answer' => 'x'])->assertNotFound();
    }
    foreach ([$session->id, $session->client_id] as $ref) {
        $this->postJson("/api/v1/ai/obradi/strength/{$ref}")->assertNotFound();
    }
    $this->postJson('/api/v1/ai/obradi/all', [])->assertOk()->assertJsonCount(0, 'runs');
    $this->getJson('/api/v1/ai/obradi')->assertOk()->assertJsonCount(0, 'runs');
    expect(AiJob::query()->count())->toBe(0)->and(F::starts())->toBe([]);
});

it('ends a stopped Obradi as stopped, even when the worker\'s answer crossed the Stop', function () {
    $meal = meal();
    $run = (int) $this->postJson("/api/v1/ai/obradi/meals/{$meal->id}")->assertStatus(202)->json('run.id');
    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertStatus(202);
    // the token was revoked at once, the model's write failed and it ended its turn: "completed"
    F::events($run, 1, [
        ['type' => 'tool_start', 'id' => 't1', 'name' => 'mcp__mp__cost_meal', 'tool' => 'cost_meal', 'allowed' => true, 'args' => '{}'],
        ['type' => 'tool_end', 'id' => 't1', 'name' => 'mcp__mp__cost_meal', 'tool' => 'cost_meal', 'ok' => false, 'error' => 'unauthorized', 'ms' => 5, 'chars' => 10],
        F::result(['tool_calls' => 1]),
    ])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()
        ->assertJsonPath('run.status', 'cancelled')
        ->assertJsonPath('run.obradi.outcome', 'failed')
        ->assertJsonPath('run.obradi.reason', 'cancelled');
    expect($meal->refresh()->status->value)->toBe('pending');
});
