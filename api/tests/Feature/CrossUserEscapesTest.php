<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportRunner;
use App\Domain\Training\Derive\DeriveQueue;
use App\Domain\Training\Derive\Deriver;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\Photo;
use App\Models\Scopes\UserScope;
use App\Models\User;
use App\Models\UserExercise;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/*
| Verification: the ways a second synthetic user could reach the first one's rows that the other
| cross-user tests do not walk - aggregates and eager loads hung off the shared catalogue, route
| bindings by another key, among trashed rows and as nested children, a real
| sign-in (password, TOTP, SPA session cookie), a session and a token of two users in one request,
| the import and the derive run while somebody else is signed in, validation rules, and the
| query-builder escapes the other static guards do not list.
*/

uses(RefreshDatabase::class);

const R3_SPA = ['Referer' => 'https://app.example.test/'];

/** @return list<string> every table with a user_id column */
function r3OwnedTables(): array
{
    return DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')
        ->orderBy('table_name')->pluck('table_name')->all();
}

/** Every row a user owns in every table with a user_id, read past the scopes. */
function r3Rows(User $user): array
{
    $rows = [];
    foreach (r3OwnedTables() as $table) {
        $rows[$table] = DB::table($table)->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (object $r) => (array) $r)->all();
    }

    return $rows;
}

/** @return array<string, string> app-relative path => source (the scope's own files left out) */
function r3Sources(): array
{
    $root = realpath(__DIR__.'/../../app');
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($file->getExtension() !== 'php' || str_starts_with($path, 'Models/Concerns/') || str_starts_with($path, 'Models/Scopes/')
            || str_starts_with($path, 'Models/Builders/')) {
            continue;
        }
        $sources[$path] = (string) file_get_contents($file->getPathname());
    }
    ksort($sources);

    return $sources;
}

/** Sign a user in as the SPA does: password, then the TOTP code; returns the session cookie value. */
function r3SignIn(User $user): string
{
    test()->withHeaders(R3_SPA);
    login($user)->assertOk()->assertJson(['two_factor' => true]);
    $response = challenge(totp())->assertNoContent();
    $cookie = $response->getCookie(config('session.cookie'));
    expect($cookie)->not->toBeNull();

    return (string) $cookie->getValue();
}

it('keeps another user\'s rows out of counts, existence checks and eager loads hung off the shared catalogue', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $food = Food::factory()->shared()->create();
    $exercise = Exercise::factory()->create();
    // A's own rows hanging off the shared rows: a portion and a photo on the shared food, an
    // exercise-book entry on the catalogue exercise
    $portion = FoodPortion::factory()->for($food)->state(['user_id' => $a->id])->create(['grams' => 123]);
    Photo::factory()->for($a)->create(['photoable_type' => $food->getMorphClass(), 'photoable_id' => $food->id]);
    UserExercise::factory()->for($a)->create(['exercise_id' => $exercise->id]);

    foreach ([$b, null] as $who) {
        freshGuards();
        if ($who !== null) {
            $this->actingAs($who);
        }
        $f = Food::query()->withCount(['portions', 'photos'])->withExists('photos')->withSum('portions', 'grams')
            ->with(['portions', 'photos'])->findOrFail($food->id);
        $e = Exercise::query()->withCount('userExercises')->with('userExercises')->findOrFail($exercise->id);

        expect($f->portions_count)->toBe(0)
            ->and($f->photos_count)->toBe(0)
            ->and($f->photos_exists)->toBeFalse()
            ->and($f->portions_sum_grams)->toBeNull()
            ->and($f->portions)->toBeEmpty()
            ->and($f->photos)->toBeEmpty()
            ->and($f->portions()->count())->toBe(0)
            ->and(Food::query()->has('portions')->count())->toBe(0)
            ->and(Food::query()->whereHas('photos')->count())->toBe(0)
            ->and(Food::query()->whereRelation('portions', 'grams', 123)->count())->toBe(0)
            ->and(Food::query()->doesntHave('photos')->count())->toBe(1)
            ->and($e->user_exercises_count)->toBe(0)
            ->and($e->userExercises)->toBeEmpty()
            ->and(Exercise::query()->whereHas('userExercises')->count())->toBe(0)
            ->and(FoodPortion::query()->find($portion->id))->toBeNull();
    }

    // the owner sees them (the probe is not just broken)
    freshGuards();
    $this->actingAs($a);
    $f = Food::query()->withCount(['portions', 'photos'])->findOrFail($food->id);
    expect($f->portions_count)->toBe(1)
        ->and($f->photos_count)->toBe(1)
        ->and(Exercise::query()->withCount('userExercises')->findOrFail($exercise->id)->user_exercises_count)->toBe(1);
});

it('binds only own rows by another route key, among trashed rows, and as a scoped child', function () {
    $a = User::factory()->withTwoFactor()->create();
    $b = User::factory()->withTwoFactor()->create();
    $aRun = Activity::factory()->for($a)->create();
    $aGone = Activity::factory()->for($a)->create();
    $aGone->delete();
    $aMeal = Meal::factory()->for($a)->create();
    $aItem = MealItem::factory()->for($aMeal)->create();
    $bMeal = Meal::factory()->for($b)->create();
    $before = r3Rows($a);

    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('api/v1/r3-strava/{activity:strava_id}', fn (Activity $activity) => ['id' => $activity->id])->name('r3.strava');
        Route::get('api/v1/r3-any/{activity}', fn (Activity $activity) => ['id' => $activity->id])->withTrashed()->name('r3.any');
        Route::get('api/v1/r3-meal/{meal}/items/{item}', fn (Meal $meal, MealItem $item) => ['id' => $item->id])
            ->scopeBindings()->name('r3.item');
        Route::patch('api/v1/r3-item/{item}', function (Request $request, MealItem $item) {
            Gate::authorize('update', $item);
            $item->update($request->only('name'));

            return ['id' => $item->id];
        })->name('r3.item.update');
    });

    $token = $b->createToken('r3')->plainTextToken;
    $this->withToken($token)->getJson("/api/v1/r3-strava/{$aRun->strava_id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/r3-any/{$aGone->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/r3-any/{$aRun->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/r3-meal/{$bMeal->id}/items/{$aItem->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/r3-meal/{$aMeal->id}/items/{$aItem->id}")->assertNotFound();
    $this->withToken($token)->patchJson("/api/v1/r3-item/{$aItem->id}", ['name' => 'r3 overwrite'])->assertNotFound();

    expect(r3Rows($a))->toBe($before);

    freshGuards();
    $ownerToken = $a->createToken('r3')->plainTextToken;
    $this->withToken($ownerToken)->getJson("/api/v1/r3-strava/{$aRun->strava_id}")->assertOk()->assertExactJson(['id' => $aRun->id]);
    $this->withToken($ownerToken)->getJson("/api/v1/r3-any/{$aGone->id}")->assertOk();
    $this->withToken($ownerToken)->getJson("/api/v1/r3-meal/{$aMeal->id}/items/{$aItem->id}")->assertOk();
});

it('shows a second user who really signs in (password, TOTP, SPA session cookie) nothing of the first', function () {
    $a = User::factory()->withTwoFactor()->create();
    $b = User::factory()->withTwoFactor()->create();
    $aRun = Activity::factory()->for($a)->create();
    $aMeal = Meal::factory()->for($a)->create();
    $bRun = Activity::factory()->for($b)->create();
    $before = r3Rows($a);

    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('api/v1/r3-run/{activity}', fn (Activity $activity) => ['id' => $activity->id])->name('r3.run');
        Route::delete('api/v1/r3-meal/{meal}', function (Meal $meal) {
            Gate::authorize('delete', $meal);
            $meal->delete();

            return response()->noContent();
        })->name('r3.meal.delete');
        Route::get('api/v1/r3-mine', fn (Request $request) => [
            'user' => $request->user()->id,
            'runs' => Activity::query()->pluck('id'),
            'meals' => Meal::query()->pluck('id'),
        ])->name('r3.mine');
    });

    $session = r3SignIn($b);

    // a new request as the browser makes it: no guard left over, only the session cookie
    freshGuards();
    $this->withCredentials()->withCookie(config('session.cookie'), $session)->withHeaders(R3_SPA);
    $this->getJson('/api/v1/r3-mine')->assertOk()
        ->assertExactJson(['user' => $b->id, 'runs' => [$bRun->id], 'meals' => []]);
    freshGuards();
    $this->getJson("/api/v1/r3-run/{$aRun->id}")->assertNotFound();
    freshGuards();
    $this->deleteJson("/api/v1/r3-meal/{$aMeal->id}")->assertNotFound();
    // asking for the other user by id in the query string changes nothing
    freshGuards();
    $this->getJson("/api/v1/r3-mine?user_id={$a->id}&user={$a->id}")->assertOk()
        ->assertJsonPath('user', $b->id)->assertJsonPath('runs', [$bRun->id]);

    expect(r3Rows($a))->toBe($before);

    // the session holds who is signed in, never the password hash or the TOTP secret
    $store = app('session')->driver();
    $stored = serialize($store->all());
    expect($store->get(auth()->guard('web')->getName()))->toBe($b->id);
    expect($stored)->not->toContain($b->getAuthPassword())
        ->and($stored)->not->toContain(UserFactory::TOTP_SECRET);
});

it('keeps one user per request when a session of one user and a bearer token of another arrive together', function () {
    $a = User::factory()->withTwoFactor()->create();
    $b = User::factory()->withTwoFactor()->create();
    $aRun = Activity::factory()->for($a)->create();
    $bRun = Activity::factory()->for($b)->create();

    Route::middleware(['api', 'auth:sanctum'])->get('api/v1/r3-who', fn (Request $request) => [
        'user' => $request->user()->id,
        'scope' => UserScope::userId(),
        'runs' => Activity::query()->pluck('id'),
        'can_view_a' => Gate::allows('view', Activity::acrossUsers()->findOrFail($aRun->id)),
    ])->name('r3.who');

    $session = r3SignIn($b);
    $aToken = $a->createToken('r3')->plainTextToken;

    // from the SPA (stateful): the session wins, and scope, request user and policy agree on B
    freshGuards();
    $this->withCredentials()->withCookie(config('session.cookie'), $session)->withHeaders(R3_SPA)->withToken($aToken);
    $this->getJson('/api/v1/r3-who')->assertOk()
        ->assertExactJson(['user' => $b->id, 'scope' => $b->id, 'runs' => [$bRun->id], 'can_view_a' => false]);

    // not from the SPA: no session is started, the token is the only identity, all of it A's.
    // (A new PHP request starts with an empty session store; the test app keeps the last one.)
    freshGuards();
    app('session.store')->flush();
    $this->withHeaders(['Referer' => '']);
    $this->getJson('/api/v1/r3-who')->assertOk()
        ->assertExactJson(['user' => $a->id, 'scope' => $a->id, 'runs' => [$aRun->id], 'can_view_a' => true]);
});

it('imports and derives for the named user even while another user is signed in', function () {
    $tmp = sys_get_temp_dir().'/mp-r3-'.bin2hex(random_bytes(6));
    config([
        'import.raw_root' => $tmp.'/raw',
        'import.uploads_root' => $tmp.'/uploads',
    ]);
    try {
        $a = User::factory()->create(['timezone' => 'Europe/Belgrade']);
        $b = User::factory()->withTwoFactor()->create(['timezone' => 'Europe/Belgrade']);
        $bRun = Activity::factory()->for($b)->create();
        $bBefore = r3Rows($b);

        // B is signed in (a request): A's import and derive must not care
        $this->actingAs($b);
        expect(UserScope::userId())->toBe($b->id);

        $import = app(ImportRunner::class);
        $snapshot = "{$tmp}/TrainingFixture";
        File::copyDirectory(__DIR__.'/Import/TrainingFixture', $snapshot);
        foreach (glob($snapshot.'/raw/streams/*.json') ?: [] as $json) {
            file_put_contents($json.'.gz', gzencode((string) file_get_contents($json)));
            unlink($json);
        }
        $result = $import->run($a, new ImportContext($snapshot, $tmp.'/raw'), $import->resolve(['training']));
        foreach ($result['reports'] as $report) {
            expect($report->error())->toBeNull($report->importer);
        }
        expect(Artisan::call('mp:derive', ['user' => (string) $a->id, '--all' => true]))->toBe(0);
        // and the queued derive, which runs inline here, inside B's request
        $queued = DeriveQueue::dispatch($a, app(Deriver::class)->select($a, Deriver::ALL));
        expect($queued['jobs'])->toBeGreaterThan(0);

        // every row the import and the derive made is A's; B's rows are as they were
        expect(r3Rows($b))->toBe($bBefore)
            ->and(Activity::forUser($a)->count())->toBeGreaterThan(0)
            ->and(ActivityMetric::forUser($a)->count())->toBeGreaterThan(0)
            ->and(Food::shared()->count())->toBe(0)
            ->and(UserScope::userId())->toBe($b->id)
            ->and(Activity::query()->pluck('id')->all())->toBe([$bRun->id]);
        foreach (r3OwnedTables() as $table) {
            expect(DB::table($table)->whereNotIn('user_id', [$a->id, $b->id])->count())->toBe(0, $table);
        }
        // nothing landed in B's stores either
        expect(is_dir($tmp.'/raw/'.$b->id))->toBeFalse()
            ->and(is_dir($tmp.'/uploads/'.$b->id))->toBeFalse();
    } finally {
        File::deleteDirectory($tmp);
    }
});

it('answers "exists" for another user\'s row through a plain exists rule, so app code never uses one on a user\'s table', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $aMeal = Meal::factory()->for($a)->create();
    $this->actingAs($b);

    // why the guard below exists: the rule runs on the query builder, past the scope, and
    // would confirm (or link) another user's id
    expect(Validator::make(['meal_id' => $aMeal->id], ['meal_id' => 'exists:meals,id'])->passes())->toBeTrue()
        ->and(Validator::make(['meal_id' => $aMeal->id], ['meal_id' => Rule::exists(Meal::class, 'id')])->passes())->toBeTrue()
        ->and(Validator::make(['meal_id' => $aMeal->id], ['meal_id' => Rule::exists('meals', 'id')->where('user_id', $b->id)])->passes())->toBeFalse();

    $owned = r3OwnedTables();
    $ownedModels = [];
    foreach (glob(__DIR__.'/../../app/Models/*.php') as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (is_subclass_of($class, Model::class) && in_array((new $class)->getTable(), $owned, true)) {
            $ownedModels[] = class_basename($class);
        }
    }
    $offenders = [];
    foreach (r3Sources() as $path => $source) {
        // string rules: 'exists:meals,id', 'unique:meals,...'
        if (preg_match_all('/[\'"|](?:exists|unique):([a-z_]+)/', $source, $m)) {
            foreach (array_intersect($m[1], $owned) as $table) {
                $offenders[] = "{$path}: string rule on {$table}";
            }
        }
        // Rule::exists / Rule::unique on an owned table or model, without a user_id condition
        if (preg_match_all('/Rule::(?:exists|unique)\(\s*([^,)]+)[^;]*;/s', $source, $m, PREG_SET_ORDER)) {
            foreach ($m as [$statement, $target]) {
                $target = trim($target, " '\"");
                $target = str_ends_with($target, '::class') ? substr($target, 0, -7) : $target;
                if ((in_array($target, $owned, true) || in_array($target, $ownedModels, true))
                    && ! str_contains($statement, 'user_id')) {
                    $offenders[] = "{$path}: Rule on {$target} without user_id";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps the remaining query-builder escapes out of app code', function () {
    // Each of these reaches a table without the model's scopes: a model hydrated from raw SQL, a
    // builder from another connection handle, raw SQL whose text is not a literal the reviewed
    // list in CrossUserGuardsTest can read, or a model pointed at another table.
    $patterns = [
        'fromQuery(' => 'models from raw SQL skip the scopes',
        '::hydrate(' => 'models from raw rows skip the scopes',
        '->hydrate(' => 'models from raw rows skip the scopes',
        'DB::connection(' => 'a second connection handle escapes the DB::table review',
        'DB::query(' => 'a bare query builder escapes the DB::table review',
        "app('db')" => 'the database manager escapes the DB::table review',
        'DatabaseManager' => 'the database manager escapes the DB::table review',
        'ConnectionInterface' => 'an injected connection escapes the DB::table review',
        'ConnectionResolverInterface' => 'an injected connection escapes the DB::table review',
        'getPdo(' => 'PDO skips everything',
        '->getConnection()->' => 'the model\'s connection skips its scopes',
        '->fromRaw(' => 'a raw FROM swaps the scoped table',
        '->fromSub(' => 'a sub-select FROM swaps the scoped table',
        '->setTable(' => 'a model pointed at another table',
    ];
    $offenders = [];
    foreach (r3Sources() as $path => $source) {
        foreach ($patterns as $pattern => $why) {
            if (str_contains($source, $pattern)) {
                $offenders[] = "{$path}: {$pattern} ({$why})";
            }
        }
        // raw SQL must be a literal the review can read: not a variable, heredoc or concatenation
        if (preg_match_all('/DB::(?:select|selectOne|scalar|statement|unprepared|update|delete|insert|cursor|affectingStatement)\(\s*(?![\'"])/', $source, $m)) {
            $offenders[] = "{$path}: raw SQL that is not a plain literal";
        }
    }

    expect($offenders)->toBe([]);
});

it('holds a bearer token to the same gate as a session: a temporary password to replace', function () {
    Route::middleware(['api', 'auth:sanctum'])->get('api/v1/r3-runs', fn () => ['runs' => Activity::query()->pluck('id')])
        ->name('r3.runs');
    $temporary = User::factory()->create(['temporary_password_expires_at' => now()->addDay()]);
    Activity::factory()->for($temporary)->create();

    $this->withToken($temporary->createToken('r3')->plainTextToken)->getJson('/api/v1/r3-runs')
        ->assertStatus(403)->assertJsonPath('code', 'password_change_required')->assertJsonMissingPath('runs');
});

it('never counts a browser restored from the remember-me cookie as a password confirmation', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->withHeaders(R3_SPA);
    login($user, remember: true)->assertOk()->assertJson(['two_factor' => true]);
    $recaller = challenge(totp())->assertNoContent()->getCookie('__Host-mp_remember_web');
    expect($recaller)->not->toBeNull();

    // with the password confirmed, a route behind Fortify's password.confirm answers
    $this->postJson('/api/v1/user/confirm-password', ['password' => UserFactory::PASSWORD])->assertCreated();
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertOk();

    // days later: a new browser session, only the remember-me cookie survives
    app('session')->driver()->flush();
    freshGuards();
    $this->withCredentials()->withCookie('__Host-mp_remember_web', $recaller->getValue());
    $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.id', $user->id);
    freshGuards();
    $this->getJson('/api/v1/user/two-factor-recovery-codes')->assertStatus(423);
});
