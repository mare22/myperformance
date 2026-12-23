<?php

use App\Models\Activity;
use App\Models\AiSetting;
use App\Models\Concerns\BelongsToUser;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Meal;
use App\Models\MealItem;
use App\Models\Photo;
use App\Models\PushSubscription;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\Scopes\UserScope;
use App\Models\ShoppingListItem;
use App\Models\SourceConnection;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
| Verification: a second synthetic user tries to read and write every user-owned model of the
| first one - through Eloquent (the global scope), the policies, the HTTP stack (session and
| bearer token, route-model binding) and straight at the database (same-user foreign keys).
| A's row must come out unseen and unchanged every time.
*/

uses(RefreshDatabase::class);

/** @return list<class-string<Model>> */
function xuOwnedModels(): array
{
    $classes = [];
    foreach (glob(__DIR__.'/../../app/Models/*.php') as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (in_array(BelongsToUser::class, class_uses_recursive($class), true)) {
            $classes[] = $class;
        }
    }
    sort($classes);

    return $classes;
}

/** @return array<string, class-string<Model>> table => model */
function xuTableModels(): array
{
    $map = [];
    foreach (glob(__DIR__.'/../../app/Models/*.php') as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (is_subclass_of($class, Model::class)) {
            $map[(new $class)->getTable()] = $class;
        }
    }

    return $map;
}

/** The row exactly as stored, read past every scope. */
function xuRaw(Model $row): array
{
    return (array) DB::table($row->getTable())->where($row->getKeyName(), $row->getKey())->first();
}

/** Run a write that the database must refuse; return its SQLSTATE. */
function xuRefusedState(Closure $write): string
{
    try {
        DB::transaction($write);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'accepted';
}

dataset('xu owned models', fn () => xuOwnedModels());

it('lets a second user neither read nor write any row of the first through Eloquent', function (string $class) {
    $row = $class::factory()->create();
    $a = User::query()->findOrFail($row->user_id);
    $b = User::factory()->create();
    $before = xuRaw($row);
    $id = $row->getKey();
    $pk = $row->getKeyName();

    $this->actingAs($b);

    // reads, including the ways a scope is classically escaped by accident
    expect($class::query()->find($id))->toBeNull()
        ->and($class::query()->count())->toBe(0)
        ->and($class::query()->where($pk, -1)->orWhere('user_id', $a->id)->count())->toBe(0)
        ->and($class::query()->orWhereRaw('true')->count())->toBe(0)
        ->and($class::query()->toBase()->count())->toBe(0)
        ->and(iterator_to_array($class::query()->cursor()))->toBe([])
        ->and($class::query()->lazy()->count())->toBe(0)
        ->and($class::query()->pluck($pk)->all())->toBe([])
        ->and($class::query()->whereKey($id)->value($pk))->toBeNull()
        ->and(fn () => $class::query()->findOrFail($id))->toThrow(ModelNotFoundException::class);

    if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
        expect($class::withTrashed()->find($id))->toBeNull()
            ->and($class::onlyTrashed()->count())->toBe(0);
    }

    // relations hanging off the other user's account see nothing either
    foreach ((new ReflectionClass(User::class))->getMethods() as $method) {
        if ($method->getNumberOfParameters() === 0 && $method->class === User::class
            && ($type = $method->getReturnType()) instanceof ReflectionNamedType
            && is_subclass_of($type->getName(), Relation::class)) {
            $related = $a->{$method->getName()}()->getRelated();
            if ($related instanceof $class) {
                expect($a->{$method->getName()}()->count())->toBe(0, "User::{$method->getName()}");
            }
        }
    }

    // writes
    expect($class::query()->whereKey($id)->update([$pk => DB::raw($pk)]))->toBe(0)
        ->and($class::destroy($id))->toBe(0)
        ->and($class::query()->whereKey($id)->delete())->toBe(0)
        ->and($class::query()->where('user_id', $a->id)->delete())->toBe(0);

    // and the policy says no
    expect(Gate::forUser($b)->allows('view', $row))->toBeFalse()
        ->and(Gate::forUser($b)->allows('update', $row))->toBeFalse()
        ->and(Gate::forUser($b)->allows('delete', $row))->toBeFalse();

    expect(xuRaw($row))->toBe($before);
})->with('xu owned models');

it('answers 404 to another user over HTTP, by session and by bearer token, and binds only own rows', function (string $class) {
    $row = $class::factory()->create();
    $a = User::query()->findOrFail($row->user_id);
    $a->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    $b = User::factory()->withTwoFactor()->create();
    $before = xuRaw($row);

    Route::model('xurow', $class);
    Route::middleware(['api', 'auth:sanctum'])->group(function () use ($class) {
        Route::get('api/v1/xu-probe/{xurow}', fn (Model $xurow) => ['id' => $xurow->getKey()])->name('xu.show');
        Route::delete('api/v1/xu-probe/{xurow}', function (Model $xurow) {
            Gate::authorize('delete', $xurow);
            $xurow->delete();

            return response()->noContent();
        })->name('xu.delete');
        Route::get('api/v1/xu-list', fn () => ['ids' => $class::query()->pluck((new $class)->getKeyName())])->name('xu.list');
    });

    // session (the SPA)
    $this->actingAs($b);
    $this->getJson("/api/v1/xu-probe/{$row->getKey()}")->assertNotFound();
    $this->deleteJson("/api/v1/xu-probe/{$row->getKey()}")->assertNotFound();
    $this->getJson('/api/v1/xu-list')->assertOk()->assertExactJson(['ids' => []]);

    // bearer token
    freshGuards();
    $token = $b->createToken('xu')->plainTextToken;
    $this->withToken($token)->getJson("/api/v1/xu-probe/{$row->getKey()}")->assertNotFound();
    $this->withToken($token)->deleteJson("/api/v1/xu-probe/{$row->getKey()}")->assertNotFound();
    $this->withToken($token)->getJson('/api/v1/xu-list')->assertOk()->assertExactJson(['ids' => []]);

    expect(xuRaw($row))->toBe($before);

    // the owner does get it (the probe is not just broken)
    freshGuards();
    $ownerToken = $a->createToken('xu')->plainTextToken;
    $this->withToken($ownerToken)->getJson("/api/v1/xu-probe/{$row->getKey()}")->assertOk()
        ->assertExactJson(['id' => $row->getKey()]);
})->with('xu owned models');

it('refuses at the database every same-user link pointed at another user\'s row', function () {
    $tables = xuTableModels();
    $fks = DB::select(<<<'SQL'
        select c.conname as name, c.conrelid::regclass::text as tbl, c.confrelid::regclass::text as ref,
               array_to_string(array(select a.attname from unnest(c.conkey) with ordinality k(n, o)
                   join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k.n order by k.o), ',') as cols,
               array_to_string(array(select a.attname from unnest(c.confkey) with ordinality k(n, o)
                   join pg_attribute a on a.attrelid = c.confrelid and a.attnum = k.n order by k.o), ',') as refcols
        from pg_constraint c
        where c.contype = 'f' and c.connamespace = 'public'::regnamespace and c.confrelid::regclass::text <> 'users'
        order by 1
        SQL);

    $checked = [];
    foreach ($fks as $fk) {
        $cols = explode(',', $fk->cols);
        if (! in_array('user_id', $cols, true)) {
            continue; // links into shared tables: see the next tests
        }
        // the referenced side must pair user_id with user_id
        $pairs = array_combine($cols, explode(',', $fk->refcols));
        expect($pairs['user_id'])->toBe('user_id', $fk->name);
        $column = array_values(array_diff($cols, ['user_id']))[0];
        expect($pairs[$column])->toBe('id', $fk->name);

        $child = $tables[$fk->tbl]::factory()->create();
        $foreign = $tables[$fk->ref]::factory()->create();
        expect($foreign->user_id)->not->toBe($child->user_id);

        $state = xuRefusedState(fn () => DB::table($fk->tbl)->where('id', $child->getKey())
            ->update([$column => $foreign->getKey()]));
        expect($state)->toBe('23503', "{$fk->name}: {$fk->tbl}.{$column} -> another user's {$fk->ref}");
        $checked[] = $fk->name;
    }

    expect(count($checked))->toBeGreaterThan(40);
});

it('keeps another user\'s private food out of reach of a user\'s reads', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $private = Food::factory()->for($a)->create();

    $this->actingAs($b);
    expect(Food::query()->find($private->id))->toBeNull()
        ->and(Food::query()->where('id', -1)->orWhere('user_id', $a->id)->count())->toBe(0)
        ->and(Gate::forUser($b)->allows('view', $private))->toBeFalse()
        ->and(Gate::forUser($b)->allows('update', $private))->toBeFalse();
});

it('refuses a user\'s meal item, recipe item or portion that points at another user\'s private food', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $private = Food::factory()->for($a)->create();
    $meal = Meal::factory()->for($b)->create();
    $recipe = Recipe::factory()->for($b)->create();

    expect(xuRefusedState(fn () => MealItem::factory()->for($meal)->create(['food_id' => $private->id])))
        ->not->toBe('accepted', 'meal_items.food_id')
        ->and(xuRefusedState(fn () => RecipeItem::factory()->for($recipe)->create(['food_id' => $private->id])))
        ->not->toBe('accepted', 'recipe_items.food_id')
        ->and(xuRefusedState(fn () => FoodPortion::factory()->for($private)->state(['user_id' => $b->id])->create()))
        ->not->toBe('accepted', 'food_portions.food_id (own portion)')
        ->and(xuRefusedState(fn () => FoodPortion::factory()->for($private)->state(['user_id' => null])->create()))
        ->toBe('23503', 'food_portions.food_id (shared portion)')
        ->and(xuRefusedState(fn () => ShoppingListItem::factory()->for($b)->create(['food_id' => $private->id])))
        ->toBe('23503', 'shopping_list_items.food_id');

    // moving an existing row of B's onto A's food, or a food to another owner, is refused too
    $item = MealItem::factory()->for($meal)->create();
    $sharedFood = Food::factory()->shared()->create();
    expect(xuRefusedState(fn () => DB::table('meal_items')->where('id', $item->id)->update(['food_id' => $private->id])))
        ->toBe('23503')
        ->and(xuRefusedState(fn () => DB::table('foods')->where('id', $private->id)->update(['user_id' => $b->id])))
        ->toBe('23503', 'foods.user_id moved to another user')
        ->and(xuRefusedState(fn () => DB::table('foods')->where('id', $private->id)->update(['user_id' => null])))
        ->toBe('23503', 'a private food published')
        ->and(xuRefusedState(fn () => DB::table('foods')->where('id', $sharedFood->id)->update(['user_id' => $a->id])))
        ->toBe('23503', 'a shared food taken private');

    // what stays allowed: own food, shared food, a shared portion of a shared food
    expect(xuRefusedState(fn () => MealItem::factory()->for($meal)->create(['food_id' => $sharedFood->id])))->toBe('accepted')
        ->and(xuRefusedState(fn () => MealItem::factory()->for($meal)->create(['food_id' => Food::factory()->for($b)->create()->id])))->toBe('accepted')
        ->and(xuRefusedState(fn () => FoodPortion::factory()->for($sharedFood)->create()))->toBe('accepted')
        ->and(xuRefusedState(fn () => FoodPortion::factory()->for($sharedFood)->state(['user_id' => $b->id])->create()))->toBe('accepted');
});

it('refuses a photo attached to another user\'s row, and one attached to nothing that exists', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $mealA = Meal::factory()->for($a)->create();
    $mealB = Meal::factory()->for($b)->create();
    $privateFood = Food::factory()->for($a)->create();
    $sharedFood = Food::factory()->shared()->create();
    $photo = fn (Model $owner, ?User $user = null) => fn () => Photo::factory()->for($user ?? $b)
        ->create(['photoable_type' => $owner->getMorphClass(), 'photoable_id' => $owner->getKey()]);

    expect(xuRefusedState($photo($mealA)))->toBe('23503', 'B\'s photo on A\'s meal')
        ->and(xuRefusedState($photo(Recipe::factory()->for($a)->create())))->toBe('23503', 'on A\'s recipe')
        ->and(xuRefusedState($photo($privateFood)))->toBe('23503', 'on A\'s private food')
        ->and(xuRefusedState(fn () => Photo::factory()->for($b)->create(['photoable_type' => 'App\\Models\\User', 'photoable_id' => $b->id])))
        ->toBe('23503', 'a kind photos do not attach to')
        ->and(xuRefusedState(fn () => Photo::factory()->for($b)->create(['photoable_type' => $mealB->getMorphClass(), 'photoable_id' => $mealB->id + 1000])))
        ->toBe('23503', 'a meal that does not exist')
        ->and(xuRefusedState($photo($mealB)))->toBe('accepted')
        ->and(xuRefusedState($photo($sharedFood)))->toBe('accepted')
        ->and(xuRefusedState(fn () => Photo::factory()->for($b)->create(['photoable_type' => null, 'photoable_id' => null])))->toBe('accepted');

    $mine = Photo::factory()->for($b)->create(['photoable_type' => $mealB->getMorphClass(), 'photoable_id' => $mealB->id]);
    expect(xuRefusedState(fn () => DB::table('photos')->where('id', $mine->id)->update(['photoable_id' => $mealA->id])))
        ->toBe('23503', 'moved onto A\'s meal');
});

it('does not publish a user\'s new food to everyone when the code forgets user_id', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();

    $this->actingAs($b);
    $food = Food::query()->create([
        'key' => 'synthetic-private-dish', 'name' => 'Synthetic private dish', 'kcal' => 100,
        'protein_g' => 5, 'carb_g' => 10, 'fat_g' => 4, 'source' => 'athlete', 'aliases' => [],
    ]);

    $portion = FoodPortion::query()->create(['food_id' => $food->id, 'unit' => 'synthetic-unit', 'grams' => 30]);

    expect($food->user_id)->toBe($b->id)
        ->and($portion->user_id)->toBe($b->id);

    freshGuards();
    $this->actingAs($a);
    expect(Food::query()->find($food->id))->toBeNull()
        ->and(FoodPortion::query()->find($portion->id))->toBeNull();
});

it('makes a shared food only when the code says so, and lets no request ask for one', function () {
    $user = User::factory()->create();

    $this->actingAs($user);
    $shared = new Food;
    $shared->forceFill(['user_id' => null])->fill([
        'key' => 'synthetic-shared-dish', 'name' => 'Synthetic shared dish', 'kcal' => 100, 'source' => 'web',
    ])->save();
    $factoryShared = Food::factory()->shared()->create();

    expect($shared->fresh()->user_id)->toBeNull()
        ->and($factoryShared->fresh()->user_id)->toBeNull()
        ->and(Gate::forUser($user)->allows('create', Food::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('createShared', Food::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('createShared', FoodPortion::class))->toBeFalse();

    // nobody in context (a seeder, maintenance): nothing to give the row, so it stays shared
    freshGuards();
    $seeded = Food::query()->create(['key' => 'synthetic-seeded', 'name' => 'Synthetic seeded', 'kcal' => 50]);
    expect($seeded->user_id)->toBeNull();
});

it('hides another user\'s photo even when it names this user\'s meal', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $meal = Meal::factory()->for($a)->create();

    // the database refuses such a link (above); the scope must hide one all the same
    DB::unprepared('alter table photos disable trigger photos_photoable_owner');
    $photo = Photo::factory()->for($b)->create(['photoable_type' => $meal->getMorphClass(), 'photoable_id' => $meal->id]);
    DB::unprepared('alter table photos enable trigger photos_photoable_owner');

    $this->actingAs($a);
    expect(Photo::query()->find($photo->id))->toBeNull()
        ->and(Photo::query()->where('photoable_type', $meal->getMorphClass())->where('photoable_id', $meal->id)->count())->toBe(0);
});

it('stores every secret encrypted: two-factor secret and recovery codes, Strava tokens, AI secret, push keys', function () {
    $user = User::factory()->withTwoFactor()->create();
    $raw = DB::table('users')->where('id', $user->id)->first();

    expect($raw->two_factor_secret)->not->toContain(UserFactory::TOTP_SECRET)
        ->and(decrypt($raw->two_factor_secret))->toBe(UserFactory::TOTP_SECRET)
        ->and(json_decode(decrypt($raw->two_factor_recovery_codes), true))->toBeArray()
        ->and($user->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'password', 'remember_token']);

    $strava = SourceConnection::factory()->create(['access_token' => 'xu-access-plain', 'credential' => 'xu-refresh-plain']);
    $push = PushSubscription::factory()->create(['public_key' => 'xu-p256dh-plain', 'auth_token' => 'xu-auth-plain']);
    $ai = AiSetting::factory()->withApiKey()->create();
    $aiPlain = AiSetting::acrossUsers()->findOrFail($ai->id)->secret;

    $rawStrava = (array) DB::table('source_connections')->where('id', $strava->id)->first();
    $rawPush = (array) DB::table('push_subscriptions')->where('id', $push->id)->first();
    $rawAi = (array) DB::table('ai_settings')->where('id', $ai->id)->first();

    foreach (['access_token' => 'xu-access-plain', 'credential' => 'xu-refresh-plain'] as $col => $plain) {
        expect(json_encode($rawStrava))->not->toContain($plain)
            ->and(Crypt::decryptString($rawStrava[$col]))->toBe($plain);
    }
    foreach (['public_key' => 'xu-p256dh-plain', 'auth_token' => 'xu-auth-plain'] as $col => $plain) {
        expect(json_encode($rawPush))->not->toContain($plain)
            ->and(Crypt::decryptString($rawPush[$col]))->toBe($plain);
    }
    expect($aiPlain)->not->toBeNull()
        ->and(json_encode($rawAi))->not->toContain($aiPlain)
        ->and(Crypt::decryptString($rawAi['secret']))->toBe($aiPlain)
        ->and(json_encode(AiSetting::acrossUsers()->findOrFail($ai->id)))->not->toContain($aiPlain);
});

it('keeps scope escapes out of application code', function () {
    // getQuery() hands back the builder before the scopes, and an Eloquent upsert's ON CONFLICT
    // UPDATE ignores them (another user's row is overwritten): neither belongs in app code.
    // DB::table() writes are reviewed by hand and always name user_id.
    $offenders = [];
    $patterns = ['withoutGlobalScope(', 'withoutGlobalScopes(', '->getQuery()', 'Model::unguard', '::unguarded(',
        '::upsert(', 'query()->upsert('];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../app'));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Models/Concerns/')
            || str_contains($file->getPathname(), '/Models/Scopes/')) {
            continue;
        }
        $source = file_get_contents($file->getPathname());
        foreach ($patterns as $pattern) {
            if (str_contains($source, $pattern)) {
                $offenders[] = basename($file->getPathname()).': '.$pattern;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('runs queued work as the job\'s user only, and leaves no user behind', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $mine = Activity::factory()->for($a)->create();
    Activity::factory()->for($b)->create();

    $seen = UserScope::actingAs($a, fn () => Activity::query()->pluck('id')->all());

    expect($seen)->toBe([$mine->id])
        ->and(UserScope::userId())->toBeNull()
        ->and(Activity::query()->count())->toBe(0);
});
