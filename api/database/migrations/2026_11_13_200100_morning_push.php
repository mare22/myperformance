<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The user's morning notification: opt-in, at a local time in their own time zone, sent at most
 * once a local day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('morning_push_enabled')->default(false);
            $t->string('morning_push_time', 5)->default('07:30')->comment('HH:MM, the user\'s local time');
            $t->date('morning_push_sent_on')->nullable()->comment('the local date of the last morning notification (claimed before sending)');
        });

        DB::statement("alter table users add constraint users_morning_push_time_check check (morning_push_time ~ '^([01][0-9]|2[0-3]):[0-5][0-9]$')");
    }

    public function down(): void
    {
        DB::statement('alter table users drop constraint if exists users_morning_push_time_check');
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['morning_push_enabled', 'morning_push_time', 'morning_push_sent_on']);
        });
    }
};
