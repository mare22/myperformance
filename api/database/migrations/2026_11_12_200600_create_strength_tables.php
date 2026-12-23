<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The gym. Strava says nothing about sets, so a session is a sentence (verbatim) and the parse
 * turns each line into a session exercise with its sets.
 *
 * exercises is the global catalogue (free-exercise-db, Unlicense): identity is its slug, names are
 * English, name_sr is a display gloss that is never resolved. user_exercises is each user's book:
 * their aliases, a catalogue link or a movement of their own.
 *
 * A set's reps, weight_kg, seconds and distance_m are all nullable: a bodyweight or banded set is
 * weight_kg null, never 0. No estimated 1RM is stored anywhere: strength_maxes holds a tested
 * max or a logged single.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exercises', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 128)->unique()->comment('the catalogue id, e.g. Barbell_Deadlift');
            $t->string('name_en');
            $t->string('name_sr')->nullable()->comment('display gloss only');
            $t->jsonb('aliases')->default('[]');
            $t->string('category', 32)->nullable();
            $t->string('equipment', 32)->nullable();
            $t->string('force', 16)->nullable();
            $t->string('level', 16)->nullable();
            $t->string('mechanic', 16)->nullable();
            $t->string('metric', 16)->default('weight_reps');
            $t->string('pattern', 16)->nullable()->comment('from the catalogue fields, never invented');
            $t->jsonb('primary_muscles')->default('[]');
            $t->jsonb('secondary_muscles')->default('[]');
            $t->jsonb('instructions')->nullable();
            $t->string('source', 64)->nullable();
            $t->timestamps();
        });

        Schema::create('user_exercises', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('exercise_id')->nullable()->constrained()->nullOnDelete()->comment('null = a movement not in the catalogue');
            $t->string('key', 128)->comment("the user's slug; exact-match resolution");
            $t->string('name')->comment('preferred name');
            $t->jsonb('aliases')->default('[]');
            $t->string('metric', 16)->default('weight_reps');
            $t->string('pattern', 16)->nullable();
            $t->string('equipment', 32)->nullable();
            $t->jsonb('primary_muscles')->nullable()->comment("null = the catalogue's");
            $t->jsonb('secondary_muscles')->nullable();
            $t->string('source', 16)->default('athlete');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'key']);
        });

        Schema::create('strength_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id')->nullable()->comment('one activity is one session');
            $t->date('local_date');
            $t->time('time')->nullable();
            $t->text('sentence')->comment('verbatim, never edited by a parse');
            $t->string('status', 16)->default('pending');
            $t->string('source', 8)->default('app');
            $t->string('client_id', 64)->nullable();
            $t->text('note')->nullable();
            $t->text('question')->nullable()->comment('needs_input: what only the user can answer');
            $t->jsonb('context')->nullable()->comment('header lines that are not exercises');
            $t->jsonb('unresolved')->nullable();
            $t->boolean('corrected_by_athlete')->default(false);
            $t->timestampTz('parsed_at')->nullable();
            $t->string('parsed_by', 32)->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'activity_id']);
            $t->unique(['user_id', 'client_id']);
            $t->index(['user_id', 'local_date']);
            $this->sameUser($t, 'activity_id', 'activities', 'set null');
        });

        // One line of the sentence, resolved to a movement.
        Schema::create('strength_session_exercises', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('strength_session_id');
            $t->unsignedBigInteger('user_exercise_id')->nullable();
            $t->smallInteger('position')->default(0);
            $t->text('line')->comment('the line, verbatim; a parse merges by line');
            $t->string('name')->nullable();
            $t->string('metric', 16)->nullable();
            $t->string('basis', 16)->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->index(['strength_session_id', 'position']);
            $this->sameUser($t, 'strength_session_id', 'strength_sessions');
            $this->sameUser($t, 'user_exercise_id', 'user_exercises', 'set null');
        });

        Schema::create('strength_sets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('strength_session_id');
            $t->unsignedBigInteger('strength_session_exercise_id');
            $t->unsignedBigInteger('user_exercise_id')->nullable()->comment('copied from the line, for history queries');
            $t->smallInteger('position')->default(0)->comment('order within the session');
            $t->smallInteger('set_index')->default(0)->comment('order within the exercise');
            $t->string('kind', 8)->default('normal');
            $t->integer('reps')->nullable();
            $t->double('weight_kg')->nullable()->comment('null = bodyweight or band, never 0');
            $t->double('seconds')->nullable();
            $t->double('distance_m')->nullable();
            $t->double('rpe')->nullable();
            $t->timestamps();
            $t->index(['strength_session_exercise_id', 'set_index']);
            $t->index(['user_id', 'user_exercise_id']);
            $this->sameUser($t, 'strength_session_id', 'strength_sessions');
            $this->sameUser($t, 'strength_session_exercise_id', 'strength_session_exercises');
            $this->sameUser($t, 'user_exercise_id', 'user_exercises', 'set null');
        });

        Schema::create('strength_maxes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('user_exercise_id');
            $t->date('local_date');
            $t->double('weight_kg');
            $t->smallInteger('reps')->default(1);
            $t->boolean('tested')->default(true)->comment('a tested max, as opposed to a logged single');
            $t->double('body_mass_kg')->nullable();
            $t->string('source', 16)->default('athlete');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'user_exercise_id', 'local_date']);
            $this->sameUser($t, 'user_exercise_id', 'user_exercises');
        });

        $metrics = "('weight_reps', 'reps', 'time', 'distance')";
        $sources = "('athlete', 'photo', 'text', 'estimate')";
        $this->check('exercises', 'metric', "metric in {$metrics}");
        $this->check('user_exercises', 'metric', "metric in {$metrics}");
        $this->check('user_exercises', 'source', "source in {$sources}");
        $this->check('strength_sessions', 'status', "status in ('pending', 'parsed', 'needs_input')");
        $this->check('strength_sessions', 'source', "source in ('app', 'ai', 'manual', 'import')");
        $this->check('strength_session_exercises', 'metric', "metric in {$metrics}");
        $this->check('strength_session_exercises', 'basis', "basis in {$sources}");
        $this->check('strength_sets', 'kind', "kind in ('normal', 'warmup', 'dropset', 'failure')");
        $this->check('strength_sets', 'amounts', 'reps >= 0 and weight_kg > 0 and seconds >= 0 and distance_m >= 0');
        $this->check('strength_sets', 'rpe', 'rpe between 0 and 10');
        $this->check('strength_maxes', 'amounts', 'weight_kg > 0 and reps >= 1');
        $this->check('strength_maxes', 'source', "source in {$sources}");
    }

    public function down(): void
    {
        foreach (['strength_maxes', 'strength_sets', 'strength_session_exercises', 'strength_sessions',
            'user_exercises', 'exercises'] as $table) {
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
