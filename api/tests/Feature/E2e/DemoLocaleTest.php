<?php

use App\Domain\Strength\Payloads\OverviewPayload;
use App\Domain\Training\Payloads\Context;
use App\Models\Activity;
use App\Models\Food;
use App\Models\HrZone;
use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use App\Models\LifeEvent;
use App\Models\MealPlanStaple;
use App\Models\PlanSession;
use App\Models\Race;
use App\Models\Recipe;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\UserExercise;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| The demo season (mp:demo-seed) is written in the account's language: an English account gets
| English words everywhere a person reads them, and exactly the numbers a Serbian one gets.
*/

uses(RefreshDatabase::class);

/** Real places keep their names in every language. */
const DEMO_PLACES = ['Bled', 'Osojnica'];

beforeEach(function () {
    $this->raw = sys_get_temp_dir().'/mp-demo-locale-'.bin2hex(random_bytes(6));
    config(['import.raw_root' => $this->raw]);
    $this->travelTo(CarbonImmutable::parse('2026-11-13 20:00:00', 'Europe/Belgrade'));
});

afterEach(function () {
    File::deleteDirectory($this->raw);
});

function demoLocaleSeed(string $locale): User
{
    $user = User::factory()->withTwoFactor()->create([
        'email' => "e2e-shots-{$locale}-".bin2hex(random_bytes(3)).'@example.com', 'locale' => $locale, 'timezone' => 'Europe/Belgrade',
    ]);
    $code = Artisan::call('mp:demo-seed', ['email' => $user->email, '--seed' => 7, '--days' => 70, '--today' => '2026-11-13']);
    expect($code)->toBe(0, Artisan::output());

    return $user;
}

/**
 * Every table with a user_id and its columns of the given Postgres types.
 *
 * @param  list<string>  $types
 * @return array<string, list<string>>
 */
function demoLocaleColumns(array $types): array
{
    $rows = DB::select("
        select c.table_name, c.column_name from information_schema.columns c
        where c.table_schema = 'public' and c.data_type = any(?::text[])
          and exists (select 1 from information_schema.columns u
                      where u.table_schema = 'public' and u.table_name = c.table_name and u.column_name = 'user_id')
        order by c.table_name, c.ordinal_position", ['{'.implode(',', array_map(fn ($t) => '"'.$t.'"', $types)).'}']);
    $out = [];
    foreach ($rows as $row) {
        $out[$row->table_name][] = $row->column_name;
    }

    return $out;
}

it('writes the same numbers for an English and a Serbian account', function () {
    User::factory()->create(); // the first test user is id 1, and the seed never fills id 1
    $sr = demoLocaleSeed('sr');
    $en = demoLocaleSeed('en');

    // every number, date, time and flag of every row the season wrote, in the order it was written;
    // row ids and the links between rows are the database's own and differ between the two accounts
    $columns = demoLocaleColumns(['smallint', 'integer', 'bigint', 'numeric', 'real', 'double precision', 'boolean',
        'date', 'time without time zone', 'timestamp without time zone', 'timestamp with time zone']);
    $rows = function (User $user, string $table, array $cols): array {
        $query = DB::table($table)->where('user_id', $user->getKey());
        // in the order written; a table without an id of its own, by its values
        foreach (in_array('id', DB::getSchemaBuilder()->getColumnListing($table), true) ? ['id'] : $cols as $order) {
            $query->orderBy($order);
        }

        return array_map(fn ($r) => (array) $r, $query->get(array_map(fn ($c) => DB::raw('"'.$c.'"'), $cols))->all());
    };
    $compared = [];
    foreach ($columns as $table => $cols) {
        $cols = array_values(array_filter($cols, fn ($c) => $c !== 'id' && ! str_ends_with($c, '_id')));
        if ($cols === []) {
            continue;
        }
        $a = $rows($sr, $table, $cols);
        expect($rows($en, $table, $cols))->toBe($a, "{$table} differs between the languages");
        $compared[$table] = count($a);
    }

    foreach (['activities', 'laps', 'best_efforts', 'activity_metrics', 'daily_loads', 'wellness_checkins', 'races', 'plan_sessions',
        'foods', 'food_portions', 'recipes', 'meals', 'meal_plan_entries', 'shopping_list_items', 'strength_sets', 'strength_maxes', 'life_events',
        'journal_entries', 'journal_followups'] as $table) {
        expect($compared[$table] ?? 0)->toBeGreaterThan(0, "{$table} was not compared");
    }
    // and the words did change
    expect(Activity::forUser($en)->pluck('name')->all())->not->toBe(Activity::forUser($sr)->pluck('name')->all());

    // the Strength page reads the same in both: every figure of every row, whatever the words
    $page = function (User $user): array {
        $overview = UserScope::actingAs($user, fn () => OverviewPayload::build(Context::for($user)));
        $figures = fn (array $row) => array_diff_key($row, array_flip(['user_exercise_id', 'aliases']));

        return [
            'muscles' => $overview['muscles'],
            'exercises' => array_map($figures, $overview['exercises']),
            'new_records' => array_map($figures, $overview['new_records']),
            'last_session' => array_intersect_key($overview['last_session'], array_flip(['local_date', 'time'])),
            'aliases' => array_column($overview['exercises'], 'aliases', 'name'),
        ];
    };
    [$a, $b] = [$page($sr), $page($en)];
    expect($b['exercises'])->toBe($a['exercises'])
        ->and(count($a['exercises']))->toBeGreaterThan(8)
        ->and($b['muscles'])->toBe($a['muscles'])
        ->and($b['new_records'])->toBe($a['new_records'])
        ->and($a['new_records'])->not->toBe([])
        ->and($b['last_session'])->toBe($a['last_session'])
        // the user's own words for an exercise are in their language
        ->and($a['aliases']['Back Squat'])->toBe(['čučanj', 'čučanj sa šipkom'])
        ->and($b['aliases']['Back Squat'])->toBe(['squat', 'barbell squat']);
});

it('writes an English account\'s season in English', function () {
    User::factory()->create();
    $user = demoLocaleSeed('en');

    UserScope::actingAs($user, function () {
        $names = Activity::query()->pluck('name')->unique();
        expect($names)->toContain('Long run', 'Gym', 'Shakeout', 'Demo 10K')
            ->and($names->first(fn ($n) => preg_match('/^Intervals \d+ × [\d.]+ k?m$/u', $n) === 1))->not->toBeNull()
            ->and($names->first(fn ($n) => preg_match('/^(Morning|Evening) run$/', $n) === 1))->not->toBeNull();

        expect(Race::query()->orderBy('local_date')->pluck('name')->all())->toBe(['Demo 10K', 'Demo 5K', 'Demo Half Marathon'])
            ->and(TrainingPlan::query()->value('title'))->toBe('Demo half marathon block')
            ->and(PlanSession::query()->pluck('title')->unique())->toContain('Rest.', 'Easy.', 'Strength.', 'Race: half marathon.')
            ->and(PlanSession::query()->pluck('title')->first(fn ($t) => preg_match('/^Intervals \d+ × [\d.]+ k?m, jog recovery\.$/u', (string) $t) === 1))->not->toBeNull()
            ->and(HrZone::query()->orderBy('min_bpm')->pluck('label')->all())->toBe(['Recovery', 'Aerobic', 'Tempo', 'Threshold', 'VO2max'])
            ->and(JournalEntry::query()->where('type', 'injury')->pluck('label')->sort()->values()->all())->toBe(['Left calf', 'Right Achilles'])
            ->and(JournalEntry::query()->where('type', 'illness')->pluck('label')->all())->toBe(['Cold'])
            ->and(JournalFollowup::query()->where('kind', 'closed')->orderBy('id')->pluck('note')->all())
            ->toBe(['Stretching and two easier days helped.', 'Gone after four days of rest.'])
            ->and(JournalFollowup::query()->where('kind', 'log')->whereNotNull('note')->orderBy('id')->value('note'))->toBe('Tightened, sore to the touch.')
            ->and(LifeEvent::query()->orderBy('local_date')->pluck('title')->all())->toBe(['Wedding (synthetic)', 'Work trip (synthetic)']);

        expect(Food::query()->whereNotNull('user_id')->pluck('name'))->toContain('Porridge oats', 'Wholemeal bread', 'Beef mince')
            ->and(Recipe::query()->pluck('name'))->toContain('Salmon with sweet potato', 'Lentil stew')
            ->and(MealPlanStaple::query()->orderBy('position')->pluck('sentence')->unique()->values()->all())
            ->toBe(['80 g porridge oats, 250 ml milk, 1 banana', '3 eggs, 2 slice wholemeal bread, 1 tomato']);

        expect(UserExercise::query()->where('key', 'Back_Squat')->first()->aliases)->toBe(['squat', 'barbell squat'])
            ->and(StrengthSession::query()->where('status', 'pending')->value('sentence'))->toBe("squat 3x5 92.5\nohp 3x5 45\npull-ups 3x8\nplank 3x60 s");
    });

    $this->actingAs($user);
    expect($this->getJson('/api/v1/nutrition/plan')->assertOk()->json('plan.title'))->toBe('This week');
});

it('leaves no Serbian word in an English account outside the names of real places', function () {
    User::factory()->create();
    $user = demoLocaleSeed('en');

    $found = [];
    foreach (demoLocaleColumns(['text', 'character varying', 'json', 'jsonb']) as $table => $cols) {
        foreach (DB::table($table)->where('user_id', $user->getKey())->get(array_map(fn ($c) => DB::raw('"'.$c.'"'), $cols)) as $row) {
            foreach ((array) $row as $column => $value) {
                $text = str_replace(DEMO_PLACES, '', (string) $value);
                if (preg_match('/[čćžšđ]/iu', $text) === 1) {
                    $found[] = "{$table}.{$column}: ".mb_substr((string) $value, 0, 120);
                }
            }
        }
    }

    expect($found)->toBe([]);
});

it('picks Serbian for any language but English, and refuses a line it has no English for', function () {
    $table = ['Lagano.' => 'Easy.', 'Tempo :km km' => 'Tempo :km km'];

    expect((new DemoText('sr', $table))('Lagano.'))->toBe('Lagano.')
        ->and((new DemoText('de', $table))('Lagano.'))->toBe('Lagano.')
        ->and((new DemoText(null, $table))('Lagano.'))->toBe('Lagano.')
        ->and((new DemoText('en', $table))('Lagano.'))->toBe('Easy.')
        ->and((new DemoText('en', $table))('Tempo :km km', [':km' => 6]))->toBe('Tempo 6 km')
        ->and(fn () => (new DemoText('en', $table))('Odmor.'))->toThrow(LogicException::class);
});
