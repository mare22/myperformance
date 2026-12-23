<?php

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\SharedOrOwned;
use App\Models\Exercise;
use App\Models\Photo;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
| Structural guards: a new table or model that forgets its user_id, its scope, its policy or its
| same-user foreign key fails here, before any screen is built on it.
*/

uses(RefreshDatabase::class);

/** Tables that hold no one user's data. */
const SCHEMA_GLOBAL_TABLES = [
    'migrations', 'users', 'password_reset_tokens', 'cache', 'cache_locks', 'jobs', 'job_batches',
    'failed_jobs', 'personal_access_tokens', 'exercises',
    // Strava's webhook events name a Strava athlete, maybe nobody here, and arrive with no user
    'strava_webhook_events',
];

/**
 * Tables whose user_id names who is signed in, not who owns the row, so it changes (Laravel's
 * database session store sets it at sign-in and clears it at sign-out; sessions live in Redis).
 */
const SCHEMA_NOT_OWNER_TABLES = ['sessions'];

/**
 * Views that show a table under another name, by the base table they show (strava_accounts is the
 * Strava rows of source_connections). A view owns no rows: its columns are checked on the base
 * table.
 */
const SCHEMA_COMPAT_VIEWS = ['strava_accounts' => 'source_connections'];

/** Models that are not one user's data: the account itself and the global exercise catalogue. */
const SCHEMA_GLOBAL_MODELS = [User::class, Exercise::class];

/** @return list<class-string<Model>> */
function schemaModelClasses(): array
{
    return array_map(
        fn (string $file) => 'App\\Models\\'.basename($file, '.php'),
        glob(__DIR__.'/../../app/Models/*.php'),
    );
}

it('gives every table except the global ones a user_id', function () {
    $tables = DB::table('information_schema.tables')
        ->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->pluck('table_name')->all();
    $owned = DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')->pluck('table_name')->all();

    expect(array_values(array_diff($tables, $owned, SCHEMA_GLOBAL_TABLES)))->toBe([]);
});

it('scopes every model to its user and gives it a policy', function () {
    foreach (schemaModelClasses() as $class) {
        if (in_array($class, SCHEMA_GLOBAL_MODELS, true)) {
            continue;
        }
        $traits = class_uses_recursive($class);

        expect(in_array(BelongsToUser::class, $traits, true) || in_array(SharedOrOwned::class, $traits, true))
            ->toBeTrue("{$class} has no user scope")
            ->and(Gate::getPolicyFor($class))->not->toBeNull("{$class} has no policy");
    }

    expect(Gate::getPolicyFor(Exercise::class))->not->toBeNull();
});

it('requires user_id on user-owned tables and allows null only on shared catalogues', function () {
    foreach (schemaModelClasses() as $class) {
        if (in_array($class, SCHEMA_GLOBAL_MODELS, true)) {
            continue;
        }
        $table = (new $class)->getTable();
        $table = SCHEMA_COMPAT_VIEWS[$table] ?? $table;
        $nullable = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', 'user_id')
            ->value('is_nullable');
        $shared = in_array(SharedOrOwned::class, class_uses_recursive($class), true);

        expect($nullable)->toBe($shared ? 'YES' : 'NO', $table);
    }
});

it('links user-owned rows to each other only through same-user composite foreign keys', function () {
    $owned = DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')->where('is_nullable', 'NO')
        ->pluck('table_name')->all();

    $foreignKeys = DB::select(<<<'SQL'
        select c.conname as name, c.conrelid::regclass::text as tbl, c.confrelid::regclass::text as ref,
               array_to_string(array(
                   select a.attname from unnest(c.conkey) k
                   join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k
               ), ',') as cols
        from pg_constraint c
        where c.contype = 'f' and c.connamespace = 'public'::regnamespace
        SQL);

    $checked = 0;
    foreach ($foreignKeys as $fk) {
        if ($fk->ref === 'users' || ! in_array($fk->tbl, $owned, true) || ! in_array($fk->ref, $owned, true)) {
            continue;
        }
        expect(in_array('user_id', explode(',', $fk->cols), true))->toBeTrue("{$fk->name} does not carry user_id");
        $checked++;
    }

    expect($checked)->toBeGreaterThan(40);
});

it('guards every link into a shared-or-owned catalogue with an owner trigger the database enforces', function () {
    $shared = [];
    $models = [];
    foreach (schemaModelClasses() as $class) {
        if (! is_subclass_of($class, Model::class)) {
            continue;
        }
        $models[(new $class)->getTable()] = $class;
        if (in_array(SharedOrOwned::class, class_uses_recursive($class), true)) {
            $shared[(new $class)->getTable()] = $class;
        }
    }

    $foreignKeys = DB::select(<<<'SQL'
        select c.conname as name, c.conrelid::regclass::text as tbl, c.confrelid::regclass::text as ref,
               array_to_string(array(
                   select a.attname from unnest(c.conkey) k
                   join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k
               ), ',') as cols
        from pg_constraint c
        where c.contype = 'f' and c.connamespace = 'public'::regnamespace
        SQL);
    $triggers = DB::table('information_schema.triggers')->where('trigger_schema', 'public')
        ->get(['event_object_table', 'trigger_name'])
        ->map(fn ($t) => "{$t->event_object_table}.{$t->trigger_name}")->unique()->all();

    $checked = [];
    foreach ($foreignKeys as $fk) {
        if (! isset($shared[$fk->ref]) || $fk->ref === $fk->tbl) {
            continue;
        }
        $column = $fk->cols;
        expect(in_array("{$fk->tbl}.{$fk->tbl}_{$column}_owner", $triggers, true))
            ->toBeTrue("{$fk->name}: {$fk->tbl}.{$column} -> {$fk->ref} has no owner trigger");

        // and it works: a row of one user pointed at another user's private catalogue row
        $child = $models[$fk->tbl]::factory()->create();
        $foreign = $shared[$fk->ref]::factory()->create();
        expect($foreign->user_id)->not->toBeNull()->not->toBe($child->user_id);
        try {
            DB::transaction(fn () => DB::table($fk->tbl)->where('id', $child->getKey())->update([$column => $foreign->getKey()]));
            $state = 'accepted';
        } catch (QueryException $e) {
            $state = (string) $e->getCode();
        }
        expect($state)->toBe('23503', "{$fk->tbl}.{$column} took another user's {$fk->ref} row");
        $checked[] = "{$fk->tbl}.{$column}";
    }

    sort($checked);
    expect($checked)->toBe(['food_favourites.food_id', 'food_portions.food_id', 'meal_items.food_id', 'recipe_items.food_id', 'shopping_list_items.food_id']);
});

it('lets a photo attach only to its own user\'s row, for every model that has photos', function () {
    $withPhotos = [];
    foreach (schemaModelClasses() as $class) {
        if (method_exists($class, 'photos') && (new $class)->photos() instanceof MorphMany) {
            $withPhotos[] = $class;
        }
    }
    expect($withPhotos)->not->toBeEmpty();

    foreach ($withPhotos as $class) {
        $row = $class::factory()->create();
        $owner = User::query()->findOrFail($row->user_id);
        $other = User::factory()->create();
        $attach = fn (User $user) => function () use ($row, $user): string {
            try {
                DB::transaction(fn () => Photo::factory()->for($user)->create([
                    'photoable_type' => $row->getMorphClass(), 'photoable_id' => $row->getKey(),
                ]));
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }

            return 'accepted';
        };

        expect($attach($owner)())->toBe('accepted', "{$class}: its owner's photo")
            ->and($attach($other)())->toBe('23503', "{$class}: another user's photo");
    }
});

it('never lets a row change owner: every table with a user_id refuses a new one', function () {
    $owned = DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')->pluck('table_name')
        ->diff(array_keys(SCHEMA_COMPAT_VIEWS))->values()->all();
    $triggers = DB::table('information_schema.triggers')->where('trigger_schema', 'public')
        ->where('event_manipulation', 'UPDATE')
        ->get(['event_object_table', 'trigger_name'])
        ->map(fn ($t) => "{$t->event_object_table}.{$t->trigger_name}")->unique()->all();

    foreach ($owned as $table) {
        $locked = in_array("{$table}.{$table}_user_id_immutable", $triggers, true);
        if (in_array($table, SCHEMA_NOT_OWNER_TABLES, true)) {
            expect($locked)->toBeFalse("{$table}: its user_id is not an owner and must stay writable");

            continue;
        }
        expect($locked)->toBeTrue("{$table} has no {$table}_user_id_immutable trigger (see 2026_11_12_230100_lock_row_owners)");
    }
    expect(array_values(array_diff(SCHEMA_NOT_OWNER_TABLES, $owned)))->toBe([]); // the list names real tables

    // a session's signed-in user still comes and goes (the database session store's sign-in)
    DB::table('sessions')->insert(['id' => 'schema-test', 'payload' => '', 'last_activity' => time()]);
    $someone = User::factory()->create();
    expect(DB::table('sessions')->where('id', 'schema-test')->update(['user_id' => $someone->id]))->toBe(1)
        ->and(DB::table('sessions')->where('id', 'schema-test')->update(['user_id' => null]))->toBe(1);

    // and it works, for every model: past Eloquent, and through a scoped Eloquent query
    $other = User::factory()->create();
    $checked = 0;
    foreach (schemaModelClasses() as $class) {
        if (in_array($class, SCHEMA_GLOBAL_MODELS, true) || ! is_subclass_of($class, Model::class)) {
            continue;
        }
        $row = $class::factory()->create();
        $table = $row->getTable();
        $state = function (Closure $write): string {
            try {
                DB::transaction($write);
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }

            return 'accepted';
        };
        expect($state(fn () => DB::table($table)->where('id', $row->getKey())->update(['user_id' => $other->id])))
            ->toBe('23503', "{$table}: a row moved to another user");
        if ($row->user_id !== null) {
            $owner = User::query()->findOrFail($row->user_id);
            expect($state(fn () => UserScope::actingAs($owner, fn () => $class::query()->whereKey($row->getKey())->update(['user_id' => $other->id]))))
                ->toBe('23503', "{$table}: a row given away through its own scoped query");
        }
        $checked++;
    }
    expect($checked)->toBeGreaterThan(40);
});

it('keys every unique value on a user\'s table per user, so one user\'s row never blocks or reveals another\'s', function () {
    // A key without user_id is fine when it is scoped by a parent that belongs to one user (a
    // same-user composite foreign key carries that column), or covers only shared catalogue rows.
    // Anything else is global on purpose and says why here.
    $global = [
        'source_connections.provider,external_account_id' => 'one provider account (a Strava athlete, a Garmin account), one app account; a conflict answers with a generic message',
    ];
    $keys = DB::select(<<<'SQL'
        select c.relname as tbl, i.relname as idx, coalesce(pg_get_expr(x.indpred, x.indrelid), '') as pred,
               array_to_string(array(
                   select a.attname from unnest(x.indkey) k join pg_attribute a on a.attrelid = x.indrelid and a.attnum = k
               ), ',') as cols
        from pg_index x join pg_class c on c.oid = x.indrelid join pg_class i on i.oid = x.indexrelid
        where x.indisunique and not x.indisprimary and c.relnamespace = 'public'::regnamespace
          and exists (select 1 from information_schema.columns ic
                      where ic.table_schema = 'public' and ic.table_name = c.relname and ic.column_name = 'user_id')
        SQL);
    $sameUserColumns = collect(DB::select(<<<'SQL'
        select c.conrelid::regclass::text as tbl, a.attname as col
        from pg_constraint c join unnest(c.conkey) k on true
        join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k
        where c.contype = 'f' and c.connamespace = 'public'::regnamespace and array_length(c.conkey, 1) = 2
          and exists (select 1 from unnest(c.conkey) k2 join pg_attribute a2 on a2.attrelid = c.conrelid and a2.attnum = k2
                      where a2.attname = 'user_id')
          and a.attname <> 'user_id'
        SQL))->map(fn ($r) => "{$r->tbl}.{$r->col}")->all();

    $offenders = [];
    foreach ($keys as $key) {
        $cols = explode(',', $key->cols);
        $perUser = in_array('user_id', $cols, true)
            || str_contains($key->pred, 'user_id IS NULL')
            || array_intersect(array_map(fn ($c) => "{$key->tbl}.{$c}", $cols), $sameUserColumns) !== []
            || isset($global["{$key->tbl}.{$key->cols}"]);
        if (! $perUser) {
            $offenders[] = "{$key->idx} ({$key->tbl}: {$key->cols})";
        }
    }

    expect($offenders)->toBe([]);
    foreach (array_keys($global) as $column) {
        [$table, $col] = explode('.', $column);
        expect(collect($keys)->contains(fn ($k) => $k->tbl === $table && $k->cols === $col))->toBeTrue("{$column} is no longer a key: drop it from the list");
    }
});
