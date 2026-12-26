<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The slots of a day are stored as breakfast, lunch, snack and dinner, and the movement patterns as
 * squat, hinge, push, pull, core, legs, stretching and other.
 *
 * A slot stands in four places, which have to change together: `meals.slot`,
 * `meal_plan_entries.slot`, the entry's key (`<date>:<slot>:<n>`), and the coach's proposals for the
 * meal plan. A proposal holds each entry as it was when it was made and is refused as stale when
 * the entry reads otherwise, so one that waits for an answer has to say what the entry says now.
 * "breakfast" has nine letters: the two columns are widened first.
 *
 * Rows are rewritten by what they hold: an empty table, one that has the new words already and the
 * database of an older backup are all fine. `updated_at` stays, because it is the version an edit
 * made offline is checked against, and that edit would be refused if the row looked newer.
 */
return new class extends Migration
{
    /** What a slot was called => what it is called, in the day's order. */
    private const SLOTS = ['dorucak' => 'breakfast', 'rucak' => 'lunch', 'uzina' => 'snack', 'vecera' => 'dinner'];

    /** What a movement pattern was called => what it is called. */
    private const PATTERNS = [
        'cucanj' => 'squat', 'kuk' => 'hinge', 'potisak' => 'push', 'vuca' => 'pull',
        'trup' => 'core', 'noge' => 'legs', 'istezanje' => 'stretching', 'ostalo' => 'other',
    ];

    public function up(): void
    {
        $this->slotLength(16);
        $this->rename(self::SLOTS, self::PATTERNS);
    }

    public function down(): void
    {
        $this->rename(array_flip(self::SLOTS), array_flip(self::PATTERNS));
        $this->slotLength(8);
    }

    private function slotLength(int $length): void
    {
        DB::statement("alter table meals alter column slot type varchar({$length})");
        DB::statement("alter table meal_plan_entries alter column slot type varchar({$length})");
    }

    /**
     * @param  array<string, string>  $slots  old => new
     * @param  array<string, string>  $patterns  old => new
     */
    private function rename(array $slots, array $patterns): void
    {
        foreach (['meals', 'meal_plan_entries'] as $table) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_slot_check");
            foreach ($slots as $from => $to) {
                DB::table($table)->where('slot', $from)->update(['slot' => $to]);
            }
            DB::statement("alter table {$table} add constraint {$table}_slot_check check (slot in ('".implode("', '", $slots)."'))");
        }

        foreach ($slots as $from => $to) {
            DB::update("update meal_plan_entries set entry_key = replace(entry_key, ?, ?) where split_part(entry_key, ':', 2) = ?",
                [":{$from}:", ":{$to}:", $from]);
            // jsonb prints a field as `"slot": "..."` and escapes every quote inside a text, so this
            // finds the two fields and never a sentence that has the word in it
            $field = '("slot": "|"entry_key": "[^":]*:)'.$from.'([":])';
            DB::update("update plan_proposals set payload = regexp_replace(payload::text, ?, ?, 'g')::jsonb where kind = 'meal_plan' and payload::text ~ ?",
                [$field, '\\1'.$to.'\\2', $field]);
        }

        foreach (['exercises', 'user_exercises'] as $table) {
            foreach ($patterns as $from => $to) {
                DB::table($table)->where('pattern', $from)->update(['pattern' => $to]);
            }
        }
    }
};
