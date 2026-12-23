<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Brings a database migrated before these fixes to what the create migrations now say; on a
 * fresh database every step finds its target in place and does nothing.
 *
 * - photos: unique (user_id, path), not a global unique path (the path is relative to its
 *   owner's folder; a global key failed the second user to store a name and told them another
 *   user had it), and the path shape check (photos_path_check).
 * - push_subscriptions: unique (user_id, endpoint), not a global endpoint, for the same reason.
 * - ai_settings.secret_hint: at most 4 characters.
 * - food_portions.food_id: on delete restrict, not cascade (deleting a shared food erased other
 *   users' portions on it).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropConstraint('photos', 'photos_path_unique');
        $this->addConstraint('photos', 'photos_user_id_path_unique', 'unique (user_id, path)');
        $this->addConstraint('photos', 'photos_path_check',
            "check (path ~ '^(food|strength|recipe|label)/[0-9A-Za-z][0-9A-Za-z._-]*$' and path !~ '[.][.]')");

        $this->dropConstraint('push_subscriptions', 'push_subscriptions_endpoint_unique');
        DB::statement('drop index if exists push_subscriptions_user_id_index');
        $this->addConstraint('push_subscriptions', 'push_subscriptions_user_id_endpoint_unique', 'unique (user_id, endpoint)');

        DB::table('ai_settings')->whereRaw('char_length(secret_hint) > 4')
            ->update(['secret_hint' => DB::raw('right(secret_hint, 4)')]);
        $this->addConstraint('ai_settings', 'ai_settings_secret_hint_check', 'check (char_length(secret_hint) <= 4)');

        $action = DB::scalar("select confdeltype from pg_constraint where conname = 'food_portions_food_id_foreign'");
        if ($action !== null && $action !== 'r') {
            $this->dropConstraint('food_portions', 'food_portions_food_id_foreign');
            $this->addConstraint('food_portions', 'food_portions_food_id_foreign',
                'foreign key (food_id) references foods (id) on delete restrict');
        }
    }

    /** Nothing to undo: the create migrations describe the result and drop the tables. */
    public function down(): void {}

    private function exists(string $table, string $name): bool
    {
        return DB::scalar('select count(*) from pg_constraint where conname = ? and conrelid = ?::regclass', [$name, $table]) > 0;
    }

    private function dropConstraint(string $table, string $name): void
    {
        if ($this->exists($table, $name)) {
            DB::statement("alter table {$table} drop constraint {$name}");
        }
    }

    private function addConstraint(string $table, string $name, string $definition): void
    {
        if (! $this->exists($table, $name)) {
            DB::statement("alter table {$table} add constraint {$name} {$definition}");
        }
    }
};
