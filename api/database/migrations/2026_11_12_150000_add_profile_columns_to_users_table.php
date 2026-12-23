<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who the user is to the app: language, time zone and first day of the week. The allowed values
 * are checked by the database as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 8)->default('sr')->after('password');
            $table->string('timezone', 64)->default('UTC')->after('locale');
            $table->string('week_start', 16)->default('monday')->after('timezone');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("alter table users add constraint users_locale_check check (locale in ('sr', 'en'))");
            DB::statement("alter table users add constraint users_week_start_check check (week_start in ('monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('alter table users drop constraint if exists users_locale_check');
            DB::statement('alter table users drop constraint if exists users_week_start_check');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['locale', 'timezone', 'week_start']);
        });
    }
};
