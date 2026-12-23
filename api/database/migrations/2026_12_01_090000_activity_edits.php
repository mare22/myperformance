<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The athlete's own correction of an indoor session (App\Domain\Training\ActivityEdits): a
 * treadmill's watch guesses the distance and records no climb, the treadmill's display knows both.
 *
 * The edited_* columns are the athlete's words and nothing else writes them; the import (Strava
 * sync) re-applies them over every fresh summary, so name, distance_m, avg_speed_mps and
 * elevation_gain_m always hold the value in force. Strava's own values stay in the raw file, and a
 * cleared edit restores them from there. Null = no correction of that field.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $t) {
            $t->text('edited_name')->nullable()->comment('the athlete\'s name for the session, over Strava\'s');
            $t->double('edited_distance_m')->nullable()->comment('the athlete\'s distance (m), over the watch\'s');
            $t->double('edited_elevation_gain_m')->nullable()->comment('the athlete\'s climb (m), over Strava\'s');
            $t->timestampTz('edited_at')->nullable()->comment('last correction; null when nothing is corrected');
        });
        DB::statement('alter table activities add constraint activities_edited_distance_check check (edited_distance_m is null or (edited_distance_m > 0 and edited_distance_m <= 1000000))');
        DB::statement('alter table activities add constraint activities_edited_climb_check check (edited_elevation_gain_m is null or (edited_elevation_gain_m >= 0 and edited_elevation_gain_m <= 20000))');
    }

    public function down(): void
    {
        DB::statement('alter table activities drop constraint if exists activities_edited_distance_check');
        DB::statement('alter table activities drop constraint if exists activities_edited_climb_check');
        Schema::table('activities', function (Blueprint $t) {
            $t->dropColumn(['edited_name', 'edited_distance_m', 'edited_elevation_gain_m', 'edited_at']);
        });
    }
};
