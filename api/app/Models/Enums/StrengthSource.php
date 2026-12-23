<?php

namespace App\Models\Enums;

/**
 * Where a gym number came from, strongest first: typed by the user, read off a photo, parsed out
 * of a sentence, guessed. A weaker source never overwrites a stronger one.
 */
enum StrengthSource: string
{
    use EnumValues;

    case Athlete = 'athlete';
    case Photo = 'photo';
    case Text = 'text';
    case Estimate = 'estimate';

    public function rank(): int
    {
        return match ($this) {
            self::Athlete => 3,
            self::Photo => 2,
            self::Text => 1,
            self::Estimate => 0,
        };
    }

    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }
}
