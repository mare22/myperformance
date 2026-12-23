<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A row never changes owner. Writes through the query builder skip $guarded, and a scope limits
 * only which rows a write reaches, not what it sets: `Meal::query()->whereKey($own)->update(
 * ['user_id' => $other])` would hand a user's row to someone else. Composite foreign keys stop
 * that only for a row with children, so a trigger on every table with a user_id refuses any
 * change of it, SQLSTATE 23503 like foods_user_id_immutable (which foods already has).
 *
 * A table created later gets the same trigger in its own migration:
 *   create trigger {table}_user_id_immutable before update of user_id on {table}
 *       for each row execute function mp_user_id_immutable()
 * SchemaCoverageTest fails on a table with a user_id and no such trigger.
 *
 * Laravel's own `sessions` table is the one exception (NOT_OWNERS): its user_id is who is signed
 * in on a session, not who owns the row, and the database session store sets it at sign-in and
 * clears it at sign-out. Sessions live in Redis here, so the table stays empty; a trigger on it
 * would only break sign-in the day SESSION_DRIVER became `database`.
 */
return new class extends Migration
{
    /** Tables with a user_id that is not an owner (see above). */
    private const NOT_OWNERS = ['sessions'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function mp_user_id_immutable() returns trigger
            language plpgsql as $$
            begin
                if new.user_id is distinct from old.user_id then
                    raise exception '%.user_id never changes once written', tg_table_name
                        using errcode = '23503', constraint = tg_table_name || '_user_id_immutable';
                end if;
                return new;
            end
            $$;
            SQL);

        foreach (self::NOT_OWNERS as $table) {
            DB::unprepared("drop trigger if exists {$table}_user_id_immutable on {$table}");
        }
        foreach ($this->ownedTables() as $table) {
            $trigger = "{$table}_user_id_immutable";
            $exists = DB::scalar('select count(*) from pg_trigger where tgname = ? and tgrelid = ?::regclass', [$trigger, $table]) > 0;
            if (! $exists) {
                DB::unprepared("create trigger {$trigger} before update of user_id on {$table} "
                    .'for each row execute function mp_user_id_immutable()');
            }
        }
    }

    public function down(): void
    {
        foreach ($this->userIdTables() as $table) {
            if ($table !== 'foods') { // foods' own trigger belongs to 2026_11_12_220000
                DB::unprepared("drop trigger if exists {$table}_user_id_immutable on {$table}");
            }
        }
        DB::unprepared('drop function if exists mp_user_id_immutable()');
    }

    /** @return list<string> every table in public with a user_id column whose user_id is its owner */
    private function ownedTables(): array
    {
        return array_values(array_diff($this->userIdTables(), self::NOT_OWNERS));
    }

    /** @return list<string> every table in public with a user_id column */
    private function userIdTables(): array
    {
        return DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('column_name', 'user_id')
            ->orderBy('table_name')->pluck('table_name')->all();
    }
};
