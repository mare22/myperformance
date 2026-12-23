<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the writes of the plan, the season and the wellness screens need: idempotency
 * keys, row versions, what a hand edit of a plan session keeps, and the life events of the season.
 *
 * - plan_sessions: client_id (a session added by hand or by an accepted proposal), version (a
 *   write naming an older version is a 409), planned_date (the date the plan first gave a session
 *   that was moved by hand: "moved" is measured from it), skip_note (the athlete's words beside a
 *   skip reason), note (the athlete's own note on a session; the prescription stays the plan's)
 *   and edited_at (when a hand edit last touched the row).
 * - wellness_checkins and session_rpes: version (one row per day / per activity, so the date or
 *   the activity is the idempotency key and no client_id is needed).
 * - journal_entries: client_id and version.
 * - life_events: the season's non-training dates (a wedding, a trip, a work week): a date or a
 *   range, a title, a kind, a note. Owned like every user table: user scope, the user_id
 *   immutable trigger, per-user unique keys.
 *
 * Additive only (nullable columns or columns with a default): no row changes meaning.
 */
return new class extends Migration
{
    /** Tables that gain a client_id. */
    private const CLIENT_IDS = ['plan_sessions', 'journal_entries'];

    /** Tables whose rows carry a version. */
    private const VERSIONED = ['plan_sessions', 'wellness_checkins', 'session_rpes', 'journal_entries'];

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
                DB::statement("alter table {$table} add constraint {$table}_version_check check (version >= 1)");
            }
        }

        Schema::table('plan_sessions', function (Blueprint $t) {
            if (! Schema::hasColumn('plan_sessions', 'planned_date')) {
                $t->date('planned_date')->nullable()->comment('the date first planned, when moved by hand');
            }
            if (! Schema::hasColumn('plan_sessions', 'skip_note')) {
                $t->text('skip_note')->nullable()->comment("the athlete's words beside the skip reason");
            }
            if (! Schema::hasColumn('plan_sessions', 'note')) {
                $t->text('note')->nullable()->comment("the athlete's own note; the prescription stays the plan's");
            }
            if (! Schema::hasColumn('plan_sessions', 'edited_at')) {
                $t->timestampTz('edited_at')->nullable()->comment('the last hand edit (a file import replaces it)');
            }
        });

        Schema::create('life_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('client_id', 64)->nullable()->comment('idempotency key from the device');
            $t->date('local_date');
            $t->date('end_date')->nullable()->comment('a range: the last day (inclusive)');
            $t->string('title', 120);
            $t->string('kind', 16)->default('event');
            $t->text('note')->nullable();
            $t->integer('version')->default(1);
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->unique(['user_id', 'client_id']);
            $t->index(['user_id', 'local_date']);
        });
        DB::statement("alter table life_events add constraint life_events_kind_check check (kind in ('travel', 'event', 'work', 'other'))");
        DB::statement('alter table life_events add constraint life_events_dates_check check (end_date >= local_date)');
        DB::statement('alter table life_events add constraint life_events_version_check check (version >= 1)');
        DB::unprepared('create trigger life_events_user_id_immutable before update of user_id on life_events '
            .'for each row execute function mp_user_id_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('life_events');
        Schema::table('plan_sessions', function (Blueprint $t) {
            foreach (['planned_date', 'skip_note', 'note', 'edited_at'] as $column) {
                if (Schema::hasColumn('plan_sessions', $column)) {
                    $t->dropColumn($column);
                }
            }
        });
        foreach (self::VERSIONED as $table) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_version_check");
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
