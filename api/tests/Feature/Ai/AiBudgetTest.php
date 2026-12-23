<?php

use App\Domain\Ai\Runs\RunControl;
use App\Domain\Ai\Runs\RunStarter;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\AiFixture as F;

/*
| What a run may spend and what it is counted as having spent: an API key's monthly budget is
| shared out between the runs that are running (each reserves its cap, two at once never spend the
| remainder twice), and a run whose cost the worker could not give - a Stop mid-answer, a result
| that never came - is counted, never left out as zero. Synthetic users and credentials only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->user = F::user();
    F::enable($this->user, budget: 3.0);
    AiJob::factory()->for($this->user)->succeeded()->create(['provider' => 'api_key', 'kind' => 'chat', 'cost_usd' => '1.05']);
    $this->actingAs($this->user);
    config(['ai.budget.max_run_usd' => 1.5]);
});
afterEach(fn () => F::cleanup());

function budgetRun(string $text = 'kako mi ide nedelja?'): int
{
    return (int) test()->postJson('/api/v1/ai/threads', ['message' => $text])->assertStatus(202)->json('run.id');
}

it('reserves each run its share of what is left, so two runs at once never spend it twice', function () {
    // 1.95 left: the first run may spend 1.50 (the per-run cap), the second what the first left
    $a = budgetRun();
    $b = budgetRun('a sledeća nedelja?');
    expect(array_column(F::starts(), 'max_budget_usd'))->toBe([1.5, 0.45])
        ->and(AiJob::forUser($this->user)->find($a)->input['max_budget_usd'])->toBe(1.5)
        ->and(AiJob::forUser($this->user)->find($b)->input['max_budget_usd'])->toBe(0.45);

    // nothing left while those two run: a third waits in the queue instead of starting uncapped
    $c = budgetRun('i treća?');
    expect(F::starts())->toHaveCount(2)
        ->and(AiJob::forUser($this->user)->find($c)->status->value)->toBe('queued');

    // the first ends having spent 0.20: its reservation is gone, and the third gets what is left
    F::events($a, 1, [F::result(['total_cost_usd' => 0.20])])->assertOk();
    (new StartAgentRunJob($c))->handle(app(RunStarter::class));
    expect(F::starts())->toHaveCount(3)
        ->and(F::starts()[2]['max_budget_usd'])->toBe(1.3);
});

it('fails a run when the budget is spent and nothing else is running', function () {
    AiJob::factory()->for($this->user)->succeeded()->create(['provider' => 'api_key', 'kind' => 'chat', 'cost_usd' => '1.945']);
    // the gate passes (0.005 is left), the start does not: less than a cent cannot be a cap
    $run = budgetRun();
    expect(F::starts())->toBe([])
        ->and(AiJob::forUser($this->user)->find($run))->status->value->toBe('failed')->error_kind->toBe('budget_exceeded');
});

it('counts a lost run at its reservation, never at nothing', function () {
    $run = budgetRun();
    AiJob::forUser($this->user)->whereKey($run)->update(['started_at' => now()->subMinutes(10), 'dispatched_at' => now()->subMinutes(10)]);
    RunControl::sweep();
    $job = AiJob::forUser($this->user)->find($run);
    expect($job->error_kind)->toBe('timeout')
        ->and((float) $job->cost_usd)->toBe(1.5)
        ->and($job->result['cost_basis'])->toBe('reserved');
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()
        ->assertJsonPath('run.usage.partial', true)->assertJsonPath('run.usage.cost_basis', 'reserved');
    // and the month counts it, as a floor
    $this->getJson('/api/v1/ai/settings')->assertOk()->assertJsonPath('usage.api_key_cost_usd', 2.55)->assertJsonPath('usage.partial_runs', 1);
});

it('prices a call cut off by a Stop, and stores the user\'s Stop even when the answer crossed it', function () {
    $run = budgetRun();
    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertStatus(202);
    // the worker's answer: the run "completed" (the model ended its turn when its token was
    // revoked), one call finished (the CLI priced it), one was cut off mid-answer
    F::events($run, 1, [
        ['type' => 'text_delta', 'text' => 'Počinjem ', 'message_id' => 'm2'],
        F::result(['total_cost_usd' => 0.004, 'usage' => ['input_tokens' => 6000, 'output_tokens' => 120, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
            'usage_complete' => false, 'interrupted_calls' => 1, 'model_calls' => 2,
            'interrupted_usage' => ['model' => 'claude-sonnet-5-5', 'input_tokens' => 4000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]),
    ])->assertOk();
    $job = AiJob::forUser($this->user)->find($run);
    // 4000 in at $2/M + 100 out at $10/M = 0.009, on top of the CLI's 0.004
    expect($job->status->value)->toBe('cancelled')
        ->and((float) $job->cost_usd)->toBe(0.013)
        ->and($job->input_tokens)->toBe(6000)
        ->and($job->result['cost_basis'])->toBe('estimated')
        ->and($job->result['usage_partial'])->toBeTrue();
    $this->getJson("/api/v1/ai/threads/{$job->chat_thread_id}")->assertOk()->assertJsonPath('messages.1.status', 'cancelled');
});

it('leaves the cost unknown, not zero, when a cut-off call cannot be priced and no budget applies', function () {
    F::enable($user = F::user(), 'subscription');
    $this->actingAs($user);
    $run = budgetRun();
    F::events($run, 1, [F::result(['status' => 'cancelled', 'total_cost_usd' => 0, 'usage' => ['input_tokens' => 4000, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
        'usage_complete' => false, 'interrupted_calls' => 1, 'model_calls' => 1,
        'interrupted_usage' => ['model' => 'claude-unknown-model', 'input_tokens' => 4000, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]])])->assertOk();
    $job = AiJob::forUser($user)->find($run);
    expect($job->cost_usd)->toBeNull()
        ->and($job->input_tokens)->toBe(4000)
        ->and($job->result['usage_partial'])->toBeTrue();
});
