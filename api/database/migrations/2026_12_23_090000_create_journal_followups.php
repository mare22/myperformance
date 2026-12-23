<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An injury or an illness becomes one record with dated rows under it (App\Domain\Wellness\Followups).
 *
 * journal_followups: a row is what the athlete wrote about one day of one entry: a rating 0-10
 * (0 no pain or feeling fine, 10 worst), what training was like that day, symptoms (an illness),
 * a note; several a day are allowed. Two more kinds mark events: `closed` (it is over; only a
 * note) and `reopened` (it came back). The entry's own `resolved` and `resolved_on` stay the
 * state; the rows are the story. A row belongs to its entry's user: the composite key makes the
 * database refuse any other, and removing an entry removes its rows.
 *
 * journal_entries gains (id, user_id) as a key for that link, `side` (left | right | both) and
 * `ask_after`, the day before which the app does not ask whether it is over. `severity` (1-5)
 * is left as it is: the rating is another scale and lives on the rows.
 *
 * Additive only: no existing row changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->unique(['id', 'user_id']);
            $t->string('side', 8)->nullable()->comment('left | right | both');
            $t->date('ask_after')->nullable()->comment('"is it over?" is not asked before this day');
        });
        DB::statement("alter table journal_entries add constraint journal_entries_side_check check (side in ('left', 'right', 'both'))");

        Schema::create('journal_followups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('journal_entry_id');
            $t->date('local_date')->comment('the day the row is about');
            $t->string('kind', 16)->default('log')->comment('log | closed | reopened');
            $t->smallInteger('rating')->nullable()->comment('0-10: 0 no pain or feeling fine, 10 worst; null = not rated');
            $t->string('training', 16)->nullable()->comment('as_planned | felt_it | shortened | could_not | none');
            $t->jsonb('symptoms')->nullable()->comment('an illness: keys of fever, throat, nose, cough, stomach, fatigue');
            $t->text('note')->nullable();
            $t->string('client_id', 64)->nullable()->comment('idempotency key from the device');
            $t->integer('version')->default(1)->comment('raised on every change; a stale write is a 409');
            $t->timestamps();
            $t->unique(['user_id', 'client_id']);
            $t->index(['user_id', 'journal_entry_id', 'local_date']);
            $t->index(['user_id', 'local_date']);
            $t->foreign(['journal_entry_id', 'user_id'], 'journal_followups_journal_entry_id_same_user_fk')
                ->references(['id', 'user_id'])->on('journal_entries')->cascadeOnDelete();
        });

        DB::statement("alter table journal_followups add constraint journal_followups_kind_check check (kind in ('log', 'closed', 'reopened'))");
        DB::statement('alter table journal_followups add constraint journal_followups_rating_check check (rating between 0 and 10)');
        DB::statement("alter table journal_followups add constraint journal_followups_training_check check (training in ('as_planned', 'felt_it', 'shortened', 'could_not', 'none'))");
        DB::statement("alter table journal_followups add constraint journal_followups_symptoms_check check (symptoms is null or (jsonb_typeof(symptoms) = 'array' and symptoms <@ '[\"fever\", \"throat\", \"nose\", \"cough\", \"stomach\", \"fatigue\"]'::jsonb))");
        // a closing says only that it is over, in words: what a day felt like belongs to a log
        DB::statement("alter table journal_followups add constraint journal_followups_closed_check check (kind <> 'closed' or (rating is null and training is null and symptoms is null))");
        DB::statement('alter table journal_followups add constraint journal_followups_version_check check (version >= 1)');
        DB::unprepared('create trigger journal_followups_user_id_immutable before update of user_id on journal_followups '
            .'for each row execute function mp_user_id_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_followups');
        DB::statement('alter table journal_entries drop constraint if exists journal_entries_side_check');
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->dropColumn(['side', 'ask_after']);
            $t->dropUnique(['id', 'user_id']);
        });
    }
};
