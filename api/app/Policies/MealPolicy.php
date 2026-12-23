<?php

namespace App\Policies;

/** Meal rows are their owner's alone (see OwnedPolicy). */
class MealPolicy extends OwnedPolicy {}
