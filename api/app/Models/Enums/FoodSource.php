<?php

namespace App\Models\Enums;

/**
 * Where a food's composition or a portion's weight came from, strongest first. A weaker source
 * never overwrites a stronger one (foods.source_rank is generated from it in the database).
 */
enum FoodSource: string
{
    use EnumValues;

    case Athlete = 'athlete';
    case Label = 'label';
    case Web = 'web';
    case Estimate = 'estimate';

    public function rank(): int
    {
        return match ($this) {
            self::Athlete => 3,
            self::Label => 2,
            self::Web => 1,
            self::Estimate => 0,
        };
    }

    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }
}
