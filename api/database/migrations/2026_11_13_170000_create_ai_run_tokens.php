<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The per-run MCP token. One AI run (an ai_jobs row) gets one
 * random 256-bit bearer token for the app's MCP server (/mcp): only its SHA-256 is stored, it
 * lives 15 minutes at most and is revoked when the run ends. It names the user, the run and a
 * tool scope (chat | obradi_meal | obradi_strength); an obradi token also names the one meal or
 * the one gym session the run was started for, through same-user foreign keys, so the database
 * itself refuses a token for another user's row. The token's user is the only user the MCP
 * server ever acts as.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_run_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('ai_job_id');
            $t->char('token_hash', 64)->comment('sha256 hex of the bearer token; the token itself is never stored');
            $t->string('scope', 24)->comment('chat | obradi_meal | obradi_strength: which tools exist');
            $t->unsignedBigInteger('meal_id')->nullable()->comment('obradi_meal: the one meal the run may cost');
            $t->unsignedBigInteger('strength_session_id')->nullable()->comment('obradi_strength: the one session the run may parse');
            $t->timestampTz('expires_at');
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->integer('tool_calls')->default(0)->comment('tools/call requests answered on this token');
            $t->timestamps();
            // looked up by the hash before any user is known: a plain index, never a unique key
            // (a 256-bit random value does not collide, and a key would only add a global value)
            $t->index('token_hash');
            $t->index(['user_id', 'ai_job_id']);
            $this->sameUser($t, 'ai_job_id', 'ai_jobs');
            $this->sameUser($t, 'meal_id', 'meals');
            $this->sameUser($t, 'strength_session_id', 'strength_sessions');
        });

        DB::statement("alter table ai_run_tokens add constraint ai_run_tokens_scope_check check (scope in ('chat', 'obradi_meal', 'obradi_strength'))");
        // an obradi token always names its target (RunTokens::mint also keeps the other one null;
        // the database refuses another user's row through the same-user keys above)
        DB::statement("alter table ai_run_tokens add constraint ai_run_tokens_target_check check (
            (scope <> 'obradi_meal' or meal_id is not null)
            and (scope <> 'obradi_strength' or strength_session_id is not null))");
        DB::statement("alter table ai_run_tokens add constraint ai_run_tokens_token_hash_check check (token_hash ~ '^[0-9a-f]{64}$')");
        DB::statement('alter table ai_run_tokens add constraint ai_run_tokens_tool_calls_check check (tool_calls >= 0)');
        DB::unprepared('create trigger ai_run_tokens_user_id_immutable before update of user_id on ai_run_tokens '
            .'for each row execute function mp_user_id_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_run_tokens');
    }

    /** (column, user_id) -> parent (id, user_id): the referenced row belongs to the same user. */
    private function sameUser(Blueprint $t, string $column, string $parent): void
    {
        $t->foreign([$column, 'user_id'], "{$t->getTable()}_{$column}_same_user_fk")
            ->references(['id', 'user_id'])->on($parent)->cascadeOnDelete();
    }
};
