<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Training plans: a Markdown plan with one ```plan fence per week, as rows. Only the
 * fence is structure (date, sport, dose, load, tags, prescription); everything else is prose,
 * carried verbatim and never parsed - conditionals stay prose.
 *
 * A dash is not a zero: load_planned null means the author declined to cost the session, and a
 * ceiling dose has no minimum. Plan against actual is counts, never an adherence percentage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('slug', 128)->comment('the imported file stem, or a minted one');
            $t->string('title');
            $t->date('start_date');
            $t->date('end_date');
            $t->unsignedBigInteger('race_id')->nullable()->comment('the goal race');
            $t->string('status', 16)->default('upcoming');
            $t->smallInteger('plan_format')->nullable();
            $t->jsonb('sections')->nullable()->comment('prose sections [{title, level, md}], verbatim');
            $t->text('source_md')->nullable()->comment('the plan file verbatim, when it came from one');
            $t->jsonb('parse_notes')->nullable()->comment('rows that could not be read, with line numbers');
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'slug']);
            $t->index(['user_id', 'status', 'start_date']);
            $this->sameUser($t, 'race_id', 'races', 'set null');
        });

        Schema::create('plan_weeks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('training_plan_id');
            $t->smallInteger('week_index');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('kind', 16)->nullable();
            $t->double('load_target_min')->nullable();
            $t->double('load_target_max')->nullable();
            $t->string('heading')->nullable();
            $t->text('purpose')->nullable()->comment('the one-line > purpose above the fence');
            $t->text('notes_md')->nullable()->comment("the week's prose, fence removed");
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['training_plan_id', 'week_index']);
            $this->sameUser($t, 'training_plan_id', 'training_plans');
        });

        Schema::create('plan_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('training_plan_id');
            $t->unsignedBigInteger('plan_week_id');
            $t->date('local_date');
            $t->date('end_date')->nullable()->comment('a session spanning days (ISO..ISO)');
            $t->smallInteger('seq')->default(1)->comment('order within its date');
            $t->string('sport_type', 48)->comment('Strava sport_type verbatim, or Rest');
            $t->boolean('is_rest')->default(false);
            $t->string('title')->nullable()->comment('the first sentence of the prescription');
            $t->text('prescription_md')->nullable()->comment('the last column, verbatim');
            $t->string('dose_text', 32)->nullable()->comment('13km, 6-8km, <=8km, 90min, ...');
            $t->double('distance_min_m')->nullable()->comment('null for a ceiling: it has no floor');
            $t->double('distance_max_m')->nullable();
            $t->integer('duration_min_s')->nullable();
            $t->integer('duration_max_s')->nullable();
            $t->boolean('is_ceiling')->default(false);
            $t->double('load_planned')->nullable()->comment('null = declined to cost it (a dash), not 0');
            $t->boolean('load_estimated')->default(false);
            $t->boolean('is_key')->default(false);
            $t->smallInteger('flex_days')->nullable();
            $t->time('start_time')->nullable();
            $t->string('strength', 16)->nullable()->comment('which gym session (strength:A)');
            $t->bigInteger('strava_activity_id')->nullable()->comment('explicit link tag strava:<id>');
            $t->unsignedBigInteger('activity_id')->nullable()->comment('the explicit link, resolved');
            $t->string('skip_reason', 16)->nullable();
            $t->jsonb('labels')->nullable()->comment('the tags as written');
            $t->integer('line')->nullable();
            $t->timestamps();
            $t->unique(['plan_week_id', 'local_date', 'seq']);
            $t->index(['user_id', 'local_date']);
            $this->sameUser($t, 'training_plan_id', 'training_plans');
            $this->sameUser($t, 'plan_week_id', 'plan_weeks');
            $this->sameUser($t, 'activity_id', 'activities', 'set null');
        });

        $this->check('training_plans', 'status', "status in ('draft', 'upcoming', 'active', 'archived')");
        $this->check('training_plans', 'dates', 'end_date >= start_date');
        $this->check('plan_weeks', 'kind', "kind in ('build', 'deload', 'peak', 'taper', 'race', 'recovery', 'ceiling')");
        $this->check('plan_weeks', 'dates', 'end_date >= start_date');
        $this->check('plan_weeks', 'load_target', 'load_target_max >= load_target_min');
        $this->check('plan_sessions', 'skip_reason', "skip_reason in ('travel', 'illness', 'injury', 'work', 'choice', 'weather', 'other')");
        $this->check('plan_sessions', 'dates', 'end_date >= local_date');
        $this->check('plan_sessions', 'flex_days', 'flex_days >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_sessions');
        Schema::dropIfExists('plan_weeks');
        Schema::dropIfExists('training_plans');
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
