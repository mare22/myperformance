<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The conversation layer: Za upis marks, per-user AI settings, chat, AI jobs, plan proposals and
 * Web Push subscriptions.
 *
 * A user's AI never runs on another user's credential: ai_settings.secret is the user's own,
 * encrypted at rest. What is open in Za upis is derived from the data every time; only what the
 * user closed (saved or skipped) is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('item_key', 64)->comment('activity/<id> | checkin/<YYYY-MM-DD>');
            $t->string('state', 8)->comment('saved | skipped');
            $t->timestampTz('closed_at');
            $t->timestamps();
            $t->unique(['user_id', 'item_key']);
        });

        Schema::create('ai_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('provider', 16)->default('disabled');
            $t->text('secret')->nullable()->comment('encrypted: an OAuth token (subscription) or an API key');
            $t->string('secret_hint', 16)->nullable()->comment('the last 4 characters at most, to recognise the key');
            $t->timestampTz('secret_updated_at')->nullable();
            $t->string('model', 64)->default('sonnet');
            $t->string('effort', 16)->default('medium');
            $t->decimal('monthly_budget_usd', 10, 2)->nullable()->comment('API keys only; null = no cap');
            $t->timestamps();
        });

        Schema::create('chat_threads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title')->nullable();
            $t->string('model', 64)->nullable();
            $t->timestampTz('last_message_at')->nullable();
            $t->timestampTz('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->index(['user_id', 'last_message_at']);
        });

        Schema::create('ai_jobs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 32);
            $t->string('status', 16)->default('queued');
            $t->nullableMorphs('subject');
            $t->unsignedBigInteger('chat_thread_id')->nullable();
            $t->jsonb('input')->nullable();
            $t->jsonb('result')->nullable();
            $t->text('error')->nullable();
            $t->string('provider', 16)->nullable();
            $t->string('model', 64)->nullable();
            $t->string('effort', 16)->nullable();
            $t->integer('input_tokens')->nullable();
            $t->integer('output_tokens')->nullable();
            $t->integer('cache_read_tokens')->nullable();
            $t->integer('cache_write_tokens')->nullable();
            $t->decimal('cost_usd', 12, 6)->nullable();
            $t->smallInteger('attempts')->default(0);
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['id', 'user_id']);
            $t->index(['user_id', 'status']);
            $t->index(['user_id', 'created_at']);
            $this->sameUser($t, 'chat_thread_id', 'chat_threads', 'set null');
        });

        Schema::create('chat_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('chat_thread_id');
            $t->unsignedBigInteger('ai_job_id')->nullable();
            $t->string('role', 16);
            $t->jsonb('content')->comment('content blocks, as the model API shapes them');
            $t->string('status', 16)->default('complete');
            $t->string('model', 64)->nullable();
            $t->integer('input_tokens')->nullable();
            $t->integer('output_tokens')->nullable();
            $t->integer('cache_read_tokens')->nullable();
            $t->integer('cache_write_tokens')->nullable();
            $t->decimal('cost_usd', 12, 6)->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
            $t->index(['chat_thread_id', 'id']);
            $this->sameUser($t, 'chat_thread_id', 'chat_threads');
            $this->sameUser($t, 'ai_job_id', 'ai_jobs', 'set null');
        });

        // A change the AI proposes to a plan; nothing changes until the user accepts it.
        Schema::create('plan_proposals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 32)->comment('training_plan | meal_plan');
            $t->unsignedBigInteger('training_plan_id')->nullable();
            $t->unsignedBigInteger('meal_plan_id')->nullable();
            $t->unsignedBigInteger('chat_thread_id')->nullable();
            $t->unsignedBigInteger('ai_job_id')->nullable();
            $t->text('summary')->nullable();
            $t->jsonb('payload');
            $t->string('status', 16)->default('pending');
            $t->timestampTz('decided_at')->nullable();
            $t->text('decision_note')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
            $this->sameUser($t, 'training_plan_id', 'training_plans');
            $this->sameUser($t, 'meal_plan_id', 'meal_plans');
            $this->sameUser($t, 'chat_thread_id', 'chat_threads', 'set null');
            $this->sameUser($t, 'ai_job_id', 'ai_jobs', 'set null');
        });

        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->text('endpoint')->comment('the push service URL');
            $t->text('public_key')->comment('p256dh, encrypted');
            $t->text('auth_token')->comment('auth secret, encrypted');
            $t->string('content_encoding', 16)->default('aes128gcm');
            $t->string('user_agent')->nullable();
            $t->timestampTz('last_success_at')->nullable();
            $t->timestampTz('last_failure_at')->nullable();
            $t->smallInteger('failure_count')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestamps();
            // per user, like every key on a user's table: a global key would refuse a second
            // account on the same browser and tell it the endpoint is registered elsewhere
            $t->unique(['user_id', 'endpoint']);
        });

        $this->check('inbox_states', 'state', "state in ('saved', 'skipped')");
        $this->check('ai_settings', 'provider', "provider in ('subscription', 'api_key', 'disabled')");
        $this->check('ai_settings', 'budget', 'monthly_budget_usd >= 0');
        // a hint, never a readable part of the secret (AiSetting sets it from the secret)
        $this->check('ai_settings', 'secret_hint', 'char_length(secret_hint) <= 4');
        $this->check('ai_jobs', 'kind', "kind in ('meal_parse', 'strength_parse', 'chat')");
        $this->check('ai_jobs', 'status', "status in ('queued', 'running', 'succeeded', 'failed', 'cancelled')");
        $this->check('chat_messages', 'role', "role in ('user', 'assistant')");
        $this->check('chat_messages', 'status', "status in ('streaming', 'complete', 'error', 'cancelled')");
        $this->check('plan_proposals', 'kind', "kind in ('training_plan', 'meal_plan')");
        $this->check('plan_proposals', 'status', "status in ('pending', 'accepted', 'rejected', 'superseded')");
    }

    public function down(): void
    {
        foreach (['push_subscriptions', 'plan_proposals', 'chat_messages', 'ai_jobs', 'chat_threads',
            'ai_settings', 'inbox_states'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** (column, user_id) -> parent (id, user_id): the referenced row belongs to the same user. */
    private function sameUser(Blueprint $t, string $column, string $parent, string $onDelete = 'cascade'): void
    {
        $t->foreign([$column, 'user_id'], "{$t->getTable()}_{$column}_same_user_fk")
            ->references(['id', 'user_id'])->on($parent)
            ->onDelete($onDelete === 'set null' ? "set null ({$column})" : $onDelete);
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
