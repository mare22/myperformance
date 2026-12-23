<?php

namespace App\Policies;

/** RecipeItem rows are their owner's alone (see OwnedPolicy). */
class RecipeItemPolicy extends OwnedPolicy {}
