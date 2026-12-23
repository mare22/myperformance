<?php

use App\Domain\Import\ImportException;
use App\Domain\Photos\PhotoStore;
use App\Models\Activity;
use App\Models\AiSetting;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\JournalEntry;
use App\Models\Meal;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
| Verification: guards that keep a future change from escaping the user scope or storing a
| secret in clear, and the shared-or-owned catalogue (foods, portions) over HTTP.
*/

uses(RefreshDatabase::class);

/** @return array<string, string> app-relative path => source, Models/Concerns and Models/Scopes left out */
function xuGuardSources(): array
{
    $root = realpath(__DIR__.'/../../app');
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($file->getExtension() !== 'php' || str_starts_with($path, 'Models/Concerns/') || str_starts_with($path, 'Models/Scopes/')) {
            continue;
        }
        $sources[$path] = (string) file_get_contents($file->getPathname());
    }
    ksort($sources);

    return $sources;
}

/** @return list<string> tables with a user_id column */
function xuGuardOwnedTables(): array
{
    return DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')->pluck('table_name')->all();
}

it('keeps the other scope escapes out of application code too', function () {
    // CrossUserIsolationTest bans withoutGlobalScope(s), getQuery(), unguard and Eloquent
    // upserts; these build a query without the scopes as well, and truncate() empties a table
    // for every user at once.
    $patterns = ['newQueryWithoutScopes(', 'newQueryWithoutScope(', 'newModelQuery(', '::truncate(', '->truncate('];
    $offenders = [];
    foreach (xuGuardSources() as $path => $source) {
        foreach ($patterns as $pattern) {
            if (str_contains($source, $pattern)) {
                $offenders[] = "{$path}: {$pattern}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('never names a user explicitly on a request path: controllers, requests and middleware use the signed-in user', function () {
    // forUser(), acrossUsers(), ownedBy(), visibleTo() and UserScope::actingAs() are the explicit
    // escapes for commands, jobs and the import. On a request the scope already holds the
    // signed-in user; a user id taken from a request there would read another user's rows.
    // getBaseQuery() hands back a relation's query before the scopes.
    $patterns = ['forUser(', 'acrossUsers(', 'ownedBy(', 'visibleTo(', 'actingAs(', 'getBaseQuery('];
    $offenders = [];
    foreach (xuGuardSources() as $path => $source) {
        foreach ($patterns as $pattern) {
            if (str_contains($source, $pattern) && (str_starts_with($path, 'Http/') || $pattern === 'getBaseQuery(')) {
                $offenders[] = "{$path}: {$pattern}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('makes new rows on a request path only through create() or a relation, never a bulk insert', function () {
    // insert() and friends skip $guarded and the creating hook that fills user_id from the
    // signed-in user, so a client-shaped insert could plant a row in another user's account.
    $patterns = ['->insert(', '::insert(', 'insertGetId(', 'insertOrIgnore(', 'insertUsing(', 'insertOrIgnoreUsing('];
    $offenders = [];
    foreach (xuGuardSources() as $path => $source) {
        foreach ($patterns as $pattern) {
            if (str_starts_with($path, 'Http/') && str_contains($source, $pattern)) {
                $offenders[] = "{$path}: {$pattern}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps every write through an owned model\'s query inside the user\'s rows, and its owner fixed', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $aMeal = Meal::factory()->for($a)->create();
    $bMeal = Meal::factory()->for($b)->create();
    $bActivity = Activity::factory()->for($b)->create();
    $bEntry = JournalEntry::factory()->for($b)->create();
    $refused = function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'accepted';
    };
    $this->actingAs($b);

    // B cannot hand a row of their own to A (the database refuses any change of user_id)
    expect($refused(fn () => Activity::query()->whereKey($bActivity->id)->update(['user_id' => $a->id])))->toBe('23503')
        ->and($refused(fn () => Meal::query()->whereKey($bMeal->id)->update(['user_id' => $a->id])))->toBe('23503')
        ->and($refused(fn () => JournalEntry::query()->whereKey($bEntry->id)->update(['user_id' => $a->id])))->toBe('23503')
        ->and($refused(fn () => $bEntry->forceFill(['user_id' => $a->id])->save()))->toBe('23503');

    // forceDelete() through a query applies the scope (Laravel's own runs the bare query)
    expect(Meal::query()->forceDelete())->toBe(1)
        ->and(Meal::forUser($a)->pluck('id')->all())->toBe([$aMeal->id])
        ->and(Activity::query()->whereKey($bActivity->id)->forceDelete())->toBe(1)
        ->and(Activity::query()->forceDelete())->toBe(0);

    // the each-methods are scoped too, and the two unscoped writes are refused
    $aActivity = Activity::factory()->for($a)->create(['moving_time_s' => 100]);
    expect(Activity::query()->incrementEach(['moving_time_s' => 5]))->toBe(0)
        ->and(Activity::forUser($a)->value('moving_time_s'))->toBe(100)
        ->and(fn () => Meal::query()->updateOrInsert(['id' => $aMeal->id], ['raw' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => Meal::query()->updateFrom(['raw' => 'x']))->toThrow(LogicException::class)
        ->and(Activity::forUser($a)->whereKey($aActivity->id)->exists())->toBeTrue();
});

it('changes the shared food catalogue only inside editingShared(), from the console with nobody signed in, and never erases a user\'s portion', function () {
    $user = User::factory()->create();
    $shared = Food::factory()->shared()->create(['kcal' => 100]);
    $own = Food::factory()->for($user)->create(['kcal' => 100]);
    $ownPortion = FoodPortion::factory()->for($shared)->state(['user_id' => $user->id])->create();
    $foods = fn () => DB::table('foods')->orderBy('id')->get()->all();

    // a signed-in user: a query writes their own rows only; the model refuses a shared row, and
    // editingShared() refuses them
    $this->actingAs($user);
    $before = $foods();
    expect(Food::query()->whereKey($shared->id)->update(['kcal' => 1]))->toBe(0)
        ->and(Food::query()->whereKey($shared->id)->delete())->toBe(0)
        ->and(Food::query()->whereKey($shared->id)->forceDelete())->toBe(0)
        ->and(Food::query()->whereKey($shared->id)->increment('kcal'))->toBe(0)
        ->and(fn () => Food::query()->findOrFail($shared->id)->update(['kcal' => 1]))->toThrow(AuthorizationException::class)
        ->and(fn () => Food::query()->findOrFail($shared->id)->delete())->toThrow(AuthorizationException::class)
        ->and(fn () => Food::editingShared(fn () => Food::query()->whereKey($shared->id)->update(['kcal' => 1])))->toThrow(AuthorizationException::class)
        ->and($foods())->toEqual($before)
        ->and(Food::query()->update(['kcal' => 120]))->toBe(1) // their own food
        ->and($own->fresh()->kcal)->toBe(120.0)
        ->and($shared->fresh()->kcal)->toBe(100.0);

    // maintenance from the console, nobody in context, on purpose: changes it, but cannot delete
    // a food a user's portion is on
    freshGuards();
    expect(Food::editingShared(fn () => Food::query()->findOrFail($shared->id)->update(['kcal' => 110])))->toBeTrue()
        ->and($shared->fresh()->kcal)->toBe(110.0)
        ->and(fn () => Food::editingShared(fn () => DB::transaction(fn () => Food::query()->findOrFail($shared->id)->delete())))
        ->toThrow(QueryException::class)
        ->and(FoodPortion::acrossUsers()->whereKey($ownPortion->id)->exists())->toBeTrue()
        ->and(Food::isEditingShared())->toBeFalse();
    // outside editingShared() the console cannot touch it either
    expect(fn () => Food::query()->findOrFail($shared->id)->update(['kcal' => 1]))->toThrow(AuthorizationException::class);
});

it('keeps only the last four characters of the AI secret as its hint', function () {
    $setting = AiSetting::factory()->withApiKey()->create();
    $secret = (string) $setting->secret;

    expect($setting->secret_hint)->toBe(substr($secret, -4))
        ->and(DB::table('ai_settings')->where('id', $setting->id)->value('secret_hint'))->toBe(substr($secret, -4));

    // the hint is never written on its own, and the database refuses a longer one
    $setting->fill(['secret_hint' => 'abcdefgh'])->save();
    expect($setting->fresh()->secret_hint)->toBe(substr($secret, -4));
    try {
        DB::transaction(fn () => DB::table('ai_settings')->where('id', $setting->id)->update(['secret_hint' => substr($secret, -8)]));
        $state = 'accepted';
    } catch (QueryException $e) {
        $state = (string) $e->getCode();
    }
    expect($state)->toBe('23514');

    $setting->forceFill(['secret' => 'new-synthetic-secret-1234567890wxyz'])->save();
    expect($setting->fresh()->secret_hint)->toBe('wxyz');
    $setting->forceFill(['secret' => null])->save();
    expect($setting->fresh()->secret_hint)->toBeNull();
});

it('keeps a photo path inside its owner\'s folder, in the code and in the database, and per user', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $same = 'food/2026-03-01-abcdef12.jpg';

    expect(PhotoStore::absolute($a, $same))->toBe(PhotoStore::root()."/{$a->id}/{$same}");
    $escapes = ["../{$b->id}/{$same}", "food/../../{$b->id}/{$same}", "/{$same}", 'food/', 'food/.hidden.jpg',
        'food/x/../y.jpg', 'food/a..jpg', 'other/x.jpg', "food/x.jpg\n", 'food\\x.jpg'];
    foreach ($escapes as $path) {
        expect(fn () => PhotoStore::absolute($a, $path))->toThrow(ImportException::class);

        try {
            DB::transaction(fn () => Photo::factory()->for($a)->create(['path' => $path]));
            $state = 'accepted';
        } catch (QueryException $e) {
            $state = (string) $e->getCode();
        }
        expect($state)->toBe('23514', "photos.path took {$path}");
    }

    // the same name in two users' folders is two rows, and one user cannot hold it twice
    Photo::factory()->for($a)->create(['path' => $same]);
    Photo::factory()->for($b)->create(['path' => $same]);
    try {
        DB::transaction(fn () => Photo::factory()->for($a)->create(['path' => $same]));
        $state = 'accepted';
    } catch (QueryException $e) {
        $state = (string) $e->getCode();
    }
    expect($state)->toBe('23505')
        ->and(DB::table('photos')->where('path', $same)->count())->toBe(2);
});

it('reads and writes user-owned tables past Eloquent only in reviewed files that name user_id', function () {
    // DB::table() and raw SQL skip the user scope. Each file below was reviewed: every query on
    // a user-owned table there names user_id, with ids the server selected for that user. A new
    // file that needs this gets the same review, then goes on the list.
    $reviewed = [
        'Console/Commands/QueueDailyLoadsCommand.php', // which users have activities (maintenance)
        'Domain/Training/Derive/ActivityDeriver.php',  // derive writes, explicit user_id
        'Domain/Training/Derive/DailyLoads.php',       // per-user rebuild, explicit user_id
        'Domain/Nutrition/Catalogue/CatalogueWriter.php', // shared catalogue rows only (user_id null); reads users' links only to keep a used row
        'Domain/Ai/RunTokens.php',                     // the MCP token lookup by its hash (authentication: no user is known yet); all after it runs as the token's user_id
        'Domain/Push/Subscriptions.php',               // an endpoint leaves any OTHER account that had it (where user_id <> the subscriber); nothing else read or written
        'Console/Commands/PushMorningCommand.php',     // which users have a device; prunes devices dead for a month (maintenance)
    ];
    $owned = xuGuardOwnedTables();
    $found = [];
    foreach (xuGuardSources() as $path => $source) {
        preg_match_all("/DB::table\\(\\s*'([a-z_]+)/", $source, $tables);
        preg_match_all('/DB::(?:select|selectOne|scalar|statement|unprepared|update|delete|insert|cursor)\\(\\s*([\'"]).*?\\1/s', $source, $raw);
        $hits = array_intersect($tables[1], $owned);
        foreach ($raw[0] as $sql) {
            foreach ($owned as $table) {
                if (preg_match('/\\b'.preg_quote($table, '/').'\\b/', $sql)) {
                    $hits[] = $table;
                }
            }
        }
        if ($hits !== []) {
            $found[$path] = true;
            expect(in_array($path, $reviewed, true))->toBeTrue("{$path} queries ".implode(', ', array_unique($hits)).' past the user scope; review it and add it to the list');
            expect($source)->toContain('user_id');
        }
    }

    // the list holds no stale entry
    expect(array_keys($found))->toEqualCanonicalizing($reviewed);
});

it('stores no secret-looking column in clear unless its reason is written down here', function () {
    // Every text column whose name looks like a credential. "encrypted" is checked against the
    // model's casts; a new column of this kind fails until it is encrypted or explained.
    $expected = [
        'ai_settings.secret' => 'encrypted',
        'ai_settings.secret_hint' => 'the last 4 characters at most, set from the secret (ai_settings_secret_hint_check)',
        'password_reset_tokens.token' => 'hashed by the password broker (reset by email is off)',
        'personal_access_tokens.token' => 'SHA-256 of the token (Sanctum)',
        'personal_access_tokens.tokenable_type' => 'a class name, not a secret',
        'push_subscriptions.auth_token' => 'encrypted',
        'push_subscriptions.public_key' => 'encrypted',
        'source_connections.access_token' => 'encrypted',
        'source_connections.credential' => 'encrypted',
        // the view over source_connections (the same encrypted values)
        'strava_accounts.access_token' => 'the view strava_accounts over source_connections.access_token',
        'strava_accounts.refresh_token' => 'the view strava_accounts over source_connections.credential',
        'users.password' => 'hashed',
        'users.remember_token' => 'random; only works inside the APP_KEY-encrypted __Host- cookie',
        'users.two_factor_recovery_codes' => 'encrypted by Fortify (CrossUserIsolationTest reads the raw value)',
        'users.two_factor_secret' => 'encrypted by Fortify (CrossUserIsolationTest reads the raw value)',
    ];

    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->whereIn('data_type', ['text', 'character varying', 'json', 'jsonb', 'bytea'])
        ->whereRaw("column_name ~* '(token|secret|password|recovery|credential|api_?key|private_?key|public_?key)'")
        ->orderBy('table_name')->orderBy('column_name')
        ->get(['table_name', 'column_name'])
        ->map(fn (object $c) => "{$c->table_name}.{$c->column_name}")->all();

    expect($columns)->toEqualCanonicalizing(array_keys($expected));

    $models = [];
    foreach (glob(__DIR__.'/../../app/Models/*.php') as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (is_subclass_of($class, Model::class)) {
            $models[(new $class)->getTable()] = new $class;
        }
    }
    foreach ($expected as $column => $how) {
        [$table, $name] = explode('.', $column);
        if ($how === 'encrypted' || $how === 'hashed') {
            expect($models)->toHaveKey($table);
            expect(str_starts_with((string) ($models[$table]->getCasts()[$name] ?? ''), $how))->toBeTrue("{$column} is not cast {$how}")
                ->and($models[$table]->getHidden())->toContain($name);
        }
    }
});

it('binds another user\'s private food or portion for nobody, and the shared catalogue for everyone', function () {
    $a = User::factory()->withTwoFactor()->create();
    $b = User::factory()->withTwoFactor()->create();
    $private = Food::factory()->for($a)->create();
    $privatePortion = FoodPortion::factory()->for($private)->state(['user_id' => $a->id])->create();
    $shared = Food::factory()->shared()->create();
    $ownPortionOnShared = FoodPortion::factory()->for($shared)->state(['user_id' => $a->id])->create();
    $sharedPortion = FoodPortion::factory()->for($shared)->create();
    $rows = fn () => [
        DB::table('foods')->orderBy('id')->get()->all(),
        DB::table('food_portions')->orderBy('id')->get()->all(),
    ];
    $before = $rows();

    Route::model('xufood', Food::class);
    Route::model('xuportion', FoodPortion::class);
    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('api/v1/xu-food/{xufood}', fn (Food $xufood) => ['id' => $xufood->id])->name('xu.food');
        Route::delete('api/v1/xu-food/{xufood}', function (Food $xufood) {
            Gate::authorize('delete', $xufood);
            $xufood->delete();

            return response()->noContent();
        })->name('xu.food.delete');
        Route::get('api/v1/xu-portion/{xuportion}', fn (FoodPortion $xuportion) => ['id' => $xuportion->id])->name('xu.portion');
        Route::get('api/v1/xu-foods', fn () => [
            'foods' => Food::query()->orderBy('id')->pluck('id'),
            'portions' => FoodPortion::query()->orderBy('id')->pluck('id'),
        ])->name('xu.foods');
    });

    $token = $b->createToken('xu')->plainTextToken;
    $this->withToken($token)->getJson("/api/v1/xu-food/{$private->id}")->assertNotFound();
    $this->withToken($token)->deleteJson("/api/v1/xu-food/{$private->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/xu-portion/{$privatePortion->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/xu-portion/{$ownPortionOnShared->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/xu-food/{$shared->id}")->assertOk()->assertExactJson(['id' => $shared->id]);
    $this->withToken($token)->getJson("/api/v1/xu-portion/{$sharedPortion->id}")->assertOk();
    // a user may read the shared catalogue but not delete from it
    $this->withToken($token)->deleteJson("/api/v1/xu-food/{$shared->id}")->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/xu-foods')->assertOk()
        ->assertExactJson(['foods' => [$shared->id], 'portions' => [$sharedPortion->id]]);

    expect($rows())->toEqual($before);

    // the owner does see their own rows (the probe is not just broken)
    freshGuards();
    $ownerToken = $a->createToken('xu')->plainTextToken;
    $this->withToken($ownerToken)->getJson("/api/v1/xu-portion/{$ownPortionOnShared->id}")->assertOk();
    $this->withToken($ownerToken)->getJson('/api/v1/xu-foods')->assertOk()->assertExactJson([
        'foods' => [$private->id, $shared->id],
        'portions' => [$privatePortion->id, $ownPortionOnShared->id, $sharedPortion->id],
    ]);
});
