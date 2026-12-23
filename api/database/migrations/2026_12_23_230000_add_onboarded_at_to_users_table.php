<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.onboarded_at: when the account finished (or skipped) the first-run setup the app opens
 * with. Null means it has not: the app then starts on that setup instead of on Danas. Nothing in
 * the API is gated on it; it only tells the screen where to start.
 *
 * An account that exists when this runs has been using the app, so it is marked as done at that
 * moment and never sees the setup. Accounts made afterwards start with null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('onboarded_at')->nullable()
                ->comment('when the first-run setup was finished or skipped; null = the app opens on it');
        });

        DB::table('users')->whereNull('onboarded_at')->update(['onboarded_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('onboarded_at');
        });
    }
};
