<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the manual set logger's writes need: idempotency keys, row versions and the per-side set.
 *
 * - client_id on every row a phone creates (session exercises, sets, maxes, book entries;
 *   sessions have one already): a uuid the device mints, unique per user, so an offline outbox
 *   that repeats a create gets the row it made the first time instead of a second one.
 * - version on those rows and on sessions: an integer the server raises on every change. A write
 *   that names an older version is refused (409), never applied over a change it has not seen.
 * - strength_sets.per_side: one set done on each side in turn ("2 x" before a one-leg movement:
 *   left then right is ONE set); reps are per side and weight_kg is the total of both hands.
 *
 * Additive only (nullable columns or columns with a default): no row changes meaning.
 */
return new class extends Migration
{
    /** Tables that gain a client_id (sessions have one already). */
    private const CLIENT_IDS = ['strength_session_exercises', 'strength_sets', 'strength_maxes', 'user_exercises'];

    /** Tables whose rows carry a version. */
    private const VERSIONED = ['strength_sessions', 'strength_session_exercises', 'strength_sets', 'strength_maxes', 'user_exercises'];

    public function up(): void
    {
        foreach (self::CLIENT_IDS as $table) {
            if (! Schema::hasColumn($table, 'client_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('client_id', 64)->nullable()->comment('idempotency key from the device');
                    $t->unique(['user_id', 'client_id']);
                });
            }
        }
        foreach (self::VERSIONED as $table) {
            if (! Schema::hasColumn($table, 'version')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->integer('version')->default(1)->comment('raised on every change; a stale write is a 409');
                });
            }
        }
        if (! Schema::hasColumn('strength_sets', 'per_side')) {
            Schema::table('strength_sets', function (Blueprint $t) {
                $t->boolean('per_side')->default(false)
                    ->comment('one set on each side in turn: reps per side, weight_kg the total');
            });
        }
        DB::statement('alter table strength_sessions add constraint strength_sessions_version_check check (version >= 1)');
    }

    public function down(): void
    {
        DB::statement('alter table strength_sessions drop constraint if exists strength_sessions_version_check');
        if (Schema::hasColumn('strength_sets', 'per_side')) {
            Schema::table('strength_sets', fn (Blueprint $t) => $t->dropColumn('per_side'));
        }
        foreach (self::VERSIONED as $table) {
            if (Schema::hasColumn($table, 'version')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('version'));
            }
        }
        foreach (self::CLIENT_IDS as $table) {
            if (Schema::hasColumn($table, 'client_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropUnique(['user_id', 'client_id']);
                    $t->dropColumn('client_id');
                });
            }
        }
    }
};
