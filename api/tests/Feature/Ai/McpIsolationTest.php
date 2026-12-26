<?php

use App\Models\Activity;
use App\Models\AiRunToken;
use App\Models\Food;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Nutrition\NutritionFixture;
use Tests\Feature\Strength\StrengthFixture;
use Tests\Feature\Training\TrainingFixture;

/*
| A run acts as its token's user and no one else: user A's token never reads or writes user B's
| rows, also when the model names B's ids or adds a user id, an email or a thread id; a chat run
| cannot cost a meal; an obradi run reaches its one meal or session and nothing else.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(TrainingFixture::NOW_UTC);
    $this->a = StrengthFixture::user();
    $this->b = StrengthFixture::user();
    foreach ([$this->a, $this->b] as $u) {
        NutritionFixture::goal($u);
        TrainingFixture::run($u, '2026-06-15');
    }
    $this->bRun = Activity::query()->forUser($this->b)->sole();
    $this->bFood = NutritionFixture::food($this->b, 'Tuđi sintetički hleb', 250.0, 8.0, 49.0, 2.0);
    NutritionFixture::portion($this->bFood, 'parče', 45.0);
    $this->bMeal = NutritionFixture::pending($this->b, '2026-06-17', 'lunch', 'tuđi obrok');
    $this->bSession = StrengthSession::factory()->for($this->b)->create(['sentence' => 'tuđi trening 3x5']);
    $plan = TrainingPlan::factory()->for($this->b)->create(['start_date' => '2026-06-15', 'end_date' => '2026-07-12']);
    $week = PlanWeek::factory()->for($plan)->create(['start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    $this->bPlan = $plan;
    $this->bPlanSession = PlanSession::factory()->for($week, 'week')->create(['local_date' => '2026-06-20']);
    $mealPlan = MealPlan::factory()->for($this->b)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $this->bEntry = MealPlanEntry::factory()->for($mealPlan)->create(['local_date' => '2026-06-19']);
});

/** Every row of B in every table, read past the scopes: what A's run must leave as it was. */
function rowsOf(User $user): array
{
    $out = [];
    foreach (DB::table('information_schema.columns')->where('table_schema', 'public')->where('column_name', 'user_id')->orderBy('table_name')->pluck('table_name') as $table) {
        $out[$table] = DB::table($table)->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    return $out;
}

it('never shows A\'s run a row of B, whatever ids the model names', function () {
    $before = rowsOf($this->b);
    $token = McpFixture::token($this->a);

    expect(McpFixture::error($token, 'activity', ['id' => $this->bRun->id]))->toContain('not_found')
        ->and(McpFixture::error($token, 'strength', ['view' => 'session', 'id' => $this->bSession->id]))->toContain('not_found')
        ->and(McpFixture::error($token, 'plan', ['plan_id' => $this->bPlan->id]))->toContain('not_found');

    $feed = McpFixture::read($token, 'activities');
    expect($feed['total'])->toBe(1)->and(collect($feed['activities'])->pluck('id')->all())->not->toContain($this->bRun->id);
    $day = McpFixture::read($token, 'food_day');
    expect($day['pending_ids'])->toBe([]);
    $search = McpFixture::read($token, 'pantry_search', ['q' => 'tuđi sintetički hleb']);
    expect($search['exact'])->toBeNull()->and($search['search']['foods'])->toBe([]);
    expect(McpFixture::read($token, 'strength', ['view' => 'sessions'])['total'])->toBe(0)
        ->and(McpFixture::read($token, 'plan')['plans'])->toBe([]);

    // a user id, an email or a thread id the model adds is refused, never read
    foreach ([['user_id' => $this->b->id], ['email' => $this->b->email], ['thread_id' => 1], ['user' => $this->b->id]] as $extra) {
        expect(McpFixture::error($token, 'training_today', $extra))->toContain('is not an argument of this tool');
        expect(McpFixture::error($token, 'food_day', $extra + ['date' => '2026-06-17']))->toContain('is not an argument of this tool');
    }

    expect(rowsOf($this->b))->toBe($before);
});

it('never lets A\'s run propose a change to B\'s plans', function () {
    $token = McpFixture::token($this->a);
    $plan = TrainingPlan::factory()->for($this->a)->create(['start_date' => '2026-06-15', 'end_date' => '2026-07-12']);
    MealPlan::factory()->for($this->a)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $bRecipe = NutritionFixture::recipe($this->b);
    $before = rowsOf($this->b);

    expect(McpFixture::error($token, 'propose_plan_change', ['plan_id' => $this->bPlan->id, 'summary' => 's', 'why' => 'w', 'gives_up' => 'g',
        'changes' => [['op' => 'skip', 'session_id' => $this->bPlanSession->id, 'skip_reason' => 'choice']]]))->toContain('not_found')
        // B's session named inside A's own plan
        ->and(McpFixture::error($token, 'propose_plan_change', ['plan_id' => $plan->id, 'summary' => 's', 'why' => 'w', 'gives_up' => 'g',
            'changes' => [['op' => 'skip', 'session_id' => $this->bPlanSession->id, 'skip_reason' => 'choice']]]))->toContain('not_found')
        ->and(McpFixture::error($token, 'propose_meal_plan_change', ['summary' => 's', 'why' => 'w',
            'changes' => [['op' => 'remove', 'entry_id' => $this->bEntry->id]]]))->toContain('not_found')
        ->and(McpFixture::error($token, 'propose_meal_plan_change', ['summary' => 's', 'why' => 'w',
            'changes' => [['op' => 'add', 'date' => '2026-06-19', 'slot' => 'dinner', 'recipe_id' => $bRecipe->id]]]))->toContain('not_found');

    expect(PlanProposal::query()->acrossUsers()->count())->toBe(0)
        ->and(rowsOf($this->b))->toBe($before);
});

it('lets an obradi_meal run cost its one meal only: no other meal, no meal of B, no food of B', function () {
    $mine = NutritionFixture::pending($this->a, '2026-06-17', 'breakfast', 'moj obrok');
    $other = NutritionFixture::pending($this->a, '2026-06-17', 'dinner', 'moj drugi obrok');
    $food = NutritionFixture::food($this->a, 'Moj sintetički hleb', 250.0, 8.0, 49.0, 2.0);
    $before = rowsOf($this->b);
    $token = McpFixture::token($this->a, AiRunToken::SCOPE_OBRADI_MEAL, $mine);
    $item = fn (array $x = []) => ['items' => [$x + ['line' => 'moj obrok', 'food_id' => $food->id, 'amount' => 100, 'confidence' => 'medium']]];

    // no argument can name the meal
    expect(McpFixture::error($token, 'cost_meal', ['meal_id' => $other->id] + $item()))->toContain('is not an argument of this tool')
        ->and(McpFixture::error($token, 'cost_meal', ['meal_id' => $this->bMeal->id] + $item()))->toContain('is not an argument of this tool')
        // B's food, by id, in an item or a portion
        ->and(McpFixture::error($token, 'cost_meal', $item(['food_id' => $this->bFood->id])))->toContain('not_found')
        ->and(McpFixture::error($token, 'cost_meal', ['portions' => [['food_id' => $this->bFood->id, 'unit' => 'kriška', 'grams' => 30, 'source' => 'estimate']]] + $item()))->toContain('not_found');

    McpFixture::read($token, 'cost_meal', $item());
    expect($mine->fresh()->status->value)->toBe('parsed')
        ->and($other->fresh()->status->value)->toBe('pending')
        ->and($this->bMeal->fresh()->status->value)->toBe('pending')
        ->and(rowsOf($this->b))->toBe($before);
});

it('keeps each scope to its own tools: chat cannot cost a meal, obradi_meal cannot touch a session', function () {
    $mine = NutritionFixture::pending($this->a, '2026-06-17', 'breakfast', 'moj obrok');
    $session = StrengthSession::factory()->for($this->a)->create(['sentence' => 'moj trening 3x5']);
    $chat = McpFixture::token($this->a);
    $meal = McpFixture::token($this->a, AiRunToken::SCOPE_OBRADI_MEAL, $mine);
    $gym = McpFixture::token($this->a, AiRunToken::SCOPE_OBRADI_STRENGTH, $session);

    $notFound = fn (string $token, string $tool, array $args = []) => McpFixture::call($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $args])
        ->assertStatus(400)->assertJsonPath('error.code', -32602)->assertJsonPath('error.message', "Tool [{$tool}] not found.");

    $notFound($chat, 'cost_meal', ['items' => []]);
    $notFound($chat, 'parse_strength_session');
    $notFound($chat, 'meal_to_cost');
    $notFound($meal, 'parse_strength_session');
    $notFound($meal, 'strength', ['view' => 'sessions']);
    $notFound($meal, 'session_to_parse');
    $notFound($meal, 'activities');
    $notFound($meal, 'propose_plan_change');
    $notFound($gym, 'cost_meal');
    $notFound($gym, 'food_day');
    $notFound($gym, 'propose_meal_plan_change');

    expect($mine->fresh()->status->value)->toBe('pending')->and($session->fresh()->status->value)->toBe('pending');
});

it('lets an obradi_strength run parse its one session only', function () {
    StrengthFixture::catalogue();
    $mine = StrengthSession::factory()->for($this->a)->create(['sentence' => 'zgibovi 3x8']);
    $other = StrengthSession::factory()->for($this->a)->create(['sentence' => 'zgibovi 3x8']);
    $before = rowsOf($this->b);
    $token = McpFixture::token($this->a, AiRunToken::SCOPE_OBRADI_STRENGTH, $mine);
    $items = ['items' => [['line' => 'zgibovi 3x8', 'exercise' => 'Pullups', 'metric' => 'reps', 'basis' => 'text', 'sets' => [['reps' => 8], ['reps' => 8], ['reps' => 8]]]]];

    expect(McpFixture::error($token, 'parse_strength_session', ['session_id' => $other->id] + $items))->toContain('is not an argument of this tool')
        ->and(McpFixture::error($token, 'parse_strength_session', ['items' => [['user_exercise_id' => 999999] + $items['items'][0]]]))->toContain('not_found')
        ->and(McpFixture::error($token, 'strength', ['view' => 'session', 'id' => $this->bSession->id]))->toContain('not_found');

    expect(McpFixture::read($token, 'parse_strength_session', $items)['state'])->toBe('parsed')
        ->and($other->fresh()->status->value)->toBe('pending')
        ->and($this->bSession->fresh()->status->value)->toBe('pending')
        ->and(rowsOf($this->b))->toBe($before);
});

it('makes the token\'s user the only user in context, even with another user signed in on the same request', function () {
    $token = McpFixture::token($this->a);
    $this->actingAs($this->b); // a session of B would only matter if /mcp read one; it must not
    $feed = McpFixture::read($token, 'activities');
    expect(collect($feed['activities'])->pluck('id')->all())->not->toContain($this->bRun->id)->and($feed['total'])->toBe(1);
});

it('keeps A\'s own meal out of reach once it is deleted mid-run', function () {
    $mine = NutritionFixture::pending($this->a, '2026-06-17', 'breakfast', 'moj obrok');
    $token = McpFixture::token($this->a, AiRunToken::SCOPE_OBRADI_MEAL, $mine);
    UserScope::actingAs($this->a, fn () => Meal::query()->whereKey($mine->id)->delete());
    // the token went with its meal (same-user foreign key, cascade): the run is locked out
    McpFixture::call($token, 'tools/list')->assertStatus(401);
    expect(Food::ownedBy($this->a)->count())->toBe(0);
});
