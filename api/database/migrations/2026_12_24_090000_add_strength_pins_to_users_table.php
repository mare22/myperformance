<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.strength_pins: the muscles the user pinned on the Strength page, a JSON list of at most
 * five names from the catalogue's muscle list. Null means they have not chosen: the page then
 * pins the muscles they train most. An empty list is a choice (nothing pinned).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->jsonb('strength_pins')->nullable()
                ->comment('muscles pinned on the Strength page, a list of names; null = not chosen, the page picks');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('strength_pins');
        });
    }
};
