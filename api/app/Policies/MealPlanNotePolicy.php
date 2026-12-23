<?php

namespace App\Policies;

/** MealPlanNote rows are their owner's alone (see OwnedPolicy). */
class MealPlanNotePolicy extends OwnedPolicy {}
