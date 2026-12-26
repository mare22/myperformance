<?php

use App\Domain\Ai\Runs\RunViews;
use App\Domain\Ai\RunTokens;
use App\Mcp\CoachServer;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Meal;
use App\Models\StrengthSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| The scopes of a run's token, and what hangs on their words without an error when one is missed:
| the tools and the limits of a run are looked up by the scope. And the migration that gave two of
| them their English names, run over a table as an older version of the app left it.
*/

uses(RefreshDatabase::class);

const OLD_SCOPES = ['obradi_meal' => 'meal_parse', 'obradi_strength' => 'strength_parse'];

/** The migration as the migrator loads it. */
function scopesMigration(): object
{
    return require database_path('migrations/2026_12_26_190000_rename_ai_run_token_scopes.php');
}

/** @return array<string, string> the two checks that name the scopes, as the database has them */
function scopeChecks(): array
{
    return DB::table('pg_constraint')->whereRaw("conrelid = 'ai_run_tokens'::regclass")
        ->whereIn('conname', ['ai_run_tokens_scope_check', 'ai_run_tokens_target_check'])
        ->selectRaw('conname, pg_get_constraintdef(oid) as rule')->orderBy('conname')->pluck('rule', 'conname')->all();
}

/** @return array<string, string|null> column => its comment */
function scopeComments(): array
{
    return DB::table('pg_attribute')->whereRaw("attrelid = 'ai_run_tokens'::regclass")
        ->whereIn('attname', ['scope', 'meal_id', 'strength_session_id'])
        ->selectRaw('attname, col_description(attrelid, attnum) as words')->orderBy('attname')->pluck('words', 'attname')->all();
}

/** Every token's row by id, as the database has it. */
function tokenRows(): array
{
    return DB::table('ai_run_tokens')->orderBy('id')->get()->keyBy('id')->map(fn (object $row) => (array) $row)->all();
}

it('gives every scope its own limits, tools and job kind', function () {
    $user = User::factory()->create();
    $limits = config('ai.runs');
    foreach (AiRunToken::SCOPES as $scope) {
        // RunStarter and RunControl fall back to numbers of their own for a scope that is not here
        expect($limits)->toHaveKey($scope)
            ->and($limits[$scope]['max_turns'] ?? null)->toBeInt()->toBeGreaterThan(0)
            ->and($limits[$scope]['timeout_s'] ?? null)->toBeInt()->toBeGreaterThan(0)
            ->and(CoachServer::TOOLS[$scope] ?? [])->not->toBeEmpty();
        $job = AiJob::factory()->for($user)->create(['kind' => $scope, 'status' => 'running']);
        expect(RunViews::kindOf($job))->toBe($scope);
    }
    // and nothing in the list of limits is left from a scope that is gone
    $kinds = array_keys(array_filter($limits, is_array(...)));
    expect($kinds)->toEqualCanonicalizing([...AiRunToken::SCOPES, 'test']);
});

it('renames the scopes of the tokens an older version stored, and changes nothing else in them', function () {
    $checks = scopeChecks();
    $comments = scopeComments();
    expect(implode(' ', [...$checks, ...$comments]))->toContain('meal_parse')->toContain('strength_parse')->not->toContain('obradi');

    // the table as the version before left it, with a run of each kind that is still going
    scopesMigration()->down();
    expect(implode(' ', [...scopeChecks(), ...scopeComments()]))->toContain('obradi_meal')->toContain('obradi_strength')->not->toContain('_parse');
    $user = User::factory()->create();
    $meal = Meal::factory()->for($user)->create(['status' => 'pending']);
    $session = StrengthSession::factory()->for($user)->create();
    $plain = [];
    foreach ([['chat', 'chat', []], ['meal_parse', 'obradi_meal', ['meal_id' => $meal->id]], ['strength_parse', 'obradi_strength', ['strength_session_id' => $session->id]]] as $i => [$kind, $scope, $target]) {
        $plain[$kind] = RunTokens::PREFIX.str_repeat((string) $i, 43);
        DB::table('ai_run_tokens')->insert($target + [
            'user_id' => $user->id, 'scope' => $scope, 'token_hash' => hash('sha256', $plain[$kind]),
            'ai_job_id' => AiJob::factory()->for($user)->create(['kind' => $kind, 'status' => 'running'])->id,
            'expires_at' => now()->addMinutes(10), 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5),
        ]);
    }
    $before = tokenRows();

    scopesMigration()->up();

    $renamed = fn (array $row) => ['scope' => OLD_SCOPES[$row['scope']] ?? $row['scope']] + $row;
    expect(tokenRows())->toEqual(array_map($renamed, $before))
        ->and(array_column(tokenRows(), 'scope'))->toBe(['chat', 'meal_parse', 'strength_parse'])
        ->and(scopeChecks())->toBe($checks)
        ->and(scopeComments())->toBe($comments);

    // the runs that were going still hold their tokens, each with its scope's tools and its item
    foreach ($plain as $kind => $token) {
        [$run, $refused] = RunTokens::resolve($token);
        expect($refused)->toBeNull()->and($run->scope())->toBe($kind)->and(CoachServer::TOOLS[$run->scope()])->not->toBeEmpty();
    }
    expect(RunTokens::resolve($plain['meal_parse'])[0]->mealId())->toBe($meal->id)
        ->and(RunTokens::resolve($plain['strength_parse'])[0]->strengthSessionId())->toBe($session->id);

    // the old words are refused from now on, and so is a scope without its target
    $job = AiJob::factory()->for($user)->create(['kind' => 'meal_parse', 'status' => 'running']);
    $insert = fn (array $row) => DB::transaction(fn () => DB::table('ai_run_tokens')->insert($row + [
        'user_id' => $user->id, 'ai_job_id' => $job->id, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(5),
    ]));
    expect(fn () => $insert(['scope' => 'obradi_meal', 'meal_id' => $meal->id]))->toThrow(QueryException::class, 'ai_run_tokens_scope_check')
        ->and(fn () => $insert(['scope' => 'meal_parse']))->toThrow(QueryException::class, 'ai_run_tokens_target_check')
        ->and(fn () => $insert(['scope' => 'strength_parse', 'meal_id' => $meal->id]))->toThrow(QueryException::class, 'ai_run_tokens_target_check');

    // run again over the new words, it finds nothing to change
    $after = tokenRows();
    scopesMigration()->up();
    expect(tokenRows())->toEqual($after)->and(scopeChecks())->toBe($checks);
});

it('still counts the hourly limit an install set under its old name', function () {
    $keys = ['MP_AI_PROCESSING_RUNS_PER_HOUR', 'MP_AI_OBRADI_RUNS_PER_HOUR'];
    $had = array_intersect_key($_SERVER, array_flip($keys));
    $limit = function (array $env) use ($keys): int {
        // env() reads all three, and the api/.env of the install these tests run on may set either key
        foreach ($keys as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }
        $_SERVER = $env + $_SERVER;

        return (require config_path('ai.php'))['limits']['processing_runs_per_hour'];
    };
    try {
        expect($limit([]))->toBe(120)
            ->and($limit(['MP_AI_OBRADI_RUNS_PER_HOUR' => '7']))->toBe(7)
            ->and($limit(['MP_AI_PROCESSING_RUNS_PER_HOUR' => '9']))->toBe(9)
            ->and($limit(['MP_AI_PROCESSING_RUNS_PER_HOUR' => '9', 'MP_AI_OBRADI_RUNS_PER_HOUR' => '7']))->toBe(9);
    } finally {
        $limit($had);
    }
});
