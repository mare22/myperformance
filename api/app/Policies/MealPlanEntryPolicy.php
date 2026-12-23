<?php

namespace App\Policies;

/** MealPlanEntry rows are their owner's alone (see OwnedPolicy). */
class MealPlanEntryPolicy extends OwnedPolicy {}
