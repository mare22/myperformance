<?php

namespace App\Models\Enums;

/** What an AI proposal would change. */
enum ProposalKind: string
{
    use EnumValues;

    case TrainingPlan = 'training_plan';
    case MealPlan = 'meal_plan';
}
