<?php

namespace App\Models\Enums;

/** Where an item's numbers came from. `recipe` is not a fifth rank: a recipe is as strong as its weakest line. */
enum NutritionBasis: string
{
    use EnumValues;

    case Pantry = 'pantry';
    case Recipe = 'recipe';
    case Athlete = 'athlete';
    case Label = 'label';
    case Web = 'web';
    case Estimate = 'estimate';
}
