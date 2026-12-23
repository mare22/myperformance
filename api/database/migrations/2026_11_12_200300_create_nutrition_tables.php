<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The pantry: composition per 100 g (foods) and unit -> grams (food_portions) are separate tables,
 * because the error in a portion and the error in a composition behave differently. A food with
 * user_id null is the shared catalogue; a user's own food shadows nothing and is seen only by them.
 *
 * Source rank athlete (3) > label (2) > web (1) > estimate (0): a weaker source never overwrites a
 * stronger one. source_rank is generated from source so a query can compare them.
 *
 * Recipes are templates with no stock: the sentence is verbatim, items keep their line.
 */
return new class extends Migration
{
    private const RANK = "case source when 'athlete' then 3 when 'label' then 2 when 'web' then 1 else 0 end";

    public function up(): void
    {
        Schema::create('foods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete()->comment('null = shared catalogue');
            $t->string('key', 128)->comment('slug; exact-match name resolution');
            $t->string('name');
            $t->string('brand')->nullable();
            $t->string('barcode', 32)->nullable();
            $t->double('kcal')->comment('per 100 g');
            $t->double('protein_g')->nullable()->comment('per 100 g');
            $t->double('carb_g')->nullable()->comment('per 100 g');
            $t->double('fat_g')->nullable()->comment('per 100 g');
            $t->double('saturated_fat_g')->nullable()->comment('per 100 g');
            $t->double('fiber_g')->nullable()->comment('per 100 g');
            $t->double('sugar_g')->nullable()->comment('per 100 g');
            $t->double('salt_g')->nullable()->comment('per 100 g');
            $t->double('ethanol_g')->nullable()->comment('per 100 g; tracked beside the macros, never inside them');
            $t->string('source', 16)->default('web');
            $t->smallInteger('source_rank')->storedAs(self::RANK);
            $t->text('source_note')->nullable();
            $t->jsonb('aliases')->default('[]');
            $t->jsonb('energy_check')->nullable()->comment('stated vs Atwater-implied kcal');
            $t->timestampTz('archived_at')->nullable();
            $t->timestamps();
            $t->index('barcode');
        });
        DB::statement('create unique index foods_user_key_unique on foods (user_id, key) where user_id is not null');
        DB::statement('create unique index foods_shared_key_unique on foods (key) where user_id is null');

        Schema::create('food_portions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete()->comment('null = shared');
            // restrict, not cascade: deleting a shared food must never erase another user's
            // portion on it (retire it with archived_at instead); an own food's portions go first
            $t->foreignId('food_id')->constrained('foods')->restrictOnDelete();
            $t->string('unit', 64)->comment('lower case: kriska, kasika, porcija, ...');
            $t->double('grams');
            $t->string('source', 16)->default('estimate');
            $t->smallInteger('source_rank')->storedAs(self::RANK);
            $t->text('note')->nullable();
            $t->timestamps();
        });
        DB::statement('create unique index food_portions_user_unique on food_portions (user_id, food_id, unit) where user_id is not null');
        DB::statement('create unique index food_portions_shared_unique on food_portions (food_id, unit) where user_id is null');

        Schema::create('recipes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('key', 128);
            $t->string('name');
            $t->text('sentence')->nullable()->comment('the ingredient lines as written, verbatim');
            $t->double('servings')->nullable();
            $t->double('cooked_g')->nullable()->comment('mass of the whole pot once cooked; per-100 g exists only with it');
            $t->string('status', 16)->default('pending');
            $t->integer('version')->default(1)->comment('bumped when the cost per serving changes');
            $t->text('note')->nullable();
            $t->jsonb('unresolved')->nullable()->comment('lines that could not be costed');
            $t->timestampTz('parsed_at')->nullable();
            $t->string('parsed_by', 32)->nullable();
            $t->boolean('corrected_by_athlete')->default(false);
            $t->timestampTz('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'key']);
        });

        Schema::create('recipe_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('recipe_id');
            $t->smallInteger('position')->default(0);
            $t->text('line')->comment('the ingredient line, verbatim; edits merge by line');
            $t->string('name')->nullable();
            $t->foreignId('food_id')->nullable()->constrained('foods')->nullOnDelete();
            $t->string('food_key', 128)->nullable();
            $t->double('qty')->nullable();
            $t->string('unit', 64)->nullable();
            $t->double('grams')->nullable();
            $t->double('kcal')->nullable();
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
            $t->timestamps();
            $t->index(['recipe_id', 'position']);
            $t->foreign(['recipe_id', 'user_id'], 'recipe_items_recipe_id_same_user_fk')
                ->references(['id', 'user_id'])->on('recipes')->cascadeOnDelete();
        });

        // The daily goal, versioned. base_kcal is the athlete's own number and outranks any estimate.
        Schema::create('nutrition_goals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('valid_from');
            $t->integer('base_kcal')->nullable()->comment('null = estimate it (Mifflin-St Jeor x activity_factor) and say so');
            $t->double('activity_factor')->default(1.4);
            $t->integer('adjustment_kcal')->default(0)->comment('the only deficit knob; 0 = maintenance');
            $t->string('macro_mode', 16)->default('g_per_kg');
            $t->double('protein_g_per_kg')->nullable();
            $t->double('fat_g_per_kg')->nullable();
            $t->smallInteger('protein_pct')->nullable();
            $t->smallInteger('fat_pct')->nullable();
            $t->smallInteger('carb_pct')->nullable();
            $t->string('training_credit', 16)->default('same_day');
            $t->double('training_credit_pct')->default(1.0);
            $t->boolean('net_of_resting')->default(true);
            $t->date('held_until')->nullable()->comment('a deficit planned to end by this date');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'valid_from']);
        });

        $sources = "('athlete', 'label', 'web', 'estimate')";
        $this->check('foods', 'source', "source in {$sources}");
        $this->check('foods', 'kcal', 'kcal >= 0 and kcal <= 950');
        $this->check('foods', 'macros', 'protein_g between 0 and 100 and carb_g between 0 and 100 and fat_g between 0 and 100');
        $this->check('food_portions', 'source', "source in {$sources}");
        $this->check('food_portions', 'grams', 'grams > 0');
        $this->check('recipes', 'status', "status in ('pending', 'parsed', 'needs_input')");
        $this->check('recipes', 'amounts', 'servings > 0 and cooked_g > 0');
        $this->check('recipe_items', 'basis', "basis in ('pantry', 'recipe', 'athlete', 'label', 'web', 'estimate')");
        $this->check('recipe_items', 'confidence', "confidence in ('high', 'medium', 'low')");
        $this->check('nutrition_goals', 'macro_mode', "macro_mode in ('g_per_kg', 'percent')");
        $this->check('nutrition_goals', 'training_credit', "training_credit in ('same_day', 'trailing_7', 'none')");
    }

    public function down(): void
    {
        Schema::dropIfExists('nutrition_goals');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('food_portions');
        Schema::dropIfExists('foods');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
