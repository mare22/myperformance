<?php

namespace App\Policies;

/** UserExercise rows are their owner's alone (see OwnedPolicy). */
class UserExercisePolicy extends OwnedPolicy {}
