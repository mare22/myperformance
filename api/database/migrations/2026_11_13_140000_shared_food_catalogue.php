<?php

use App\Domain\Nutrition\Support\FoodText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shared food catalogue, imported from open datasets (USDA FoodData Central, Open
 * Food Facts) into foods with user_id null, with where each row came from.
 *
 * foods
 * - dataset (usda_fdc | off), external_id (the FDC id / the barcode), dataset_version (the release
 *   or dump date), licence, attribution: a catalogue row's provenance. A user's copy of one keeps
 *   them (and says so in source_note), so they are not unique there; a shared row is unique by
 *   (dataset, external_id) - what the importers upsert on, server-side.
 * - name_en (a short English name), name_original (the dataset's own name, verbatim), language
 *   (sr | en | null when the dataset does not say): the name is Serbian when the committed
 *   mapping (database/catalogue/usda-sr.json) gives one.
 * - name_folded, search_folded: the folded search columns (App\Domain\Nutrition\Support\FoodText),
 *   with a trigram index (pg_trgm, created by docker/postgres/init/01-app-role.sh) so a contains
 *   search stays fast over tens of thousands of rows, and a prefix index on the name.
 * - copied_from_id: the shared food a user's own copy was made from (copy-on-write: a shared row is
 *   read-only, editing it makes the user's copy). One copy per user and shared food. A link into
 *   foods, so it is guarded like every other: it may name a shared food or one of the row's own
 *   user's (trigger foods_copied_from_id_owner, SQLSTATE 23503).
 * - withdrawn_at: the dataset no longer has the row. It is retired (archived_at) rather than deleted
 *   when anyone's meal, recipe, star, shopping line or portion points at it; it comes back if a
 *   later release has it again. An archive made by hand (archived_at without withdrawn_at) stays.
 *
 * food_portions: dataset, external_id, dataset_version, licence for a portion that came from a
 * dataset (household measures, a label's serving, the package).
 */
return new class extends Migration
{
    public function up(): void
    {
        $trgm = DB::selectOne("select 1 as ok from pg_extension where extname = 'pg_trgm'");
        if ($trgm === null) {
            throw new RuntimeException('The pg_trgm extension is missing: run ./mp db-roles (docker/postgres/init/01-app-role.sh creates it), then migrate again.');
        }

        Schema::table('foods', function (Blueprint $t) {
            $t->string('dataset', 16)->nullable()->comment('usda_fdc | off; null = made in the app');
            $t->string('external_id', 64)->nullable()->comment('the dataset\'s id: FDC id, barcode');
            $t->string('dataset_version', 64)->nullable()->comment('release or dump date the row was read from');
            $t->string('licence', 32)->nullable()->comment('CC0-1.0 | ODbL-1.0');
            $t->string('attribution')->nullable();
            $t->string('name_en')->nullable()->comment('a short English name');
            $t->text('name_original')->nullable()->comment('the dataset\'s own name, verbatim');
            $t->string('language', 8)->nullable()->comment('language of name: sr | en | null (not stated)');
            $t->text('name_folded')->default('')->comment('Text::fold(name), kept by the model and the importers');
            $t->text('search_folded')->default('')->comment('every folded spelling, " | " between them');
            $t->foreignId('copied_from_id')->nullable()->constrained('foods')->nullOnDelete()
                ->comment('the shared food this own copy was made from');
            $t->timestampTz('withdrawn_at')->nullable()->comment('no longer in the dataset');
            $t->timestampTz('imported_at')->nullable()->comment('last written by a catalogue import');
        });

        Schema::table('food_portions', function (Blueprint $t) {
            $t->string('dataset', 16)->nullable();
            $t->string('external_id', 64)->nullable();
            $t->string('dataset_version', 64)->nullable();
            $t->string('licence', 32)->nullable();
        });

        DB::statement("alter table foods add constraint foods_dataset_check check (dataset in ('usda_fdc', 'off'))");
        DB::statement('alter table foods add constraint foods_dataset_id_check check ((dataset is null) = (external_id is null))');
        DB::statement("alter table food_portions add constraint food_portions_dataset_check check (dataset in ('usda_fdc', 'off'))");
        DB::statement('create unique index foods_shared_dataset_unique on foods (dataset, external_id) where user_id is null and dataset is not null');
        DB::statement('create unique index foods_user_copy_unique on foods (user_id, copied_from_id) where user_id is not null and copied_from_id is not null');
        DB::statement('create index foods_search_trgm on foods using gin (search_folded gin_trgm_ops)');
        DB::statement('create index foods_name_folded_prefix on foods (name_folded text_pattern_ops)');
        DB::statement('create index foods_aliases_gin on foods using gin (aliases jsonb_path_ops)');
        DB::statement('create index foods_dataset_index on foods (dataset, dataset_version) where dataset is not null');

        DB::unprepared(<<<'SQL'
            create or replace function mp_food_copy_source_check() returns trigger
            language plpgsql as $$
            declare
                source_owner bigint;
            begin
                if new.copied_from_id is null then
                    return new;
                end if;
                select f.user_id into source_owner from foods f where f.id = new.copied_from_id;
                if not found then
                    return new; -- the foreign key reports a food that does not exist
                end if;
                if source_owner is not null and source_owner is distinct from new.user_id then
                    raise exception 'foods.copied_from_id names a food another user owns'
                        using errcode = '23503', constraint = 'foods_copied_from_id_owner';
                end if;
                return new;
            end
            $$;
            SQL);
        DB::unprepared('create trigger foods_copied_from_id_owner before insert or update of copied_from_id, user_id on foods '
            .'for each row execute function mp_food_copy_source_check()');

        // the search columns of the foods already there
        DB::table('foods')->select(['id', 'name', 'brand', 'aliases', 'key'])->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $aliases = json_decode((string) $row->aliases, true);
                    DB::table('foods')->where('id', $row->id)->update(
                        FoodText::columns($row->name, null, null, $row->brand, is_array($aliases) ? $aliases : [], $row->key)
                    );
                }
            });
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists foods_copied_from_id_owner on foods');
        DB::unprepared('drop function if exists mp_food_copy_source_check()');
        foreach (['foods_shared_dataset_unique', 'foods_user_copy_unique', 'foods_search_trgm', 'foods_name_folded_prefix', 'foods_aliases_gin', 'foods_dataset_index'] as $index) {
            DB::statement("drop index if exists {$index}");
        }
        DB::statement('alter table foods drop constraint if exists foods_dataset_check');
        DB::statement('alter table foods drop constraint if exists foods_dataset_id_check');
        DB::statement('alter table food_portions drop constraint if exists food_portions_dataset_check');
        Schema::table('food_portions', fn (Blueprint $t) => $t->dropColumn(['dataset', 'external_id', 'dataset_version', 'licence']));
        Schema::table('foods', function (Blueprint $t) {
            $t->dropForeign(['copied_from_id']);
            $t->dropColumn(['dataset', 'external_id', 'dataset_version', 'licence', 'attribution', 'name_en', 'name_original',
                'language', 'name_folded', 'search_folded', 'copied_from_id', 'withdrawn_at', 'imported_at']);
        });
    }
};
