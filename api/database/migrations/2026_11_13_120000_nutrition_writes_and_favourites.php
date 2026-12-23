<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the nutrition screens' writes need: idempotency keys for every row a phone creates, and the
 * user's favourite foods.
 *
 * - client_id on foods, recipes, meal_plan_entries and shopping_list_items (meals and the plan's
 *   notes and wishes have one already): a uuid the device mints, unique per user, so an offline
 *   outbox that repeats a create gets the row it made the first time instead of a second one.
 *   foods.user_id is nullable (the shared catalogue), so its key covers own rows only.
 * - food_favourites: one row per (user, food) the user starred. A food may be shared, so the
 *   link is guarded by the same owner trigger every link into foods has
 *   (2026_11_12_220000_guard_cross_user_catalogue_links), and the row never changes owner
 *   (2026_11_12_230100_lock_row_owners).
 */
return new class extends Migration
{
    /** Tables that gain a client_id (their user_id is never null). */
    private const CLIENT_IDS = ['recipes', 'meal_plan_entries', 'shopping_list_items'];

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

        if (! Schema::hasColumn('foods', 'client_id')) {
            Schema::table('foods', function (Blueprint $t) {
                $t->string('client_id', 64)->nullable()->comment('idempotency key from the device (own rows)');
            });
            DB::statement('create unique index foods_user_client_unique on foods (user_id, client_id) where user_id is not null');
        }

        Schema::create('food_favourites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'food_id']);
        });
        DB::unprepared('create trigger food_favourites_food_id_owner before insert or update of food_id, user_id on food_favourites '
            .'for each row execute function mp_food_link_owner_check()');
        DB::unprepared('create trigger food_favourites_user_id_immutable before update of user_id on food_favourites '
            .'for each row execute function mp_user_id_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('food_favourites');
        DB::statement('drop index if exists foods_user_client_unique');
        if (Schema::hasColumn('foods', 'client_id')) {
            Schema::table('foods', fn (Blueprint $t) => $t->dropColumn('client_id'));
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
