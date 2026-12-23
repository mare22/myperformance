<?php

namespace App\Models\Enums;

/** How a movement is measured; decides what a bare number means and what counts toward tonnage. */
enum ExerciseMetric: string
{
    use EnumValues;

    case WeightReps = 'weight_reps';
    case Reps = 'reps';
    case Time = 'time';
    case Distance = 'distance';
}
