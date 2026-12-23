<?php

namespace App\Policies;

/** Recipe rows are their owner's alone (see OwnedPolicy). */
class RecipePolicy extends OwnedPolicy {}
