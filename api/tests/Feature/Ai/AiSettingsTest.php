<?php

use App\Models\AiJob;
use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ai\AiFixture as F;

/*
| Podešavanja -> AI: provider, model, effort, budget, and a write-only secret that no answer
| and no log line ever shows (only its last four characters). A user's runs use that
| user's own credential and nobody else's.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => F::boot());
afterEach(fn () => F::cleanup());

it('starts with the AI off, Sonnet at medium effort, and no secret', function () {
    $this->actingAs(F::user());

    $this->getJson('/api/v1/ai/settings')->assertOk()->assertJson([
        'provider' => 'disabled', 'model' => 'sonnet', 'model_id' => 'claude-sonnet-5-5', 'effort' => 'medium',
        'monthly_budget_usd' => null, 'ready' => false, 'secret' => ['set' => false, 'hint' => null, 'proved' => false],
        'usage' => ['runs' => 0, 'cost_usd' => 0, 'budget_usd' => null],
    ])->assertJsonPath('options.efforts', ['low', 'medium', 'high'])
        ->assertJsonPath('options.models.1', ['alias' => 'opus', 'model_id' => 'claude-opus-5-5']);
});

it('stores the secret encrypted, shows only its last four characters, and never echoes it', function () {
    $user = F::user();
    $this->actingAs($user);
    $this->putJson('/api/v1/ai/settings', ['provider' => 'api_key', 'model' => 'opus', 'effort' => 'high', 'monthly_budget_usd' => 12.5])
        ->assertOk()->assertJson(['provider' => 'api_key', 'model' => 'opus', 'effort' => 'high', 'monthly_budget_usd' => 12.5, 'ready' => false]);

    $put = $this->putJson('/api/v1/ai/settings/secret', ['secret' => '  '.F::API_KEY."\n"])->assertOk();
    expect($put->getContent())->not->toContain(F::API_KEY)->not->toContain(substr(F::API_KEY, 0, 20))
        ->and($put->json('secret'))->toMatchArray(['set' => true, 'hint' => substr(F::API_KEY, -4)])
        ->and($put->json('ready'))->toBeTrue();

    $raw = DB::table('ai_settings')->where('user_id', $user->id)->value('secret');
    expect($raw)->not->toContain(F::API_KEY)
        ->and(AiSetting::forUser($user)->first()->secret)->toBe(F::API_KEY);

    $get = $this->getJson('/api/v1/ai/settings')->assertOk();
    expect($get->getContent())->not->toContain(F::API_KEY);
    expect(collect(F::$log)->filter(fn ($l) => str_contains($l, F::API_KEY) || str_contains($l, substr(F::API_KEY, 0, 24))))->toBeEmpty();
});

it('wipes the secret when the provider changes, and refuses a secret with no provider', function () {
    $user = F::user();
    F::enable($user);
    $this->actingAs($user);

    $this->putJson('/api/v1/ai/settings', ['model' => 'haiku'])->assertOk()->assertJsonPath('secret.set', true);
    $this->putJson('/api/v1/ai/settings', ['provider' => 'subscription'])->assertOk()
        ->assertJson(['provider' => 'subscription', 'secret' => ['set' => false, 'hint' => null], 'ready' => false]);
    expect(AiSetting::forUser($user)->first()->secret)->toBeNull();

    $this->putJson('/api/v1/ai/settings', ['provider' => 'disabled'])->assertOk();
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::OAUTH])->assertStatus(409)->assertJsonPath('code', 'provider_disabled');
});

it('tells a subscription token from an API key, and refuses what is no credential', function () {
    $this->actingAs($user = F::user());
    $this->putJson('/api/v1/ai/settings', ['provider' => 'api_key'])->assertOk();

    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::OAUTH])->assertStatus(422)->assertJsonPath('errors.secret.0', 'looks_like_oauth_token');
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => 'short'])->assertStatus(422)->assertJsonPath('errors.secret.0', 'invalid');
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => 'has a space in it but is long enough'])->assertStatus(422);
    $this->putJson('/api/v1/ai/settings', ['secret' => F::API_KEY])->assertStatus(422)->assertJsonPath('errors.secret.0', 'not_allowed');
    $this->putJson('/api/v1/ai/settings', ['model' => 'gpt'])->assertStatus(422)->assertJsonPath('errors.model.0', 'invalid');
    $this->putJson('/api/v1/ai/settings', ['effort' => 'max'])->assertStatus(422);
    $this->putJson('/api/v1/ai/settings', ['monthly_budget_usd' => -1])->assertStatus(422);

    $this->putJson('/api/v1/ai/settings', ['provider' => 'subscription'])->assertOk();
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::API_KEY])->assertStatus(422)->assertJsonPath('errors.secret.0', 'looks_like_api_key');
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::OAUTH])->assertOk()->assertJsonPath('ready', true);
    $this->deleteJson('/api/v1/ai/settings/secret')->assertOk()->assertJson(['secret' => ['set' => false], 'ready' => false]);
});

it('keeps each user\'s settings their own', function () {
    $a = F::user();
    F::enable($a, budget: 5);
    $b = F::user();
    $this->actingAs($b);

    $this->getJson('/api/v1/ai/settings')->assertOk()->assertJson(['provider' => 'disabled', 'secret' => ['set' => false], 'monthly_budget_usd' => null]);
    $this->putJson('/api/v1/ai/settings', ['provider' => 'subscription'])->assertOk();
    $this->deleteJson('/api/v1/ai/settings/secret')->assertOk();

    expect(AiSetting::forUser($a)->first())->provider->value->toBe('api_key')->secret->toBe(F::API_KEY)
        ->and(AiSetting::forUser($b)->count())->toBe(1);
});

it('runs a connection test on the user\'s own credential through the worker, and the answer never holds it', function () {
    $a = F::user();
    F::enable($a);
    $b = F::user();
    F::enable($b, 'subscription');
    $this->actingAs($b);

    $r = $this->postJson('/api/v1/ai/settings/test')->assertStatus(202)
        ->assertJsonPath('run.kind', 'test')->assertJsonPath('run.status', 'running');
    expect($r->getContent())->not->toContain(F::OAUTH);

    $starts = F::starts();
    expect($starts)->toHaveCount(1)
        ->and($starts[0]['credential'])->toBe(['type' => 'oauth', 'secret' => F::OAUTH])
        ->and($starts[0]['user_id'])->toBe($b->id)
        ->and($starts[0]['max_turns'])->toBeLessThanOrEqual(2);

    $run = (int) $r->json('run.id');
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'OK', 'message_id' => 'm1'], F::result(['text' => 'OK'])])->assertOk();
    $this->getJson("/api/v1/ai/runs/{$run}")->assertOk()->assertJsonPath('run.status', 'succeeded')->assertJsonPath('run.reply', 'OK');

    expect(collect(F::$log)->filter(fn ($l) => str_contains($l, F::OAUTH) || str_contains($l, F::API_KEY)))->toBeEmpty();
});

it('calls the credential proved once Claude answered on it, and not for being on file', function () {
    $this->actingAs($user = F::user());
    $proved = fn (): bool => $this->getJson('/api/v1/ai/settings')->assertOk()->json('secret.proved');
    $test = fn (): int => (int) $this->postJson('/api/v1/ai/settings/test')->assertStatus(202)->json('run.id');
    $fail = fn (string $kind) => AiJob::factory()->for($user)->create(['kind' => 'chat', 'status' => 'failed', 'error_kind' => $kind]);

    $this->travelTo(now()->startOfSecond());
    $this->putJson('/api/v1/ai/settings', ['provider' => 'subscription'])->assertOk();
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::OAUTH])->assertOk()
        ->assertJsonPath('ready', true)->assertJsonPath('secret.proved', false);

    // under way, and failed for a reason that is not the credential: still only on file
    $run = $test();
    expect($proved())->toBeFalse();
    $fail('agent_unreachable');
    expect($proved())->toBeFalse();

    F::events($run, 1, [['type' => 'text_delta', 'text' => 'OK', 'message_id' => 'm1'], F::result(['text' => 'OK'])])->assertOk();
    expect($proved())->toBeTrue();
    $fail('timeout');
    expect($proved())->toBeTrue();
    // refused since: it no longer works
    $fail('auth_failed');
    expect($proved())->toBeFalse();
    AiJob::factory()->for($user)->succeeded()->create();
    expect($proved())->toBeTrue();

    // another credential starts unproved, whatever the one before it did
    $this->travel(1)->minutes();
    $this->putJson('/api/v1/ai/settings/secret', ['secret' => F::OAUTH.'2'])->assertOk()->assertJsonPath('secret.proved', false);
    // and nobody else's runs prove it
    AiJob::factory()->for(F::user())->succeeded()->create();
    expect($proved())->toBeFalse();
    $this->deleteJson('/api/v1/ai/settings/secret')->assertOk()->assertJsonPath('secret.proved', false);
});

it('refuses a run with the AI off, before anything is stored or sent', function () {
    $this->actingAs(F::user());

    $this->postJson('/api/v1/ai/settings/test')->assertStatus(409)->assertJsonPath('code', 'ai_not_configured');
    $this->postJson('/api/v1/ai/threads', ['message' => 'kako mi ide nedelja?'])->assertStatus(409)->assertJsonPath('code', 'ai_not_configured');

    expect(AiJob::query()->count())->toBe(0)->and(F::starts())->toBe([]);
});

it('refuses an API-key user over the monthly budget with a clear answer, before a run starts', function () {
    $user = F::user();
    F::enable($user, budget: 1.0);
    AiJob::factory()->for($user)->succeeded()->create(['provider' => 'api_key', 'kind' => 'chat', 'cost_usd' => '0.70']);
    AiJob::factory()->for($user)->succeeded()->create(['provider' => 'api_key', 'kind' => 'chat', 'cost_usd' => '0.35']);
    // last month's spend and a subscription's notional cost do not count
    AiJob::factory()->for($user)->succeeded()->create(['provider' => 'api_key', 'kind' => 'chat', 'cost_usd' => '5', 'created_at' => now()->subMonths(2)]);
    $this->actingAs($user);

    $this->getJson('/api/v1/ai/settings')->assertOk()->assertJson(['usage' => [
        'runs' => 2, 'api_key_cost_usd' => 1.05, 'budget_usd' => 1, 'remaining_usd' => 0, 'over_budget' => true,
    ]]);
    $this->postJson('/api/v1/ai/threads', ['message' => 'kako mi ide nedelja?'])->assertStatus(402)
        ->assertJson(['code' => 'budget_exceeded', 'budget_usd' => 1, 'spent_usd' => 1.05]);
    expect(F::starts())->toBe([]);

    $this->putJson('/api/v1/ai/settings', ['monthly_budget_usd' => 3])->assertOk();
    $r = $this->postJson('/api/v1/ai/threads', ['message' => 'kako mi ide nedelja?'])->assertStatus(202);
    // the worker is told how much is left, so one run cannot spend past the budget
    expect(F::starts()[0]['max_budget_usd'])->toBe(1.95);

    $this->putJson('/api/v1/ai/settings', ['provider' => 'subscription'])->assertOk();
    $this->getJson('/api/v1/ai/settings')->assertJsonPath('usage.budget_usd', null)->assertJsonPath('usage.over_budget', false);
});
