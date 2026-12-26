<?php

namespace App\Models\Enums;

/** Which meal of the day the user says it was, in the day's order; never derived from the clock. */
enum MealSlot: string
{
    use EnumValues;

    case Breakfast = 'breakfast';
    case Lunch = 'lunch';
    case Snack = 'snack';
    case Dinner = 'dinner';

    /**
     * What the slots were called before => what they are called. A meal logged offline waits in the
     * phone's outbox with the word it was written with until the phone is online again, and a write
     * that is refused once is never sent again: the meal would be lost. An open page that is older
     * than this server sends the old words too. So input is read through read(), the one place that
     * knows them; nothing is stored or answered with them.
     */
    private const OLD_WORDS = [
        'dorucak' => 'breakfast',
        'rucak' => 'lunch',
        'uzina' => 'snack',
        'vecera' => 'dinner',
    ];

    /** A slot as a request names it. A word that is no slot, old or new, comes back as it is: the caller judges it. */
    public static function read(mixed $word): mixed
    {
        return is_string($word) ? self::OLD_WORDS[$word] ?? $word : $word;
    }

    /** SQL to sort a slot column in the day's order. By the word alone dinner would come before lunch. */
    public static function orderSql(string $column = 'slot'): string
    {
        return "array_position(array['".implode("', '", self::values())."']::varchar[], {$column})";
    }
}
