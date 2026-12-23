<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Activities and everything derived from them. Raw Strava JSON on disk is the source of truth
 * (raw_path); every table here can be rebuilt from it without touching the Strava API.
 *
 * Missing is not zero: every measurement is nullable, and Strava's 0.0 distance/elevation on gym
 * and treadmill sessions is stored as null. SI units: m, s, m/s, kJ, kcal.
 *
 * Child rows carry user_id and reference their parent through (parent_id, user_id), so a row can
 * never point at another user's activity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->bigInteger('strava_id')->nullable()->comment('null for an activity not from Strava');
            $t->string('source', 16)->default('strava');
            $t->text('name')->nullable();
            $t->text('description')->nullable();
            $t->string('sport_type', 48)->comment('Strava sport_type, verbatim');
            $t->smallInteger('workout_type')->nullable()->comment('Strava: 0 default, 1 race, 2 long run, 3 workout; null = default');
            $t->timestampTz('start_utc');
            $t->dateTime('start_local')->comment('wall-clock time where the activity happened');
            $t->date('local_date');
            $t->string('timezone', 64)->nullable()->comment('IANA zone of the activity');
            $t->integer('utc_offset_s')->nullable();
            $t->double('distance_m')->nullable();
            $t->integer('moving_time_s')->nullable();
            $t->integer('elapsed_time_s')->nullable();
            $t->double('elevation_gain_m')->nullable()->comment('Strava total_elevation_gain');
            $t->double('elevation_loss_m')->nullable()->comment('only when the source reports it; computed descent is activity_metrics.elevation_loss_m');
            $t->double('elev_high_m')->nullable();
            $t->double('elev_low_m')->nullable();
            $t->double('avg_speed_mps')->nullable();
            $t->double('max_speed_mps')->nullable();
            $t->double('avg_hr')->nullable();
            $t->double('max_hr')->nullable();
            $t->boolean('has_heartrate')->nullable();
            $t->double('avg_cadence')->nullable()->comment('as Strava reports it (per leg for runs)');
            $t->double('avg_watts')->nullable();
            $t->double('weighted_avg_watts')->nullable();
            $t->boolean('device_watts')->nullable();
            $t->double('kilojoules')->nullable();
            $t->double('calories')->nullable()->comment('kcal, the device estimate');
            $t->double('suffer_score')->nullable();
            $t->double('perceived_exertion')->nullable()->comment('Strava RPE; the app RPE is session_rpes');
            $t->boolean('has_gps')->nullable();
            $t->boolean('trainer')->nullable();
            $t->boolean('commute')->nullable();
            $t->boolean('manual')->nullable();
            $t->boolean('is_private')->nullable();
            $t->string('visibility', 32)->nullable();
            $t->string('device_name')->nullable();
            $t->string('external_id')->nullable();
            $t->bigInteger('upload_id')->nullable();
            $t->smallInteger('pr_count')->nullable();
            $t->smallInteger('achievement_count')->nullable();
            $t->text('summary_polyline')->nullable();
            $t->string('raw_path')->nullable()->comment('relative to the raw store');
            $t->char('raw_sha256', 64)->nullable();
            $t->timestampTz('summary_synced_at')->nullable();
            $t->timestampTz('detail_synced_at')->nullable();
            $t->timestampTz('streams_synced_at')->nullable();
            $t->boolean('streams_available')->nullable();
            $t->timestampTz('derived_at')->nullable();
            $t->timestamps();
            $t->softDeletesTz();

            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'strava_id']);
            $t->index(['user_id', 'local_date']);
            $t->index(['user_id', 'sport_type', 'local_date']);
            $t->index(['user_id', 'start_utc']);
        });

        Schema::create('activity_streams', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id')->unique();
            $t->string('path')->comment('.json.gz relative to the raw store');
            $t->jsonb('keys')->default('[]')->comment('stream keys present: time, distance, heartrate, ...');
            $t->integer('sample_count')->nullable();
            $t->boolean('is_empty')->default(false)->comment('Strava answered with no streams');
            $t->integer('bytes')->nullable();
            $t->char('sha256', 64)->nullable();
            $t->timestampTz('fetched_at')->nullable();
            $t->timestamps();
            $this->sameUser($t, 'activity_id', 'activities');
        });

        Schema::create('laps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id');
            $t->integer('lap_index');
            $t->bigInteger('strava_lap_id')->nullable();
            $t->string('name')->nullable();
            $t->integer('split')->nullable();
            $t->dateTime('start_local')->nullable();
            $t->double('distance_m')->nullable();
            $t->integer('elapsed_time_s')->nullable();
            $t->integer('moving_time_s')->nullable();
            $t->double('avg_speed_mps')->nullable();
            $t->double('max_speed_mps')->nullable();
            $t->double('avg_hr')->nullable();
            $t->double('max_hr')->nullable();
            $t->double('avg_cadence')->nullable();
            $t->double('avg_watts')->nullable();
            $t->double('elevation_gain_m')->nullable();
            $t->integer('start_index')->nullable();
            $t->integer('end_index')->nullable();
            $t->smallInteger('pace_zone')->nullable();
            $t->timestamps();
            $t->unique(['activity_id', 'lap_index']);
            $this->sameUser($t, 'activity_id', 'activities');
        });

        // Per-kilometre splits (Strava splits_metric).
        Schema::create('splits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id');
            $t->integer('split_index');
            $t->double('distance_m')->nullable();
            $t->integer('elapsed_time_s')->nullable();
            $t->integer('moving_time_s')->nullable();
            $t->double('elevation_difference_m')->nullable();
            $t->double('avg_speed_mps')->nullable();
            $t->double('avg_gap_speed_mps')->nullable();
            $t->double('avg_hr')->nullable();
            $t->smallInteger('pace_zone')->nullable();
            $t->timestamps();
            $t->unique(['activity_id', 'split_index']);
            $this->sameUser($t, 'activity_id', 'activities');
        });

        // Only enriched (detail-synced) activities have them; bests are limited by detail_synced_at.
        Schema::create('best_efforts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id');
            $t->integer('effort_index');
            $t->bigInteger('strava_effort_id')->nullable();
            $t->string('name', 64);
            $t->double('distance_m')->nullable();
            $t->integer('elapsed_time_s')->nullable();
            $t->integer('moving_time_s')->nullable();
            $t->smallInteger('pr_rank')->nullable();
            $t->integer('start_index')->nullable();
            $t->integer('end_index')->nullable();
            $t->dateTime('start_local')->nullable();
            $t->timestamps();
            $t->unique(['activity_id', 'effort_index']);
            $t->index(['user_id', 'name', 'elapsed_time_s']);
            $this->sameUser($t, 'activity_id', 'activities');
        });

        // Per-activity metrics computed locally from the streams (mp:derive). Disposable.
        Schema::create('activity_metrics', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id')->unique();
            $t->double('gap_avg_speed_mps')->nullable()->comment('grade-adjusted average speed');
            $t->double('gap_distance_m')->nullable()->comment('flat-equivalent distance');
            $t->double('ngp_speed_mps')->nullable()->comment('normalized graded pace, as a speed');
            $t->double('normalized_grade_pct')->nullable();
            $t->double('decoupling_pct')->nullable()->comment('second half vs first half pace:HR drift');
            $t->double('efficiency_factor')->nullable()->comment('GAP speed per heartbeat');
            $t->double('hr_reserve_avg_pct')->nullable();
            $t->double('rtss')->nullable();
            $t->double('hrtss')->nullable();
            $t->double('trimp')->nullable();
            $t->double('intensity_factor')->nullable();
            $t->double('load')->nullable()->comment('the one number CTL/ATL/TSB use');
            $t->string('load_source', 16)->default('none');
            $t->double('vam_m_per_h')->nullable();
            $t->double('elevation_gain_computed_m')->nullable()->comment('our own gain, to check Strava against');
            $t->double('elevation_loss_m')->nullable()->comment('descent; Strava never reports it');
            $t->double('hr_sample_s')->nullable();
            $t->double('moving_sample_s')->nullable();
            $t->smallInteger('formula_version')->nullable();
            $t->timestampTz('computed_at')->nullable();
            $t->timestamps();
            $this->sameUser($t, 'activity_id', 'activities');
        });

        Schema::create('activity_zone_times', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id');
            $t->string('model', 8)->comment('hr | pace | gap');
            $t->smallInteger('zone_index');
            $t->string('zone_name', 16)->nullable();
            $t->double('seconds');
            $t->timestamps();
            $t->unique(['activity_id', 'model', 'zone_index']);
            $this->sameUser($t, 'activity_id', 'activities');
        });

        // The route reduced once (derive), for the map and the card shape. Never filled on a read.
        Schema::create('activity_tracks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('activity_id')->unique();
            $t->string('source', 16)->nullable()->comment('stream | polyline');
            $t->jsonb('track')->nullable()->comment('[[lat, lon], ...] real coordinates, simplified');
            $t->integer('points')->nullable();
            $t->jsonb('bounds')->nullable()->comment('[west, south, east, north]');
            $t->jsonb('shape')->nullable()->comment('flat [x0, y0, x1, y1, ...] in a 0..1000 box, y flipped');
            $t->integer('shape_points')->nullable();
            $t->jsonb('shape_breaks')->nullable()->comment('indices where the pen lifts');
            $t->double('shape_aspect')->nullable();
            $t->double('span_m')->nullable()->comment('ground width of the box');
            $t->timestampTz('computed_at')->nullable();
            $t->timestamps();
            $this->sameUser($t, 'activity_id', 'activities');
        });

        // One row per calendar day (gaps filled by derive). A day without training has load 0.
        Schema::create('daily_loads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('local_date');
            $t->double('load')->default(0);
            $t->smallInteger('activity_count')->default(0);
            $t->smallInteger('unloaded_count')->default(0)->comment('activities that day with no computable load: the load is a floor');
            $t->double('ctl')->nullable();
            $t->double('atl')->nullable();
            $t->double('tsb')->nullable();
            $t->double('acwr')->nullable();
            $t->double('ramp_pct')->nullable();
            $t->double('monotony')->nullable();
            $t->double('strain')->nullable();
            $t->timestampTz('computed_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'local_date']);
        });

        Schema::create('races', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('slug', 96);
            $t->string('name');
            $t->date('local_date');
            $t->time('start_time')->nullable();
            $t->string('sport_type', 48)->nullable();
            $t->string('format', 16)->nullable()->comment('null = a normal race; backyard = last one standing, no predictable finish');
            $t->double('distance_m')->nullable();
            $t->double('elevation_gain_m')->nullable();
            $t->double('lap_distance_m')->nullable();
            $t->integer('goal_laps')->nullable();
            $t->integer('goal_time_s')->nullable();
            $t->text('goal_note')->nullable();
            $t->string('priority', 1)->nullable();
            $t->string('status', 16)->default('planned');
            $t->unsignedBigInteger('activity_id')->nullable()->comment('the result, once run');
            $t->bigInteger('strava_activity_id')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'slug']);
            $t->index(['user_id', 'local_date']);
            $this->sameUser($t, 'activity_id', 'activities', 'set null');
        });

        $this->check('activities', 'source', "source in ('strava', 'manual')");
        $this->check('activities', 'workout_type', 'workout_type between 0 and 99');
        $this->check('activities', 'positive', 'distance_m > 0 and moving_time_s >= 0 and elapsed_time_s >= 0');
        $this->check('activity_metrics', 'load_source', "load_source in ('none', 'hrtss', 'rtss', 'duration', 'srpe')");
        $this->check('activity_zone_times', 'model', "model in ('hr', 'pace', 'gap')");
        $this->check('activity_zone_times', 'seconds', 'seconds >= 0');
        $this->check('activity_tracks', 'source', "source in ('stream', 'polyline')");
        $this->check('races', 'priority', "priority in ('A', 'B', 'C')");
        $this->check('races', 'status', "status in ('planned', 'done', 'dnf', 'dns', 'cancelled')");
        $this->check('races', 'format', "format in ('backyard')");
    }

    public function down(): void
    {
        foreach (['races', 'daily_loads', 'activity_tracks', 'activity_zone_times', 'activity_metrics',
            'best_efforts', 'splits', 'laps', 'activity_streams', 'activities'] as $table) {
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
