<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A week of eating: days (context per date), staples
 * (fixed meals with the exact sentence), cookings (a pot: date, portions, fridge days) and
 * entries (which slot of which day eats what, from where). The prose stays Markdown.
 *
 * An entry's key is `<date>:<slot>:<n>`; logged meals point at entries, so a day that is over is
 * never rewritten. Skipping is the only stored mark (skipped_at): eaten and swapped are a meal on
 * file pointing at the entry. Status is counts only - never a percentage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('week_start');
            $t->date('week_end');
            $t->string('title')->nullable();
            $t->text('lede')->nullable()->comment('the purpose line');
            $t->string('status', 16)->default('active');
            $t->jsonb('days')->nullable()->comment('{"YYYY-MM-DD": "context", ...}');
            $t->jsonb('sections')->nullable()->comment('prose sections [{title, md}], never parsed');
            $t->text('source_md')->nullable()->comment('the plan file verbatim, when it came from one');
            $t->jsonb('parse_errors')->nullable();
            $t->jsonb('parse_warnings')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'week_start']);
        });

        Schema::create('meal_plan_staples', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('meal_plan_id');
            $t->string('key', 64);
            $t->string('name');
            $t->text('sentence')->nullable()->comment('exactly what gets logged when it is eaten');
            $t->integer('kcal')->nullable();
            $t->integer('kcal_min')->nullable();
            $t->integer('kcal_max')->nullable();
            $t->boolean('kcal_estimate')->default(false);
            $t->smallInteger('position')->default(0);
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['meal_plan_id', 'key']);
            $this->sameUser($t, 'meal_plan_id', 'meal_plans');
        });

        Schema::create('meal_plan_cookings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('meal_plan_id');
            $t->string('key', 64);
            $t->string('name');
            $t->date('local_date')->comment('the day the pot is made');
            $t->double('servings');
            $t->smallInteger('fridge_days')->nullable()->comment('a portion eaten later than this must be frozen');
            $t->unsignedBigInteger('recipe_id')->nullable();
            $t->string('recipe_key', 128)->nullable()->comment('as written, when no recipe matched');
            $t->jsonb('labels')->nullable();
            $t->smallInteger('position')->default(0);
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['meal_plan_id', 'key']);
            $this->sameUser($t, 'meal_plan_id', 'meal_plans');
            $this->sameUser($t, 'recipe_id', 'recipes', 'set null');
        });

        Schema::create('meal_plan_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('meal_plan_id');
            $t->string('entry_key', 32)->comment('<date>:<slot>:<n>, stable once a meal points at it');
            $t->date('local_date');
            $t->string('slot', 8);
            $t->smallInteger('n')->default(1);
            $t->string('title');
            $t->text('info')->nullable();
            $t->string('source_kind', 8)->comment('cook | staple | recipe | out | free');
            $t->string('source_key', 128)->nullable();
            $t->unsignedBigInteger('meal_plan_cooking_id')->nullable();
            $t->unsignedBigInteger('meal_plan_staple_id')->nullable();
            $t->unsignedBigInteger('recipe_id')->nullable();
            $t->text('sentence')->nullable()->comment('a free-form dish, in words');
            $t->integer('kcal')->nullable()->comment('null with a dash: the author declined to cost it');
            $t->integer('kcal_min')->nullable();
            $t->integer('kcal_max')->nullable();
            $t->boolean('kcal_estimate')->default(false);
            $t->double('servings')->default(1);
            $t->boolean('frozen')->default(false);
            $t->time('time')->nullable();
            $t->smallInteger('drinks')->nullable();
            $t->jsonb('labels')->nullable();
            $t->timestampTz('skipped_at')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'entry_key']);
            $t->index(['meal_plan_id', 'local_date']);
            $this->sameUser($t, 'meal_plan_id', 'meal_plans');
            $this->sameUser($t, 'meal_plan_cooking_id', 'meal_plan_cookings', 'set null');
            $this->sameUser($t, 'meal_plan_staple_id', 'meal_plan_staples', 'set null');
            $this->sameUser($t, 'recipe_id', 'recipes', 'set null');
        });

        // Context for the next plan ("busy week"), kept after use under the plan that read it.
        Schema::create('meal_plan_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('client_id', 64)->nullable()->comment('idempotency key from the device');
            $t->text('text');
            $t->date('used_in_week')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'client_id']);
        });

        // A dish wanted next week: a recipe from the book, or a sentence.
        Schema::create('meal_plan_wishes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('client_id', 64)->nullable();
            $t->text('text');
            $t->unsignedBigInteger('recipe_id')->nullable();
            $t->double('servings')->default(1);
            $t->date('used_in_week')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'client_id']);
            $this->sameUser($t, 'recipe_id', 'recipes', 'set null');
        });

        Schema::create('shopping_list_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('meal_plan_id')->nullable();
            $t->string('name');
            $t->double('quantity')->nullable();
            $t->string('unit', 32)->nullable();
            $t->foreignId('food_id')->nullable()->constrained('foods')->nullOnDelete();
            $t->string('category', 64)->nullable();
            $t->text('note')->nullable();
            $t->smallInteger('position')->default(0);
            $t->timestampTz('checked_at')->nullable();
            $t->string('source', 8)->default('manual');
            $t->timestamps();
            $t->index(['user_id', 'meal_plan_id']);
            $this->sameUser($t, 'meal_plan_id', 'meal_plans');
        });

        $slots = "('dorucak', 'rucak', 'uzina', 'vecera')";
        $this->check('meal_plans', 'status', "status in ('active')");
        $this->check('meal_plans', 'week', 'week_end >= week_start');
        $this->check('meal_plan_cookings', 'servings', 'servings > 0 and fridge_days >= 0');
        $this->check('meal_plan_entries', 'slot', "slot in {$slots}");
        $this->check('meal_plan_entries', 'source_kind', "source_kind in ('cook', 'staple', 'recipe', 'out', 'free')");
        $this->check('meal_plan_entries', 'servings', 'servings > 0 and drinks >= 0 and n >= 1');
        $this->check('meal_plan_wishes', 'servings', 'servings > 0 and servings <= 20');
        $this->check('shopping_list_items', 'source', "source in ('plan', 'manual')");
    }

    public function down(): void
    {
        foreach (['shopping_list_items', 'meal_plan_wishes', 'meal_plan_notes', 'meal_plan_entries',
            'meal_plan_cookings', 'meal_plan_staples', 'meal_plans'] as $table) {
            Schema::dropIfExists($table);
        }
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
