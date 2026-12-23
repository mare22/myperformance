<?php

namespace App\Policies;

/** Activity rows are their owner's alone (see OwnedPolicy). */
class ActivityPolicy extends OwnedPolicy {}
