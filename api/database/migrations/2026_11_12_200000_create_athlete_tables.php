<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who the athlete is to the analytics: body, heart-rate and pace anchors, zones, the Strava link
 * and the log of imports. Postgres only (check constraints, timestamptz).
 *
 * Zones are explicit bounds, never percentages evaluated at read time, and versioned: a set of
 * rows shares one valid_from, and an activity is judged by the set valid on its local date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('athlete_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->date('birthdate')->nullable();
            $t->smallInteger('birth_year')->nullable()->comment('when only the year is known');
            $t->string('sex', 1)->nullable();
            $t->double('height_cm')->nullable();
            $t->double('weight_kg')->nullable()->comment('the profile weight; daily weights live in wellness_checkins');
            $t->smallInteger('max_hr')->nullable();
            $t->smallInteger('resting_hr')->nullable();
            $t->smallInteger('lthr')->nullable()->comment('lactate-threshold heart rate, bpm');
            $t->string('hr_basis', 32)->nullable();
            $t->text('hr_source_note')->nullable()->comment('where the HR anchors came from, and when');
            $t->double('threshold_pace_s_per_km')->nullable();
            $t->string('pace_basis', 32)->nullable();
            $t->boolean('pace_use_gap')->default(true)->comment('pace zones are judged on grade-adjusted pace');
            $t->text('pace_source_note')->nullable();
            $t->text('about_md')->nullable()->comment('the athlete in prose (## sections), read by the agent');
            $t->integer('about_version')->default(0)->comment('optimistic lock for about_md edits');
            $t->timestamps();
        });

        Schema::create('hr_zones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('valid_from');
            $t->smallInteger('zone_index')->comment('0-based, slowest first');
            $t->string('name', 16);
            $t->string('label')->nullable();
            $t->smallInteger('min_bpm');
            $t->smallInteger('max_bpm')->nullable()->comment('exclusive; null = and above');
            $t->timestamps();
            $t->unique(['user_id', 'valid_from', 'zone_index']);
        });

        Schema::create('pace_zones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('valid_from');
            $t->smallInteger('zone_index')->comment('0-based, slowest first');
            $t->string('name', 16);
            $t->string('label')->nullable();
            $t->double('fast_s_per_km')->nullable()->comment('the faster (smaller) bound; null = no limit');
            $t->double('slow_s_per_km')->nullable()->comment('the slower (larger) bound; null = no limit');
            $t->double('pct_threshold_speed_min')->nullable()->comment('how the bound was derived, for display');
            $t->double('pct_threshold_speed_max')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'valid_from', 'zone_index']);
        });

        // The user's link to Strava: one account each, its tokens encrypted.
        Schema::create('strava_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->bigInteger('strava_athlete_id')->unique();
            $t->text('access_token')->nullable()->comment('encrypted');
            $t->text('refresh_token')->nullable()->comment('encrypted; Strava rotates it on every exchange');
            $t->timestampTz('expires_at')->nullable();
            $t->jsonb('scopes')->default('[]');
            $t->timestampTz('connected_at')->nullable();
            $t->timestampTz('disconnected_at')->nullable();
            $t->timestampTz('last_synced_at')->nullable();
            $t->timestamps();
        });

        // One row per import or sync run: the "freshness" a payload reports comes from here.
        Schema::create('sync_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('source', 16);
            $t->string('mode', 32)->nullable();
            $t->string('status', 16)->default('running');
            $t->timestampTz('started_at');
            $t->timestampTz('finished_at')->nullable();
            $t->jsonb('counts')->nullable()->comment('what was read/written, by kind');
            $t->integer('requests')->nullable()->comment('Strava API requests spent');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'source', 'started_at']);
        });

        $this->check('athlete_profiles', 'sex', "sex in ('M', 'F', 'X')");
        $this->check('athlete_profiles', 'hr', 'max_hr between 100 and 250 and resting_hr between 20 and 120 and lthr between 80 and 240');
        $this->check('hr_zones', 'bounds', 'min_bpm >= 0 and (max_bpm is null or max_bpm > min_bpm)');
        $this->check('pace_zones', 'bounds', 'fast_s_per_km is null or slow_s_per_km is null or slow_s_per_km > fast_s_per_km');
        $this->check('sync_runs', 'source', "source in ('strava', 'import')");
        $this->check('sync_runs', 'status', "status in ('running', 'ok', 'partial', 'failed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('strava_accounts');
        Schema::dropIfExists('pace_zones');
        Schema::dropIfExists('hr_zones');
        Schema::dropIfExists('athlete_profiles');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
