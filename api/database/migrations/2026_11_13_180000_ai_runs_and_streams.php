<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a run needs beyond its ai_jobs row:
 *
 * - ai_jobs.events_seq: the last batch of events mp-agent delivered for the run (its `seq`). The
 *   callback is idempotent by it: a batch at or below it was stored already.
 * - ai_jobs.last_event_at, dispatched_at, cancel_requested_at: what mp:ai-sweep reads to close a
 *   run the worker lost (a timeout, a cancel nobody answered, a queue that never started it).
 * - ai_jobs.error_kind: why a run failed, as a code (auth_failed, rate_limited, budget, timeout,
 *   refused, max_turns, internal, agent_unreachable, budget_exceeded, ai_not_configured, ...).
 * - One Obradi at a time per item: a partial unique key on the item while a run of it is queued
 *   or running, so a second tap (or two devices at once) gets the same run, never a second one.
 * - chat_messages.client_id: a resent message (a retry after a lost answer) is the same message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $t) {
            $t->integer('events_seq')->default(0)->comment('the last event batch (seq) mp-agent delivered');
            $t->timestampTz('dispatched_at')->nullable()->comment('mp-agent accepted the run');
            $t->timestampTz('last_event_at')->nullable();
            $t->timestampTz('cancel_requested_at')->nullable();
            $t->string('error_kind', 32)->nullable();
        });
        DB::statement('alter table ai_jobs add constraint ai_jobs_events_seq_check check (events_seq >= 0)');
        DB::statement("create unique index ai_jobs_one_active_per_subject on ai_jobs (user_id, subject_type, subject_id)
            where subject_id is not null and status in ('queued', 'running')");

        Schema::table('chat_messages', function (Blueprint $t) {
            $t->string('client_id', 64)->nullable()->comment('idempotency key: a resent message is the same message');
            $t->unique(['user_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $t) {
            $t->dropUnique(['user_id', 'client_id']);
            $t->dropColumn('client_id');
        });
        DB::statement('drop index if exists ai_jobs_one_active_per_subject');
        DB::statement('alter table ai_jobs drop constraint if exists ai_jobs_events_seq_check');
        Schema::table('ai_jobs', function (Blueprint $t) {
            $t->dropColumn(['events_seq', 'dispatched_at', 'last_event_at', 'cancel_requested_at', 'error_kind']);
        });
    }
};
