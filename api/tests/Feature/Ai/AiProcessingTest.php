<?php

use App\Domain\Ai\Runs\RunControl;
use App\Domain\Ai\Runs\RunStarter;
use App\Domain\Ai\RunTokens;
use App\Domain\Strength\SessionWriter;
use App\Domain\Strength\StrengthError;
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
| Processing: one waiting meal or gym sentence processed by the AI through the same writers as the
| manual flows, one run per item and one at a time per user, ending parsed, needs_input (with
| the question) or failed (with the reason); an answer to the question runs it again with the
| answer. A gym session the athlete settles by hand or deletes ends its run with nothing to report.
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

    $r = $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->assertStatus(202)
        ->assertJsonPath('existing', false)->assertJsonPath('run.kind', 'meal_parse')
        ->assertJsonPath('run.subject', ['type' => 'meal', 'id' => $meal->id]);
    $run = (int) $r->json('run.id');
    $this->postJson("/api/v1/ai/processing/meals/{$meal->client_id}")->assertOk()->assertJsonPath('existing', true)->assertJsonPath('run.id', $run);

    $start = F::starts()[0];
    expect(F::starts())->toHaveCount(1)
        ->and($start['kind'])->toBe('meal_parse')
        ->and($start['prompt'])->toContain('meal_to_cost')->not->toContain('tanjir')
        ->and($start['max_turns'])->toBe(15);
    [$mcp] = RunTokens::resolve($start['mcp']['token']);
    expect($mcp->scope())->toBe(AiRunToken::SCOPE_MEAL_PARSE)->and($mcp->mealId())->toBe($meal->id);

    $seen = McpFixture::read($start['mcp']['token'], 'meal_to_cost');
    expect(json_encode($seen))->toContain('tanjir synthetic supe')->not->toContain('druga synthetic stvar');
    $this->flushHeaders();
    expect($other->refresh()->status->value)->toBe('pending');
});

it('processes one item at a time per user and starts the next when one ends', function () {
    $first = meal();
    $second = meal(['sentence' => 'drugi synthetic obrok']);
    $a = $this->postJson("/api/v1/ai/processing/meals/{$first->id}")->assertStatus(202)->json('run');
    $b = $this->postJson("/api/v1/ai/processing/meals/{$second->id}")->assertStatus(202)->json('run');

    expect(AiJob::forUser($this->user)->find($a['id'])->status->value)->toBe('running')
        ->and(AiJob::forUser($this->user)->find($b['id'])->status->value)->toBe('queued')
        ->and($b['queue_position'])->toBe(2)
        ->and(F::starts())->toHaveCount(1);
    $this->getJson('/api/v1/ai/processing')->assertOk()->assertJsonCount(2, 'runs');

    F::events($a['id'], 1, [F::result()])->assertOk();
    expect(AiJob::forUser($this->user)->find($a['id']))->status->value->toBe('succeeded')
        ->result->toMatchArray(['outcome' => 'failed', 'reason' => 'not_written'])
        ->and(AiJob::forUser($this->user)->find($b['id'])->status->value)->toBe('running')
        ->and(F::starts())->toHaveCount(2)
        ->and(F::starts()[1]['run_id'])->toBe((string) $b['id']);
});

it('ends needs_input with the question, and an answer runs the meal again with it', function () {
    $meal = meal(['sentence' => 'udon synthetic kutija']);
    $run = (int) $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->json('run.id');
    $token = F::starts()[0]['mcp']['token'];

    McpFixture::read($token, 'cost_meal', ['question' => 'Kolika je kutija - mala ili velika?']);
    $this->flushHeaders();
    F::events($run, 1, [F::result()])->assertOk();

    $this->getJson('/api/v1/ai/processing')->assertOk()->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.id', $run)
        ->assertJsonPath('runs.0.processing', ['outcome' => 'needs_input', 'question' => 'Kolika je kutija - mala ili velika?', 'reason' => null]);
    // an answer with no question open, or while running, is refused below; this one is stored and run
    $again = $this->postJson("/api/v1/ai/processing/meals/{$meal->id}", ['answer' => 'velika, ona od 400 g'])->assertStatus(202);
    $second = (int) $again->json('run.id');
    expect($second)->not->toBe($run)
        ->and($again->json('run.answered'))->toBe(['question' => 'Kolika je kutija - mala ili velika?', 'answer' => 'velika, ona od 400 g'])
        ->and(F::starts()[1]['prompt'])->toContain('<athlete_answer>velika, ona od 400 g</athlete_answer>')->toContain('<question>Kolika je kutija');
    $this->postJson("/api/v1/ai/processing/meals/{$meal->id}", ['answer' => 'ipak mala'])->assertStatus(409)->assertJsonPath('code', 'run_in_progress');

    McpFixture::read(F::starts()[1]['mcp']['token'], 'cost_meal', ['items' => [[
        'line' => 'udon synthetic kutija', 'name' => 'udon', 'kcal' => 640, 'confidence' => 'low', 'assumption' => 'velika kutija ~400 g',
    ]]]);
    $this->flushHeaders();
    F::events($second, 1, [F::result()])->assertOk();
    expect(AiJob::forUser($this->user)->find($second)->result)->toMatchArray(['outcome' => 'parsed', 'question' => null])
        ->and($meal->refresh()->status->value)->toBe('parsed');
    $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->assertStatus(409)->assertJson(['code' => 'not_processable', 'reason' => 'already_costed']);
    $this->postJson("/api/v1/ai/processing/meals/{$meal->id}", ['answer' => 'x'])->assertStatus(409);
});

it('says why a run failed, and refuses what cannot be processed', function () {
    $meal = meal();
    $run = (int) $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->json('run.id');
    F::events($run, 1, [F::result(['status' => 'failed', 'error_kind' => 'rate_limited'])])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertJsonPath('run.status', 'failed')
        ->assertJsonPath('run.processing', ['outcome' => 'failed', 'question' => null, 'reason' => 'rate_limited'])
        ->assertJsonPath('run.error.kind', 'rate_limited');

    $this->postJson("/api/v1/ai/processing/meals/{$meal->id}", ['answer' => 'nema pitanja'])->assertStatus(409)->assertJsonPath('code', 'no_question');
    $manual = StrengthSession::factory()->for($this->user)->create(['source' => 'manual']);
    $this->postJson("/api/v1/ai/processing/strength/{$manual->id}")->assertStatus(409)->assertJsonPath('reason', 'not_manual');

    // the meal is deleted while its run waits: the run fails, nothing is sent for it
    F::agent(429, ['error' => 'busy']);
    $gone = meal();
    $waiting = (int) $this->postJson("/api/v1/ai/processing/meals/{$gone->id}")->json('run.id');
    $gone->delete();
    F::agent();
    (new StartAgentRunJob($waiting))->handle(app(RunStarter::class));
    expect(AiJob::forUser($this->user)->find($waiting))->status->value->toBe('failed')->error_kind->toBe('subject_gone');
});

it('processes a gym sentence on a strength_parse token', function () {
    $session = StrengthSession::factory()->for($this->user)->create(['local_date' => $this->today]);
    $r = $this->postJson("/api/v1/ai/processing/strength/{$session->id}")->assertStatus(202)
        ->assertJsonPath('run.kind', 'strength_parse')->assertJsonPath('run.subject.type', 'strength_session');
    [$mcp] = RunTokens::resolve(F::starts()[0]['mcp']['token']);
    expect($mcp->scope())->toBe(AiRunToken::SCOPE_STRENGTH_PARSE)->and($mcp->strengthSessionId())->toBe($session->id)
        ->and(F::starts()[0]['prompt'])->toContain('session_to_parse')
        ->and(F::starts()[0]['max_turns'])->toBe(15);
    $this->getJson('/api/v1/ai/processing')->assertOk()->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.id', $r->json('run.id'));
});

it('ends a run the worker lost once its own time is over, not a default one', function (string $kind) {
    $path = $kind === 'meal_parse' ? 'meals/'.meal()->id : 'strength/'.StrengthSession::factory()->for($this->user)->create(['local_date' => $this->today])->id;
    $run = (int) $this->postJson("/api/v1/ai/processing/{$path}")->assertStatus(202)->assertJsonPath('run.kind', $kind)->json('run.id');
    $over = (int) config("ai.runs.{$kind}.timeout_s") + (int) config('ai.runs.grace_s');
    $since = fn (int $seconds) => AiJob::forUser($this->user)->whereKey($run)->update(['started_at' => now()->subSeconds($seconds)]);
    $since($over - 10);
    expect(RunControl::sweep()['timed_out'])->toBe(0);
    $since($over + 10);
    expect(RunControl::sweep()['timed_out'])->toBe(1);
})->with(['meal_parse', 'strength_parse']);

it('queues every waiting sentence of a day with "Process all", one run each', function () {
    $a = meal();
    $b = meal(['sentence' => 'drugi']);
    meal(['local_date' => now('Europe/Belgrade')->subDays(3)->format('Y-m-d')]);
    meal(['status' => 'needs_input', 'question' => 'koliko?']);
    $gym = StrengthSession::factory()->for($this->user)->create(['local_date' => $this->today]);
    $this->postJson("/api/v1/ai/processing/meals/{$a->id}")->assertStatus(202);

    $all = $this->postJson('/api/v1/ai/processing/all', ['date' => $this->today])->assertStatus(202);
    expect(collect($all->json('runs'))->pluck('subject')->all())->toBe([['type' => 'meal', 'id' => $b->id], ['type' => 'strength_session', 'id' => $gym->id]])
        ->and(collect($all->json('existing'))->pluck('subject.id')->all())->toBe([$a->id])
        ->and(AiJob::forUser($this->user)->count())->toBe(3)
        ->and(F::starts())->toHaveCount(1);

    $this->postJson('/api/v1/ai/processing/all', ['date' => $this->today])->assertOk()->assertJsonCount(0, 'runs')->assertJsonCount(3, 'existing');
    $this->postJson('/api/v1/ai/processing/all', ['kinds' => ['soup']])->assertStatus(422);
    $this->postJson('/api/v1/ai/processing/all', [])->assertStatus(202)->assertJsonCount(1, 'runs');
});

it('counts processing runs against the hourly limit of the config', function () {
    config(['ai.limits.processing_runs_per_hour' => 1]);
    $this->postJson('/api/v1/ai/processing/meals/'.meal()->id)->assertStatus(202);
    $this->postJson('/api/v1/ai/processing/meals/'.meal()->id)->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');
    expect(AiJob::forUser($this->user)->count())->toBe(1);
});

it('lets no more items wait than the config says, one by one or all together', function () {
    config(['ai.limits.processing_queue' => 2]);
    [$first, $second, $third] = [meal(), meal(), meal()];
    $this->postJson("/api/v1/ai/processing/meals/{$first->id}")->assertStatus(202);
    $this->postJson('/api/v1/ai/processing/all', [])->assertStatus(202)
        ->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.subject.id', $second->id)
        ->assertJsonPath('skipped', [['type' => 'meal', 'id' => $third->id, 'reason' => 'queue_full']]);
    $this->postJson("/api/v1/ai/processing/meals/{$third->id}")->assertStatus(429)->assertJsonPath('code', 'queue_full');
    expect(AiJob::forUser($this->user)->count())->toBe(2);
});

it('processes what an import brought in like anything else', function () {
    $meal = meal(['source' => 'import']);
    $session = StrengthSession::factory()->for($this->user)->create(['source' => 'import', 'local_date' => $this->today, 'sentence' => 'synthetic 3x5']);

    $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->assertStatus(202)->assertJsonPath('run.subject', ['type' => 'meal', 'id' => $meal->id]);
    $all = $this->postJson('/api/v1/ai/processing/all', ['date' => $this->today])->assertStatus(202);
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
        $this->postJson("/api/v1/ai/processing/meals/{$ref}")->assertNotFound();
        $this->postJson("/api/v1/ai/processing/meals/{$ref}", ['answer' => 'x'])->assertNotFound();
    }
    foreach ([$session->id, $session->client_id] as $ref) {
        $this->postJson("/api/v1/ai/processing/strength/{$ref}")->assertNotFound();
    }
    $this->postJson('/api/v1/ai/processing/all', [])->assertOk()->assertJsonCount(0, 'runs');
    $this->getJson('/api/v1/ai/processing')->assertOk()->assertJsonCount(0, 'runs');
    expect(AiJob::query()->count())->toBe(0)->and(F::starts())->toBe([]);
});

it('ends a stopped processing run as stopped, even when the worker\'s answer crossed the Stop', function () {
    $meal = meal();
    $run = (int) $this->postJson("/api/v1/ai/processing/meals/{$meal->id}")->assertStatus(202)->json('run.id');
    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertStatus(202);
    // the token was revoked at once, the model's write failed and it ended its turn: "completed"
    F::events($run, 1, [
        ['type' => 'tool_start', 'id' => 't1', 'name' => 'mcp__mp__cost_meal', 'tool' => 'cost_meal', 'allowed' => true, 'args' => '{}'],
        ['type' => 'tool_end', 'id' => 't1', 'name' => 'mcp__mp__cost_meal', 'tool' => 'cost_meal', 'ok' => false, 'error' => 'unauthorized', 'ms' => 5, 'chars' => 10],
        F::result(['tool_calls' => 1]),
    ])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()
        ->assertJsonPath('run.status', 'cancelled')
        ->assertJsonPath('run.processing.outcome', 'failed')
        ->assertJsonPath('run.processing.reason', 'cancelled');
    expect($meal->refresh()->status->value)->toBe('pending');
});

/** A gym sentence that waits, and the body that settles it by hand. */
function gymSentence(string $sentence = 'synthetic 3x5'): StrengthSession
{
    return StrengthSession::factory()->for(test()->user)->create(['local_date' => test()->today, 'sentence' => $sentence]);
}

const BY_HAND = ['version' => 1, 'exercises' => [['name' => 'Synthetic Move', 'count' => 'reps', 'per_side' => false, 'sets' => [['reps' => 5]]]]];

it('ends a run quietly when the athlete writes the sets while it works, and leaves them as they are', function (array $worker) {
    $session = gymSentence();
    $next = meal();
    $run = (int) $this->postJson("/api/v1/ai/processing/strength/{$session->id}")->assertStatus(202)->json('run.id');
    $waiting = (int) $this->postJson("/api/v1/ai/processing/meals/{$next->id}")->assertStatus(202)->json('run.id');
    $token = F::starts()[0]['mcp']['token'];

    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", BY_HAND)->assertOk()->assertJsonPath('session.status', 'parsed');
    expect(F::cancels())->toBe(["/runs/{$run}"]);
    // its token is gone at once, and the writer would refuse it anyway
    McpFixture::call($token, 'tools/list')->assertUnauthorized();
    $this->flushHeaders();
    expect(fn () => (new SessionWriter($this->user))->applyParse($session, ['items' => [['line' => 'synthetic 3x5', 'name' => 'Other Move', 'metric' => 'reps',
        'basis' => 'text', 'sets' => [['reps' => 1]]]]]))->toThrow(fn (StrengthError $e) => expect($e->errorCode)->toBe('already_parsed'));

    F::events($run, 1, [F::result($worker)])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()->assertJsonPath('run.processing', ['outcome' => 'failed', 'question' => null, 'reason' => 'cancelled']);
    expect($session->refresh())->status->value->toBe('parsed')->parsed_by->toBe('manual')
        ->and($session->exercises()->pluck('name')->all())->toBe(['Synthetic Move'])
        // the queue goes on
        ->and(AiJob::query()->find($waiting)->status->value)->toBe('running');
})->with([
    'the worker stopped it' => [['status' => 'cancelled']],
    'its answer crossed the stop' => [[]],
    'it failed meanwhile' => [['status' => 'failed', 'error_kind' => 'rate_limited']],
]);

it('takes a run that waits out of the queue when the athlete writes the sets or deletes the session', function () {
    $this->postJson('/api/v1/ai/processing/meals/'.meal()->id)->assertStatus(202);
    $written = gymSentence();
    $deleted = gymSentence('synthetic 4x4');
    $runs = array_map(fn (StrengthSession $s) => (int) $this->postJson("/api/v1/ai/processing/strength/{$s->id}")->assertStatus(202)->json('run.id'), [$written, $deleted]);

    $this->putJson("/api/v1/strength/sessions/{$written->id}/exercises", BY_HAND)->assertOk();
    $this->deleteJson("/api/v1/strength/sessions/{$deleted->id}")->assertNoContent();
    expect(AiJob::query()->whereKey($runs)->get()->map(fn (AiJob $job) => [$job->status->value, $job->error_kind])->unique()->all())->toBe([['cancelled', null]])
        ->and(F::starts())->toHaveCount(1)->and(F::cancels())->toBe([]);
    foreach ($runs as $run) {
        (new StartAgentRunJob($run))->handle(app(RunStarter::class));
    }
    expect(F::starts())->toHaveCount(1);
});

it('stops a run on a session that is deleted, with nothing left to report', function () {
    $session = gymSentence();
    $run = (int) $this->postJson("/api/v1/ai/processing/strength/{$session->id}")->assertStatus(202)->json('run.id');
    $token = F::starts()[0]['mcp']['token'];
    $this->deleteJson("/api/v1/strength/sessions/{$session->id}")->assertNoContent();

    expect(F::cancels())->toBe(["/runs/{$run}"])->and(AiRunToken::query()->count())->toBe(0);
    McpFixture::call($token, 'tools/list')->assertUnauthorized();
    $this->flushHeaders();
    F::events($run, 1, [F::result()])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()->assertJsonPath('run.status', 'cancelled');
    expect(StrengthSession::query()->count())->toBe(0);
});

it('lets a run finish that has parsed the session before the athlete corrects it', function () {
    $session = gymSentence();
    $run = (int) $this->postJson("/api/v1/ai/processing/strength/{$session->id}")->assertStatus(202)->json('run.id');
    McpFixture::read(F::starts()[0]['mcp']['token'], 'parse_strength_session', ['items' => [['line' => 'synthetic 3x5', 'name' => 'Synthetic Move',
        'metric' => 'reps', 'basis' => 'text', 'sets' => array_fill(0, 3, ['reps' => 5])]]]);
    $this->flushHeaders();
    $this->putJson("/api/v1/strength/sessions/{$session->id}/exercises", ['version' => 2] + BY_HAND)->assertOk()->assertJsonPath('cards.0.totals.sets', 1);

    F::events($run, 1, [F::result()])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertJsonPath('run.status', 'succeeded')->assertJsonPath('run.processing.outcome', 'parsed');
    expect(F::cancels())->toBe([])->and($session->refresh()->parsed_by)->toBe('ai');
});
