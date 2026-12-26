<?php

use App\Models\Exercise;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanEntry;
use App\Models\PlanProposal;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The migration that gives the meal slots and the movement patterns their English names, run over
| rows as an earlier version stored them: the schema is rolled back, the rows are written with the
| old words, and the migration runs again. Nothing may be lost, hidden or look edited: a meal
| keeps its version, so a change made offline before the update is still accepted after it.
*/

uses(RefreshDatabase::class);

const STORED_SLOTS = ['dorucak' => 'breakfast', 'rucak' => 'lunch', 'uzina' => 'snack', 'vecera' => 'dinner'];
const STORED_PATTERNS = ['cucanj' => 'squat', 'kuk' => 'hinge', 'potisak' => 'push', 'vuca' => 'pull',
    'trup' => 'core', 'noge' => 'legs', 'istezanje' => 'stretching', 'ostalo' => 'other'];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->migration = require database_path('migrations/2026_12_26_200000_rename_meal_slots_and_movement_patterns.php');
});

/** Every column of a table, by id, as the database holds it. */
function storedRows(string $table): array
{
    return DB::table($table)->orderBy('id')->get()->keyBy('id')->map(fn ($r) => (array) $r)->all();
}

/** The length of a slot column and the words its check allows. */
function slotColumn(string $table): array
{
    $length = DB::selectOne("select character_maximum_length as n from information_schema.columns where table_name = ? and column_name = 'slot'", [$table])->n;
    $check = DB::selectOne('select pg_get_constraintdef(oid) as def from pg_constraint where conname = ?', ["{$table}_slot_check"])->def;
    preg_match_all("/'([a-z]+)'/", $check, $words);

    return [$length, $words[1]];
}

/** Two athletes' rows as they are now, put back to the old words by rolling the migration back. */
function rowsWithOldWords(object $test): array
{
    $made = [];
    foreach (['a', 'b'] as $who) {
        $user = F::user();
        $plan = MealPlan::factory()->for($user)->create(['week_start' => '2026-06-15', 'week_end' => '2026-06-21']);
        foreach ([...array_values(STORED_SLOTS), null] as $i => $slot) {
            // a sentence that has the old words in it is what the athlete typed and stays
            $made[$who]['meals'][$slot ?? 'none'] = Meal::factory()->for($user)->create(['local_date' => '2026-06-16', 'slot' => $slot, 'time' => '12:00',
                'sentence' => 'vecera kod babe, rucak "za poneti"', 'note' => 'uzina', 'client_id' => "stored-{$who}-{$i}", 'updated_at' => '2026-06-16 10:00:00']);
            if ($slot !== null) {
                foreach ([1, 2] as $n) {
                    $made[$who]['entries']["{$slot} {$n}"] = MealPlanEntry::factory()->for($plan)->create(['local_date' => '2026-06-18', 'slot' => $slot, 'n' => $n,
                        'entry_key' => MealPlanEntry::keyFor('2026-06-18', $slot, $n), 'title' => 'rucak:vecera:1', 'updated_at' => '2026-06-16 10:00:00']);
                }
            }
        }
        $made[$who] += ['user' => $user, 'plan' => $plan];
    }
    $test->migration->down();

    return $made;
}

/** One planned meal as a proposal keeps it. */
function storedValues(string $slot, int $n = 1, array $more = []): array
{
    return $more + ['entry_key' => "2026-06-18:{$slot}:{$n}", 'date' => '2026-06-18', 'slot' => $slot, 'title' => 'rucak:vecera:1', 'recipe_id' => null,
        'sentence' => null, 'servings' => 1.0, 'time' => null, 'kcal' => null, 'skipped' => false];
}

it('renames every slot, entry key and pattern, and touches nothing else, once and again', function () {
    $made = rowsWithOldWords($this);
    expect(slotColumn('meals'))->toBe([8, array_keys(STORED_SLOTS)])
        ->and(slotColumn('meal_plan_entries'))->toBe([8, array_keys(STORED_SLOTS)]);
    foreach (array_keys(STORED_PATTERNS) as $i => $old) {
        Exercise::factory()->create(['slug' => "Stored_{$i}", 'pattern' => $old, 'aliases' => [$old], 'instructions' => $old, 'updated_at' => '2026-06-01 10:00:00']);
        UserExercise::factory()->for($made['a']['user'])->create(['name' => "Own {$old}", 'pattern' => $old, 'updated_at' => '2026-06-01 10:00:00']);
    }
    // a pattern nobody knows, none at all, and a new word that is there already
    Exercise::factory()->create(['slug' => 'Stored_x', 'pattern' => 'kettlebell flow']);
    Exercise::factory()->create(['slug' => 'Stored_y', 'pattern' => null]);
    Exercise::factory()->create(['slug' => 'Stored_z', 'pattern' => 'hinge']);

    $tables = ['meals', 'meal_plan_entries', 'exercises', 'user_exercises'];
    $before = array_combine($tables, array_map('storedRows', $tables));
    expect(array_count_values(array_filter(array_column($before['meals'], 'slot'))))->toEqual(array_fill_keys(array_keys(STORED_SLOTS), 2))
        ->and(array_column($before['meal_plan_entries'], 'entry_key'))->toContain('2026-06-18:rucak:2');

    // what every row must read afterwards: the same row, but for the renamed words
    $expected = $before;
    foreach (['meals', 'meal_plan_entries'] as $table) {
        foreach ($expected[$table] as &$row) {
            if ($row['slot'] !== null) {
                $old = $row['slot'];
                $row['slot'] = STORED_SLOTS[$old];
                if (isset($row['entry_key'])) {
                    $row['entry_key'] = "2026-06-18:{$row['slot']}:{$row['n']}";
                }
            }
        }
        unset($row);
    }
    foreach (['exercises', 'user_exercises'] as $table) {
        foreach ($expected[$table] as &$row) {
            $row['pattern'] = STORED_PATTERNS[$row['pattern']] ?? $row['pattern'];
        }
        unset($row);
    }

    $this->travel(1)->hours(); // a touched updated_at would show
    foreach (['once', 'again'] as $time) {
        $this->migration->up();
        foreach ($tables as $table) {
            expect(storedRows($table))->toBe($expected[$table], "{$table}, {$time}");
        }
        expect(slotColumn('meals'))->toBe([16, array_values(STORED_SLOTS)])
            ->and(slotColumn('meal_plan_entries'))->toBe([16, array_values(STORED_SLOTS)]);
    }

    // back and forth again: the same rows
    $this->migration->down();
    foreach (['meals', 'meal_plan_entries'] as $table) {
        expect(storedRows($table))->toBe($before[$table]);
    }
    $this->migration->up();
    expect(storedRows('meals'))->toBe($expected['meals']);
});

it('runs on empty tables, and the database refuses an old word afterwards', function () {
    $this->migration->down();
    $this->migration->up();
    expect(DB::table('meals')->count())->toBe(0);

    $user = F::user();
    $row = ['user_id' => $user->id, 'local_date' => '2026-06-16', 'sentence' => 'x', 'status' => 'pending', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()];
    DB::table('meals')->insert($row + ['slot' => 'breakfast']);
    DB::beginTransaction();
    expect(fn () => DB::table('meals')->insert($row + ['slot' => 'rucak']))->toThrow(QueryException::class, 'meals_slot_check');
    DB::rollBack();
});

it('renames the two fields of a meal plan proposal and none of its sentences', function () {
    $user = F::user();
    $words = 'pomeri "slot": "rucak" na veceru, \"entry_key\": \"2026-06-18:rucak:1\"';
    $payload = fn (array $w) => ['why' => $words, 'changes' => [
        ['op' => 'change', 'entry_id' => 1, 'before' => storedValues($w['rucak'], 1, ['sentence' => $words]), 'after' => ['slot' => $w['vecera'], 'title' => 'rucak']],
        ['op' => 'add', 'entry_id' => null, 'before' => null, 'after' => ['date' => '2026-06-19', 'slot' => $w['dorucak'], 'sentence' => 'uzina: vecera']],
        ['op' => 'remove', 'entry_id' => 2, 'before' => storedValues($w['uzina'], 2), 'after' => null],
        ['op' => 'skip', 'entry_id' => 3, 'before' => storedValues($w['dorucak']), 'after' => null],
    ]];
    $old = $payload(array_combine(array_keys(STORED_SLOTS), array_keys(STORED_SLOTS)));
    $ids = [];
    foreach (['pending', 'accepted', 'rejected', 'superseded'] as $status) {
        $ids[] = PlanProposal::factory()->for($user)->create(['kind' => 'meal_plan', 'status' => $status, 'payload' => $old, 'updated_at' => '2026-06-16 10:00:00'])->id;
    }
    $training = PlanProposal::factory()->for($user)->create(['kind' => 'training_plan', 'payload' => ['changes' => [['slot' => 'rucak']]]]);

    foreach (['once', 'again'] as $time) {
        $this->migration->up();
        foreach (PlanProposal::forUser($user)->whereKey($ids)->get() as $row) {
            expect($row->payload)->toEqual($payload(STORED_SLOTS), $time)
                ->and($row->updated_at->toDateTimeString())->toBe('2026-06-16 10:00:00');
        }
        expect(PlanProposal::forUser($user)->find($training->id)->payload)->toBe(['changes' => [['slot' => 'rucak']]]);
    }
    $this->migration->down();
    expect(PlanProposal::forUser($user)->find($ids[0])->payload)->toEqual($old);
});

it('leaves a waiting proposal that can still be accepted', function () {
    $made = rowsWithOldWords($this)['a'];
    ['user' => $user, 'plan' => $plan, 'entries' => $entries] = $made;
    $proposal = PlanProposal::factory()->for($user)->create(['kind' => 'meal_plan', 'meal_plan_id' => $plan->id, 'payload' => ['why' => 'w', 'week' => '2026-06-15', 'changes' => [
        ['op' => 'change', 'entry_id' => $entries['lunch 1']->id, 'before' => storedValues('rucak', 1, ['kcal' => $entries['lunch 1']->kcal]), 'after' => ['slot' => 'vecera']],
        ['op' => 'skip', 'entry_id' => $entries['snack 1']->id, 'before' => storedValues('uzina', 1, ['kcal' => $entries['snack 1']->kcal]), 'after' => null],
        ['op' => 'add', 'entry_id' => null, 'before' => null, 'after' => ['date' => '2026-06-19', 'slot' => 'dorucak', 'sentence' => 'three synthetic eggs']],
    ]]]);
    $this->migration->up();

    $this->actingAs($user)->getJson("/api/v1/ai/proposals/{$proposal->id}")->assertOk()->assertJsonPath('proposal.applicable', true)->assertJsonPath('proposal.problems', []);
    $this->postJson("/api/v1/ai/proposals/{$proposal->id}/accept")->assertOk()
        ->assertJsonPath('applied', ['added' => 1, 'changed' => 1, 'removed' => 0, 'skipped' => 1]);
    expect(MealPlanEntry::forUser($user)->where('local_date', '2026-06-18')->where('slot', 'dinner')->count())->toBe(3)
        ->and(MealPlanEntry::forUser($user)->where('local_date', '2026-06-19')->value('entry_key'))->toBe('2026-06-19:breakfast:1');
});

it('shows every meal of the diary, and accepts a change that waited offline since before the update', function () {
    $made = rowsWithOldWords($this)['a'];
    $lunch = $made['meals']['lunch'];
    $version = $lunch->fresh()->updated_at->toIso8601String(); // what the phone read before the update
    $this->migration->up();

    $this->actingAs($made['user']);
    $slots = $this->getJson('/api/v1/nutrition/diary/2026-06-16')->assertOk()->json('slots');
    expect(array_map(fn ($s) => [$s['slot'], $s['meal_ids']], $slots))
        ->toBe(array_map(fn ($slot) => [$slot, [$made['meals'][$slot ?? 'none']->id]], ['breakfast', 'lunch', 'snack', 'dinner', null]));

    $this->patchJson("/api/v1/nutrition/meals/{$lunch->id}", ['slot' => 'vecera', 'updated_at' => $version])
        ->assertOk()->assertJsonPath('meal.slot', 'dinner');
});
