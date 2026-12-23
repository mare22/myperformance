<?php

namespace App\Policies;

/** ActivityStream rows are their owner's alone (see OwnedPolicy). */
class ActivityStreamPolicy extends OwnedPolicy {}
