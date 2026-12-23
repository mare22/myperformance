<?php

namespace App\Policies;

/** MealItem rows are their owner's alone (see OwnedPolicy). */
class MealItemPolicy extends OwnedPolicy {}
