<?php

use App\Models\Food;
use App\Models\Meal;
use App\Models\Recipe;
use App\Models\StrengthSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The database refuses a cross-user link into the shared-or-owned catalogue, as the composite
 * (id, user_id) foreign keys already do between user-owned tables.
 *
 * foods.user_id is nullable (null = the shared catalogue), so a link to a food cannot be a
 * same-user composite key. A trigger on every table that points at foods refuses a row whose
 * food belongs to another user: an owned row may name a shared food or one of its owner's own; a
 * shared portion (user_id null) only a shared food. foods.user_id never changes once written
 * (publishing a private food, or taking a shared one private, would silently re-own everyone's
 * links), so the check stays true for the row's life.
 *
 * photos.photoable is a morph, not a foreign key: a trigger checks that the row it names exists,
 * is of a kind photos attach to, and belongs to the photo's user (or, for a food, is shared).
 *
 * Every refusal is SQLSTATE 23503 (foreign_key_violation), the code the composite keys give.
 */
return new class extends Migration
{
    /** Tables with a food_id column that points at foods. */
    private const FOOD_LINKS = ['food_portions', 'meal_items', 'recipe_items', 'shopping_list_items'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function mp_food_link_owner_check() returns trigger
            language plpgsql as $$
            declare
                food_owner bigint;
            begin
                if new.food_id is null then
                    return new;
                end if;
                select f.user_id into food_owner from foods f where f.id = new.food_id;
                if not found then
                    return new; -- the foreign key reports a food that does not exist
                end if;
                if food_owner is not null and food_owner is distinct from new.user_id then
                    raise exception '%.food_id names a food another user owns', tg_table_name
                        using errcode = '23503', constraint = tg_table_name || '_food_id_owner';
                end if;
                return new;
            end
            $$;

            create or replace function mp_food_owner_immutable() returns trigger
            language plpgsql as $$
            begin
                if new.user_id is distinct from old.user_id then
                    raise exception 'foods.user_id never changes once written'
                        using errcode = '23503', constraint = 'foods_user_id_immutable';
                end if;
                return new;
            end
            $$;
            SQL);

        foreach (self::FOOD_LINKS as $table) {
            DB::unprepared("create trigger {$table}_food_id_owner before insert or update of food_id, user_id on {$table} "
                .'for each row execute function mp_food_link_owner_check()');
        }
        DB::unprepared('create trigger foods_user_id_immutable before update of user_id on foods '
            .'for each row execute function mp_food_owner_immutable()');

        // photoable_type => table, from the models that have photos (morphMany 'photoable').
        $cases = '';
        foreach ([Meal::class, Recipe::class, StrengthSession::class, Food::class] as $class) {
            $model = new $class;
            $cases .= sprintf("when %s then '%s' ", DB::getPdo()->quote($model->getMorphClass()), $model->getTable());
        }
        $sharedTable = (new Food)->getTable();

        DB::unprepared(<<<SQL
            create or replace function mp_photo_owner_check() returns trigger
            language plpgsql as \$\$
            declare
                target text;
                found_row boolean;
                target_owner bigint;
            begin
                if new.photoable_type is null and new.photoable_id is null then
                    return new; -- uploaded, not attached yet
                end if;
                target := case new.photoable_type {$cases}else null end;
                if target is null or new.photoable_id is null then
                    raise exception 'photos.photoable names nothing photos attach to'
                        using errcode = '23503', constraint = 'photos_photoable_owner';
                end if;
                execute format('select true, user_id from %I where id = \$1', target)
                    into found_row, target_owner using new.photoable_id;
                if found_row is null then
                    raise exception 'photos.photoable names a row that does not exist'
                        using errcode = '23503', constraint = 'photos_photoable_owner';
                end if;
                if target_owner is distinct from new.user_id
                    and not (target = '{$sharedTable}' and target_owner is null) then
                    raise exception 'photos.photoable names a row another user owns'
                        using errcode = '23503', constraint = 'photos_photoable_owner';
                end if;
                return new;
            end
            \$\$;
            SQL);
        DB::unprepared('create trigger photos_photoable_owner before insert or update of photoable_type, photoable_id, user_id on photos '
            .'for each row execute function mp_photo_owner_check()');

        $this->assertExistingRowsHold();
    }

    /** The triggers guard new writes; rows written before them must already obey the rule. */
    private function assertExistingRowsHold(): void
    {
        $bad = [];
        foreach (self::FOOD_LINKS as $table) {
            $n = (int) DB::table("{$table} as l")->join('foods as f', 'f.id', '=', 'l.food_id')
                ->whereNotNull('f.user_id')
                ->where(fn ($q) => $q->whereNull('l.user_id')->orWhereColumn('f.user_id', '<>', 'l.user_id'))
                ->count();
            if ($n > 0) {
                $bad[] = "{$table}: {$n}";
            }
        }
        // Re-run the photo check on every attached photo (a no-op update fires the trigger).
        try {
            DB::table('photos')->whereNotNull('photoable_type')->update(['photoable_id' => DB::raw('photoable_id')]);
        } catch (Throwable $e) {
            $bad[] = 'photos: '.class_basename($e);
        }
        if ($bad !== []) {
            throw new RuntimeException('Rows that link across users already exist ('.implode(', ', $bad).'); fix them first.');
        }
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists photos_photoable_owner on photos');
        DB::unprepared('drop trigger if exists foods_user_id_immutable on foods');
        foreach (self::FOOD_LINKS as $table) {
            DB::unprepared("drop trigger if exists {$table}_food_id_owner on {$table}");
        }
        DB::unprepared('drop function if exists mp_photo_owner_check()');
        DB::unprepared('drop function if exists mp_food_owner_immutable()');
        DB::unprepared('drop function if exists mp_food_link_owner_check()');
    }
};
