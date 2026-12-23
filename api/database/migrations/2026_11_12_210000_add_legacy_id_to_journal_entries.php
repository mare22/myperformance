<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An imported journal file has no entry ids: an entry is addressed by its date plus its position
 * among that date's entries. The import keeps that address in import_key ("2026-10-01#0") so a
 * re-run updates the same row, and removes a row whose address is gone from the file. A row
 * written in this app has import_key null and is never touched by the import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->string('import_key', 64)->nullable()->after('user_id');
            $t->unique(['user_id', 'import_key']);
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->dropUnique(['user_id', 'import_key']);
            $t->dropColumn('import_key');
        });
    }
};
