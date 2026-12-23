<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The food log. The sentence the user typed is the source of truth and is never edited; items
 * hang off it and can be thrown away and recosted. A pending meal has no items - not zeros - so
 * no reader can report a half-logged day as a light one.
 *
 * meal_items freeze kcal and macros at log time: a later change to a food or recipe does not
 * rewrite what was eaten (a wrong serving is deleted and relogged).
 *
 * photos: every uploaded picture (meal, recipe, food label, gym board), under server-minted paths.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('local_date');
            $t->time('time')->nullable()->comment('when it was written, not necessarily when it was eaten');
            $t->string('slot', 8)->nullable()->comment('what the user chose; never derived from time');
            $t->text('sentence')->comment('verbatim, never edited');
            $t->string('status', 16)->default('pending');
            $t->string('source', 8)->default('app')->comment('who wrote the sentence');
            $t->string('client_id', 64)->nullable()->comment('idempotency key: a replayed POST is the same meal');
            $t->text('note')->nullable();
            $t->text('question')->nullable()->comment('needs_input: what only the user can answer');
            $t->timestampTz('parsed_at')->nullable();
            $t->string('parsed_by', 32)->nullable();
            $t->boolean('corrected_by_athlete')->default(false);
            $t->unsignedBigInteger('recipe_id')->nullable()->comment('a logged recipe serving');
            $t->double('recipe_servings')->nullable();
            $t->integer('recipe_version')->nullable();
            $t->jsonb('recipe_per_serving')->nullable()->comment('frozen {kcal, protein_g, carb_g, fat_g, ethanol_g}');
            $t->unsignedBigInteger('meal_plan_entry_id')->nullable();
            $t->boolean('plan_match')->nullable()->comment('true = ate what was planned, false = a swap');
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'client_id']);
            $t->index(['user_id', 'local_date']);
            $t->index(['user_id', 'status']);
            $this->sameUser($t, 'recipe_id', 'recipes', 'set null');
            $this->sameUser($t, 'meal_plan_entry_id', 'meal_plan_entries', 'set null');
        });

        Schema::create('meal_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('meal_id');
            $t->smallInteger('position')->default(0);
            $t->string('name');
            $t->foreignId('food_id')->nullable()->constrained('foods')->nullOnDelete();
            $t->string('food_key', 128)->nullable();
            $t->unsignedBigInteger('recipe_id')->nullable();
            $t->double('qty')->nullable();
            $t->string('unit', 64)->nullable();
            $t->double('grams')->nullable();
            $t->double('servings')->nullable()->comment('recipe items');
            $t->double('kcal')->comment('frozen at log time');
            $t->double('protein_g')->nullable();
            $t->double('carb_g')->nullable();
            $t->double('fat_g')->nullable();
            $t->double('fiber_g')->nullable();
            $t->double('sugar_g')->nullable();
            $t->double('ethanol_g')->nullable();
            $t->string('basis', 16)->nullable();
            $t->string('confidence', 8)->nullable();
            $t->text('assumption')->nullable();
            $t->jsonb('energy_check')->nullable();
            $t->text('line')->nullable();
            $t->timestamps();
            $t->index(['meal_id', 'position']);
            $t->index(['user_id', 'food_id']);
            $this->sameUser($t, 'meal_id', 'meals');
            $this->sameUser($t, 'recipe_id', 'recipes', 'set null');
        });

        Schema::create('photos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->nullableMorphs('photoable');
            $t->string('kind', 16)->comment('meal | recipe | food_label | strength');
            $t->string('path')->comment('server-minted, relative to the user photo store (food/<name>)');
            $t->string('mime', 32);
            $t->integer('bytes')->nullable();
            $t->integer('width')->nullable();
            $t->integer('height')->nullable();
            $t->char('sha256', 64)->nullable();
            $t->smallInteger('position')->default(0);
            $t->date('taken_on')->nullable();
            $t->timestamps();
            // per user: the path is relative to its owner's folder, so two users may hold the
            // same name (a global key would fail the second one and tell them the first has it)
            $t->unique(['user_id', 'path']);
            $t->index(['user_id', 'kind']);
        });

        $this->check('meals', 'slot', "slot in ('dorucak', 'rucak', 'uzina', 'vecera')");
        $this->check('meals', 'status', "status in ('pending', 'parsed', 'needs_input')");
        $this->check('meals', 'source', "source in ('app', 'ai', 'manual', 'import')");
        $this->check('meal_items', 'basis', "basis in ('pantry', 'recipe', 'athlete', 'label', 'web', 'estimate')");
        $this->check('meal_items', 'confidence', "confidence in ('high', 'medium', 'low')");
        $this->check('meal_items', 'amounts', 'kcal >= 0 and grams >= 0 and servings > 0');
        $this->check('photos', 'kind', "kind in ('meal', 'recipe', 'food_label', 'strength')");
        $this->check('photos', 'mime', "mime in ('image/jpeg', 'image/png', 'image/webp')");
        // one folder and one plain file name: nothing a reader joins to the owner's folder can
        // walk out of it (PhotoStore::PATH says the same)
        $this->check('photos', 'path', "path ~ '^(food|strength|recipe|label)/[0-9A-Za-z][0-9A-Za-z._-]*$' and path !~ '[.][.]'");
    }

    public function down(): void
    {
        Schema::dropIfExists('photos');
        Schema::dropIfExists('meal_items');
        Schema::dropIfExists('meals');
    }

    /** (column, user_id) -> parent (id, user_id): the referenced row belongs to the same user. */
    private function sameUser(Blueprint $t, string $column, string $parent, string $onDelete = 'cascade'): void
    {
        $t->foreign([$column, 'user_id'], "{$t->getTable()}_{$column}_same_user_fk")
            ->references(['id', 'user_id'])->on($parent)
            ->onDelete($onDelete === 'set null' ? "set null ({$column})" : $onDelete);
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
