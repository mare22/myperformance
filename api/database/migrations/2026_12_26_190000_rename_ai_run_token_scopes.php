<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The scopes of `ai_run_tokens` say in English what a run may do: `meal_parse` (cost one meal) and
 * `strength_parse` (parse one gym session), the words `ai_jobs.kind` has for the same two runs.
 *
 * The rows are rewritten by what they hold, so a run whose token was minted under the old word
 * goes on with it, a table that is empty or has the new words already is fine, and so is the
 * database of an older backup, which reaches this migration with its own old rows. The two checks
 * name the scopes: they are dropped before the rows change and made again after it. `updated_at`
 * stays, because nothing happened to the tokens.
 */
return new class extends Migration
{
    /** What a scope was called => what it is called. */
    private const WORDS = ['obradi_meal' => 'meal_parse', 'obradi_strength' => 'strength_parse'];

    public function up(): void
    {
        $this->rename(self::WORDS);
    }

    public function down(): void
    {
        $this->rename(array_flip(self::WORDS));
    }

    /** @param  array<string, string>  $words  old => new: the meal's scope first, then the gym session's */
    private function rename(array $words): void
    {
        [$meal, $strength] = array_values($words);

        DB::statement('alter table ai_run_tokens drop constraint if exists ai_run_tokens_scope_check');
        DB::statement('alter table ai_run_tokens drop constraint if exists ai_run_tokens_target_check');
        foreach ($words as $from => $to) {
            DB::table('ai_run_tokens')->where('scope', $from)->update(['scope' => $to]);
        }
        DB::statement("alter table ai_run_tokens add constraint ai_run_tokens_scope_check check (scope in ('chat', '{$meal}', '{$strength}'))");
        // a token that is not a chat's always names its target
        DB::statement("alter table ai_run_tokens add constraint ai_run_tokens_target_check check (
            (scope <> '{$meal}' or meal_id is not null)
            and (scope <> '{$strength}' or strength_session_id is not null))");

        DB::statement("comment on column ai_run_tokens.scope is 'chat | {$meal} | {$strength}: which tools exist'");
        DB::statement("comment on column ai_run_tokens.meal_id is '{$meal}: the one meal the run may cost'");
        DB::statement("comment on column ai_run_tokens.strength_session_id is '{$strength}: the one session the run may parse'");
    }
};
