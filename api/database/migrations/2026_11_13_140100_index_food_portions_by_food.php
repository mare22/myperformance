<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * With the shared catalogue, food_portions holds tens of thousands of rows, and every
 * food row a payload prints reads its portions by food_id (own and shared at once, so neither
 * partial unique index serves it). A plain index on food_id does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists food_portions_food_id_index on food_portions (food_id)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists food_portions_food_id_index');
    }
};
