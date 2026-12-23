<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.session_epoch: a counter a console reset raises (two-factor, a new temporary password) to
 * end every session the account has open, idle ones included. A session remembers the epoch it
 * signed in under (EndStaleSessions); one from an older epoch is signed out on its next request,
 * so a lost phone's session never comes back to life when the account sets up two-factor again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('session_epoch')->default(0)
                ->comment('raised to end every open session (EndStaleSessions); a session keeps the epoch it signed in under');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('session_epoch');
        });
    }
};
