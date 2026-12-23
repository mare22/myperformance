<?php

namespace App\Policies;

/** MealPlan rows are their owner's alone (see OwnedPolicy). */
class MealPlanPolicy extends OwnedPolicy {}
