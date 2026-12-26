<?php

use App\Domain\Nutrition\Writes\MealWrites;
use App\Domain\Strength\SessionWriter;
use App\Models\AiRunToken;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\PlanSession;
use App\Models\PlanWeek;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\TrainingPlan;
use App\Models\UserExercise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Nutrition\NutritionFixture;
use Tests\Feature\Strength\StrengthFixture;

/*
| The AI's only writes: cost one waiting meal, parse one waiting gym session (on the manual flows'
| rules), and store a plan or meal-plan change as a proposal that changes nothing. Synthetic data;
| today is Wednesday 2026-06-17.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(NutritionFixture::NOW_UTC);
    $this->user = StrengthFixture::user();
    NutritionFixture::goal($this->user);
});

function mealToken(Meal $meal): string
{
    return McpFixture::token($meal->user()->firstOrFail(), AiRunToken::SCOPE_OBRADI_MEAL, $meal);
}

function sessionToken(StrengthSession $session): string
{
    return McpFixture::token($session->user()->firstOrFail(), AiRunToken::SCOPE_OBRADI_STRENGTH, $session);
}

// --- cost_meal -------------------------------------------------------------------------------

it('costs the run\'s meal from the pantry exactly as the manual log costs the same food', function () {
    $bread = NutritionFixture::food($this->user, 'Sintetički hleb', 250.0, 8.0, 49.0, 2.0);
    NutritionFixture::portion($bread, 'parče', 45.0);
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'breakfast', '2 parčeta hleba');
    $token = mealToken($meal);

    $seen = McpFixture::read($token, 'meal_to_cost');
    expect($seen['meal']['sentence'])->toBe('2 parčeta hleba')->and($seen['costable'])->toBeTrue();

    $out = McpFixture::read($token, 'cost_meal', ['items' => [[
        'line' => '2 parčeta hleba', 'food_id' => $bread->id, 'amount' => 2, 'unit' => 'parče',
        'confidence' => 'high', 'assumption' => 'parče 45 g, izmereno',
    ]]]);
    $item = $out['meal']['items'][0];
    // the manual write of the same food and amount
    $manual = UserScope::actingAs($this->user, fn () => MealWrites::make(['local_date' => '2026-06-16', 'time' => '08:00'],
        ['kind' => 'food', 'food_id' => $bread->id, 'amount' => 2, 'unit' => 'parče'])->items()->first());

    expect($out['meal']['status'])->toBe('parsed')
        ->and($item['kcal'])->toEqual($manual->kcal)->toEqual(225.0)
        ->and($item['protein_g'])->toEqual($manual->protein_g)
        ->and($item['grams'])->toEqual(90.0)
        ->and($item['basis'])->toBe('pantry')
        ->and($item['confidence'])->toBe('medium') // the weaker half: a web composition
        ->and($out['day']['pending_ids'])->toBe([]);
    $row = UserScope::actingAs($this->user, fn () => $meal->items()->first());
    expect($row->line)->toBe('2 parčeta hleba')->and($row->assumption)->toBe('parče 45 g, izmereno');
    expect(Meal::query()->forUser($this->user)->find($meal->id)->parsed_by)->toBe('ai');
});

it('teaches the pantry in the same call: a new food with its portion, used by the item', function () {
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'lunch', 'činija sintetičkog pasulja');
    $out = McpFixture::read(mealToken($meal), 'cost_meal', [
        'foods' => [['ref' => 'pasulj', 'name' => 'Sintetički pasulj prebranac', 'kcal' => 130, 'protein_g' => 7, 'carb_g' => 18, 'fat_g' => 3,
            'source' => 'web', 'source_note' => 'tablica, prosek', 'aliases' => ['prebranac'],
            'portions' => [['unit' => 'činija', 'grams' => 350, 'source' => 'estimate', 'note' => 'srednja činija']]]],
        'items' => [['line' => 'činija sintetičkog pasulja', 'food' => 'pasulj', 'amount' => 1, 'unit' => 'činija', 'confidence' => 'low', 'assumption' => 'činija ~350 g']],
    ]);
    $food = Food::ownedBy($this->user)->where('name', 'Sintetički pasulj prebranac')->sole();

    expect($out['learned']['foods_created'][0]['food_id'])->toBe($food->id)
        ->and($food->source->value)->toBe('web')
        ->and(UserScope::actingAs($this->user, fn () => FoodPortion::query()->where('food_id', $food->id)->value('grams')))->toEqual(350.0)
        ->and($out['meal']['items'][0]['kcal'])->toEqual(455.0)
        ->and($out['meal']['items'][0]['basis'])->toBe('web');
});

it('never lets a weaker source overwrite a stronger one, and reports what it kept', function () {
    $own = NutritionFixture::food($this->user, 'Sintetički jogurt', 60.0, 3.0, 4.0, 3.0, ['source' => 'label']);
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'snack', 'sintetički jogurt 200 g');
    $out = McpFixture::read(mealToken($meal), 'cost_meal', [
        'foods' => [['ref' => 'j', 'name' => 'Sintetički jogurt', 'kcal' => 90, 'protein_g' => 5, 'carb_g' => 6, 'fat_g' => 5, 'source' => 'web']],
        'items' => [['line' => 'sintetički jogurt 200 g', 'food' => 'j', 'amount' => 200, 'confidence' => 'high']],
    ]);

    expect($out['learned']['foods_updated'][0]['food_id'])->toBe($own->id)
        ->and(collect($out['learned']['refused'])->pluck('field')->all())->toContain('kcal', 'protein_g')
        ->and((float) $own->fresh()->kcal)->toBe(60.0)
        ->and($out['meal']['items'][0]['kcal'])->toEqual(120.0) // the label's numbers, not the lookup's
        ->and(Food::ownedBy($this->user)->count())->toBe(1);

    // and the source an AI may claim never includes the user's own rank
    $other = NutritionFixture::pending($this->user, '2026-06-17', 'dinner', 'nešto');
    expect(McpFixture::error(mealToken($other), 'cost_meal', [
        'foods' => [['ref' => 'x', 'name' => 'X', 'kcal' => 100, 'source' => 'athlete']],
        'items' => [['line' => 'nešto', 'food' => 'x', 'amount' => 100, 'confidence' => 'low']],
    ]))->toContain('must be one of');
});

it('makes the user\'s own copy to weigh a portion of a shared food, and the item uses it', function () {
    $shared = Food::factory()->shared()->create(['name' => 'Synthetic catalogue bread', 'kcal' => 260.0, 'protein_g' => 9.0, 'carb_g' => 50.0, 'fat_g' => 3.0, 'source' => 'web']);
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'breakfast', 'kriška hleba');
    $out = McpFixture::read(mealToken($meal), 'cost_meal', [
        'portions' => [['food_id' => $shared->id, 'unit' => 'kriška', 'grams' => 40, 'source' => 'estimate']],
        'items' => [['line' => 'kriška hleba', 'food_id' => $shared->id, 'amount' => 1, 'unit' => 'kriška', 'confidence' => 'low', 'assumption' => 'kriška ~40 g']],
    ]);
    $copy = Food::ownedBy($this->user)->where('copied_from_id', $shared->id)->sole();

    expect($out['learned']['copied'][0])->toBe(['shared_food_id' => $shared->id, 'own_copy_id' => $copy->id])
        ->and($out['meal']['items'][0]['food_id'])->toBe($copy->id)
        ->and($out['meal']['items'][0]['kcal'])->toEqual(104.0)
        ->and(FoodPortion::query()->where('food_id', $shared->id)->count())->toBe(0); // the catalogue is untouched (shared rows only, nobody in context)
});

it('parks a meal on a question with no numbers, then costs it, and keeps a question beside a costed meal', function () {
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'lunch', 'udon iz kutije');
    $token = mealToken($meal);
    $parked = McpFixture::read($token, 'cost_meal', ['question' => 'Kolika je kutija - mala ili velika?']);
    expect($parked['meal']['status'])->toBe('needs_input')->and($parked['meal']['items'])->toBe([])
        ->and($parked['day']['needs_input_ids'])->toBe([$meal->id])
        ->and($parked['day']['totals']['kcal'] ?? null)->toBeNull();

    $done = McpFixture::read($token, 'cost_meal', [
        'items' => [['line' => 'udon iz kutije', 'name' => 'Udon, kutija', 'kcal' => 620, 'protein_g' => 20, 'confidence' => 'low', 'assumption' => 'velika kutija, procena 450-800 kcal']],
        'question' => 'Koliko je bilo rezanaca - cela kutija?',
    ]);
    expect($done['meal']['status'])->toBe('parsed')->and($done['meal']['question'])->toBe('Koliko je bilo rezanaca - cela kutija?')
        ->and($done['meal']['items'][0]['basis'])->toBe('estimate')
        ->and($done['meal']['items'][0]['fat_g'])->toBeNull(); // not stated, not 0

    // processed meals are not processed again
    expect(McpFixture::error($token, 'cost_meal', ['question' => 'opet?']))->toContain('already_costed');
});

it('costs a sentence that is one serving of a recipe from its per-serving figures and stamps it', function () {
    $recipe = NutritionFixture::recipe($this->user);
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'breakfast', 'porcija sintetičke kaše');
    $out = McpFixture::read(mealToken($meal), 'cost_meal', ['items' => [['line' => 'porcija sintetičke kaše', 'recipe_id' => $recipe->id, 'servings' => 1.5, 'confidence' => 'high']]]);

    expect($out['meal']['items'][0]['kcal'])->toEqual(round(2540 / 4 * 1.5, 1))
        ->and($out['meal']['recipe']['id'])->toBe($recipe->id)
        ->and($out['meal']['items'][0]['kind'])->toBe('recipe');
});

it('writes nothing when any part of the call is refused', function () {
    $bread = NutritionFixture::food($this->user, 'Sintetički hleb', 250.0, 8.0, 49.0, 2.0);
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'breakfast', 'hleb i nešto');
    $error = McpFixture::error(mealToken($meal), 'cost_meal', [
        'foods' => [['ref' => 'n', 'name' => 'Sintetičko nešto', 'kcal' => 100, 'source' => 'estimate']],
        'items' => [
            ['line' => 'nešto', 'food' => 'n', 'amount' => 100, 'confidence' => 'low'],
            ['line' => 'hleb', 'food_id' => $bread->id, 'amount' => 2, 'unit' => 'kašika', 'confidence' => 'low'], // no such portion
        ],
    ]);
    expect($error)->toContain('unknown_unit')
        ->and(Food::ownedBy($this->user)->count())->toBe(1)
        ->and($meal->fresh()->status->value)->toBe('pending')
        ->and(UserScope::actingAs($this->user, fn () => $meal->items()->count()))->toBe(0);
});

// --- parse_strength_session ------------------------------------------------------------------

it('parses the run\'s gym session line by line: sets, a per-side set, a hold and an alias taught in the same call', function () {
    $cat = StrengthFixture::catalogue();
    StrengthFixture::book($this->user, $cat['Back_Squat'], ['čučanj']);
    $session = StrengthSession::factory()->for($this->user)->create(['local_date' => '2026-06-17',
        'sentence' => "noge:\nčučanj 5x5 85\n2 x 6 x 16kg bugarski\nplank 3x60s"]);
    $token = sessionToken($session);

    $lines = McpFixture::read($token, 'session_to_parse')['lines'];
    expect(array_column($lines, 'line'))->toBe(['noge:', 'čučanj 5x5 85', '2 x 6 x 16kg bugarski', 'plank 3x60s'])
        ->and(array_unique(array_column($lines, 'state')))->toBe(['open']);

    $out = McpFixture::read($token, 'parse_strength_session', [
        'aliases' => [['exercise' => 'Bulgarian_Split_Squat', 'alias' => 'bugarski']],
        'context' => ['noge:'],
        'items' => [
            ['line' => 'čučanj 5x5 85', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text',
                'sets' => array_fill(0, 5, ['reps' => 5, 'weight_kg' => 85])],
            ['line' => '2 x 6 x 16kg bugarski', 'exercise' => 'Bulgarian_Split_Squat', 'metric' => 'weight_reps', 'basis' => 'text',
                'note' => '2 x = leva pa desna noga, jedna serija; 16 kg ukupno', 'sets' => [['reps' => 6, 'weight_kg' => 16, 'per_side' => true]]],
            ['line' => 'plank 3x60s', 'exercise' => 'Plank', 'metric' => 'time', 'basis' => 'text',
                'sets' => array_fill(0, 3, ['seconds' => 60, 'weight_kg' => null])],
        ],
    ]);

    expect($out['state'])->toBe('parsed')
        ->and($out['open_lines'])->toBe([])
        ->and($out['session']['totals']['sets'])->toBe(9)
        ->and(collect($out['session']['exercises'])->pluck('name')->all())->toBe(['Back Squat', 'Bulgarian Split Squat', 'Plank'])
        ->and($out['session']['exercises'][1]['sets'][0]['per_side'])->toBeTrue()
        ->and($out['session']['exercises'][2]['sets'][0]['weight_kg'])->toBeNull()
        ->and($out['learned']['aliases'][0]['alias'])->toBe('bugarski');
    $entry = UserExercise::query()->forUser($this->user)->where('key', 'Bulgarian_Split_Squat')->sole();
    expect($entry->aliases)->toContain('bugarski')->and($entry->source->value ?? $entry->source)->toBe('text'); // never athlete
    $fresh = $session->fresh();
    expect($fresh->context)->toBe(['noge:'])->and($fresh->parsed_by)->toBe('ai')->and($fresh->sentence)->toBe($session->sentence);
});

it('leaves a half-answered session waiting with its question, and finishes it when the rest is answered', function () {
    StrengthFixture::catalogue();
    $session = StrengthSession::factory()->for($this->user)->create(['sentence' => "zgibovi 3x8\nsanke na kraju"]);
    $token = sessionToken($session);
    $first = McpFixture::read($token, 'parse_strength_session', [
        'items' => [['line' => 'zgibovi 3x8', 'exercise' => 'Pullups', 'metric' => 'reps', 'basis' => 'text', 'sets' => array_fill(0, 3, ['reps' => 8])]],
        'question' => '«sanke» - koja je to vežba, i koliko serija?',
    ]);
    expect($first['state'])->toBe('needs_input')->and($first['open_lines'])->toBe(['sanke na kraju'])
        ->and($session->fresh()->question)->toBe('«sanke» - koja je to vežba, i koliko serija?');

    $second = McpFixture::read($token, 'parse_strength_session', [
        'items' => [['line' => 'sanke na kraju', 'name' => 'Sled Pull', 'metric' => 'distance', 'basis' => 'estimate', 'sets' => [['distance_m' => 40]]]],
    ]);
    expect($second['state'])->toBe('parsed')->and($second['session']['exercises'])->toHaveCount(2)
        ->and($session->fresh()->question)->toBeNull()
        ->and(UserExercise::query()->forUser($this->user)->where('name', 'Sled Pull')->first()->source->value)->toBe('text');
});

it('refuses a line that is not in the sentence, a Serbian movement name, a zero weight and an empty set', function () {
    StrengthFixture::catalogue();
    $session = StrengthSession::factory()->for($this->user)->create(['sentence' => 'čučanj 5x5 85']);
    $token = sessionToken($session);
    $sets = [['reps' => 5, 'weight_kg' => 85]];

    expect(McpFixture::error($token, 'parse_strength_session', ['items' => [['line' => 'čučanj 5x5 90', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => $sets]]]))
        ->toContain('line_not_in_sentence')
        ->and(McpFixture::error($token, 'parse_strength_session', ['items' => [['line' => 'čučanj 5x5 85', 'name' => 'Čučanj sa šipkom', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => $sets]]]))
        ->toContain('name_not_english')
        ->and(McpFixture::error($token, 'parse_strength_session', ['items' => [['line' => 'čučanj 5x5 85', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => [['reps' => 5, 'weight_kg' => 0]]]]]))
        ->toContain('must be more than 0')
        ->and(McpFixture::error($token, 'parse_strength_session', ['items' => [['line' => 'čučanj 5x5 85', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'athlete', 'sets' => $sets]]]))
        ->toContain('must be one of')
        ->and(McpFixture::error($token, 'parse_strength_session', ['items' => [['line' => 'čučanj 5x5 85', 'exercise' => 'Back_Squat', 'metric' => 'weight_reps', 'basis' => 'text', 'sets' => [['kind' => 'normal']]]]]))
        ->toContain('set_empty');
    expect($session->fresh()->status->value)->toBe('pending')->and(UserScope::actingAs($this->user, fn () => $session->exercises()->count()))->toBe(0);
});

it('refuses to parse a manual session', function () {
    $manual = UserScope::actingAs($this->user, fn () => (new SessionWriter($this->user))->createSession(['local_date' => '2026-06-17']))[0];
    $item = ['items' => [['line' => 'x 3x5', 'name' => 'Synthetic Move', 'metric' => 'reps', 'basis' => 'text', 'sets' => [['reps' => 5]]]]];
    expect(McpFixture::error(sessionToken($manual), 'parse_strength_session', $item))->toContain('not_manual')
        ->and(McpFixture::read(sessionToken($manual), 'session_to_parse')['parsable'])->toBeFalse();
});

it('parses an imported session and costs an imported meal like any other, keeping their source', function () {
    $session = StrengthSession::factory()->for($this->user)->create(['source' => 'import', 'sentence' => 'x 3x5']);
    $meal = Meal::factory()->for($this->user)->create(['local_date' => '2026-06-17', 'slot' => 'breakfast', 'time' => '08:00',
        'sentence' => 'synthetic kifla', 'status' => 'pending', 'source' => 'import']);
    $item = ['items' => [['line' => 'x 3x5', 'name' => 'Synthetic Move', 'metric' => 'reps', 'basis' => 'text', 'sets' => [['reps' => 5]]]]];
    $cost = ['items' => [['line' => 'synthetic kifla', 'name' => 'kifla', 'kcal' => 280, 'confidence' => 'low', 'assumption' => 'jedna kifla']]];

    expect(McpFixture::read(mealToken($meal), 'meal_to_cost'))->toMatchArray(['costable' => true, 'reason' => null])
        ->and(McpFixture::read(sessionToken($session), 'session_to_parse')['parsable'])->toBeTrue();
    $costed = McpFixture::read(mealToken($meal), 'cost_meal', $cost);
    $parsed = McpFixture::read(sessionToken($session), 'parse_strength_session', $item);
    expect($costed['meal']['status'])->toBe('parsed')->and($costed['meal']['source'])->toBe('import')
        ->and($parsed['state'])->toBe('parsed')
        ->and($parsed['session']['session'])->toMatchArray(['source' => 'import']);
});

// --- proposals -------------------------------------------------------------------------------

it('stores a training plan change as a pending proposal with the exact diff, and changes nothing', function () {
    $plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-06-15', 'end_date' => '2026-07-12']);
    $week = PlanWeek::factory()->for($plan)->create(['start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    $long = PlanSession::factory()->for($week, 'week')->create(['local_date' => '2026-06-20', 'dose_text' => '24km', 'load_planned' => 150.0]);
    $past = PlanSession::factory()->for($week, 'week')->create(['local_date' => '2026-06-16']);
    $token = McpFixture::token($this->user);

    $out = McpFixture::read($token, 'propose_plan_change', [
        'summary' => 'Dugi trk u nedelju umesto u subotu.', 'why' => 'Subota je posle teškog petka.',
        'gives_up' => 'Jedan dan manje oporavka pred ponedeljak.',
        'changes' => [['op' => 'move', 'session_id' => $long->id, 'date' => '2026-06-21'], ['op' => 'change', 'session_id' => $long->id, 'dose' => '22km', 'load_planned' => 135]],
    ]);
    $row = PlanProposal::query()->forUser($this->user)->findOrFail($out['proposal_id']);

    expect($out['applied'])->toBeFalse()->and($row->status->value)->toBe('pending')
        ->and($row->training_plan_id)->toBe($plan->id)
        ->and($row->payload['changes'][0]['before'])->toMatchArray(['date' => '2026-06-20', 'dose' => '24km', 'load_planned' => 150])
        ->and($row->payload['changes'][0]['after'])->toBe(['date' => '2026-06-21'])
        ->and($row->payload['gives_up'])->toContain('oporavka')
        ->and($long->fresh()->local_date->format('Y-m-d'))->toBe('2026-06-20') // nothing moved
        ->and($long->fresh()->dose_text)->toBe('24km');

    expect(McpFixture::error($token, 'propose_plan_change', ['summary' => 's', 'why' => 'w', 'gives_up' => 'g',
        'changes' => [['op' => 'remove', 'session_id' => $past->id]]]))->toContain('day_is_over');

    // a revised proposal in the same conversation replaces the pending one
    $next = McpFixture::read($token, 'propose_plan_change', ['summary' => 's2', 'why' => 'w', 'gives_up' => 'g',
        'changes' => [['op' => 'skip', 'session_id' => $long->id, 'skip_reason' => 'choice']]]);
    expect($next['superseded'])->toBe(1)->and($row->fresh()->status->value)->toBe('superseded');
});

it('stores a meal plan change as a proposal and leaves the plan as it is', function () {
    $mealPlan = MealPlan::factory()->for($this->user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
    $entry = MealPlanEntry::factory()->for($mealPlan)->create(['local_date' => '2026-06-18', 'slot' => 'lunch', 'servings' => 1.0]);
    $recipe = NutritionFixture::recipe($this->user);
    $token = McpFixture::token($this->user);

    $out = McpFixture::read($token, 'propose_meal_plan_change', ['summary' => 'Više proteina u četvrtak.', 'why' => 'Cilj 160 g, planirano 110 g.',
        'changes' => [['op' => 'change', 'entry_id' => $entry->id, 'servings' => 1.5], ['op' => 'add', 'date' => '2026-06-19', 'slot' => 'dinner', 'recipe_id' => $recipe->id]]]);
    $row = PlanProposal::query()->forUser($this->user)->findOrFail($out['proposal_id']);

    expect($row->kind->value)->toBe('meal_plan')->and($row->meal_plan_id)->toBe($mealPlan->id)
        ->and($row->payload['changes'][0]['before']['servings'])->toEqual(1.0)
        ->and($row->payload['changes'][0]['after'])->toBe(['servings' => 1.5])
        ->and((float) $entry->fresh()->servings)->toBe(1.0)
        ->and(MealPlanEntry::query()->forUser($this->user)->count())->toBe(1);

    expect(McpFixture::error($token, 'propose_meal_plan_change', ['summary' => 's', 'why' => 'w',
        'changes' => [['op' => 'add', 'date' => '2026-06-16', 'slot' => 'lunch', 'sentence' => 'x']]]))->toContain('day_is_over');
});

it('caps the proposals one run may store', function () {
    $plan = TrainingPlan::factory()->for($this->user)->create(['start_date' => '2026-06-15', 'end_date' => '2026-07-12']);
    $week = PlanWeek::factory()->for($plan)->create(['start_date' => '2026-06-15', 'end_date' => '2026-06-21']);
    $s = PlanSession::factory()->for($week, 'week')->create(['local_date' => '2026-06-20']);
    $token = McpFixture::token($this->user);
    $args = ['summary' => 's', 'why' => 'w', 'gives_up' => 'g', 'changes' => [['op' => 'skip', 'session_id' => $s->id, 'skip_reason' => 'choice']]];
    for ($i = 0; $i < 5; $i++) {
        McpFixture::read($token, 'propose_plan_change', $args);
    }
    expect(McpFixture::error($token, 'propose_plan_change', $args))->toContain('too_many_proposals');
});
