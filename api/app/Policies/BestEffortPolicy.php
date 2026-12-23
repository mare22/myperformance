<?php

namespace App\Policies;

/** BestEffort rows are their owner's alone (see OwnedPolicy). */
class BestEffortPolicy extends OwnedPolicy {}
