<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The subjective layer. Three shapes, never merged: one check-in per day (recovery, on waking),
 * one RPE per activity (effort, after the session) and the event log (injury, illness, note,
 * weight). Scales are fixed: Likert 1-5 where 5 is always good (soreness included), Borg CR10
 * 0-10 for RPE. An unanswered field is null, never 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wellness_checkins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('local_date');
            $t->integer('sleep_s')->nullable();
            $t->smallInteger('sleep_quality')->nullable();
            $t->smallInteger('fatigue')->nullable();
            $t->smallInteger('soreness')->nullable();
            $t->smallInteger('stress')->nullable();
            $t->smallInteger('mood')->nullable();
            $t->smallInteger('motivation')->nullable();
            $t->smallInteger('resting_hr')->nullable();
            $t->double('hrv_rmssd_ms')->nullable();
            $t->double('weight_kg')->nullable();
            $t->jsonb('flags')->nullable()->comment('{sick, injured, travel, alcohol, altitude, heat}: true, false or absent');
            $t->jsonb('soreness_sites')->nullable()->comment('["calf", ...]');
            $t->text('note')->nullable();
            $t->jsonb('measured_keys')->nullable()->comment('fields a device supplied rather than the athlete');
            $t->timestamps();
            $t->unique(['user_id', 'local_date']);
        });

        Schema::create('session_rpes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id')->unique();
            $t->date('local_date')->nullable();
            $t->smallInteger('rpe')->nullable()->comment('Borg CR10');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'local_date']);
            $t->foreign(['activity_id', 'user_id'], 'session_rpes_activity_id_same_user_fk')
                ->references(['id', 'user_id'])->on('activities')->cascadeOnDelete();
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('local_date');
            $t->string('type', 16);
            $t->string('area', 64)->nullable();
            $t->string('label')->nullable();
            $t->smallInteger('severity')->nullable();
            $t->text('note')->nullable();
            $t->double('value')->nullable()->comment('weight entries: kg');
            $t->boolean('resolved')->default(false);
            $t->date('resolved_on')->nullable();
            $t->boolean('affects_running')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'local_date']);
        });

        foreach (['sleep_quality', 'fatigue', 'soreness', 'stress', 'mood', 'motivation'] as $field) {
            $this->check('wellness_checkins', $field, "{$field} between 1 and 5");
        }
        $this->check('wellness_checkins', 'sleep_s', 'sleep_s > 0 and sleep_s <= 86400');
        $this->check('wellness_checkins', 'resting_hr', 'resting_hr between 20 and 150');
        $this->check('wellness_checkins', 'hrv', 'hrv_rmssd_ms > 0');
        $this->check('wellness_checkins', 'weight', 'weight_kg > 0');
        $this->check('session_rpes', 'rpe', 'rpe between 0 and 10');
        $this->check('journal_entries', 'type', "type in ('injury', 'illness', 'note', 'weight')");
        $this->check('journal_entries', 'severity', 'severity between 1 and 5');
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('session_rpes');
        Schema::dropIfExists('wellness_checkins');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
