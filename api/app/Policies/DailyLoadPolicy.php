<?php

namespace App\Policies;

/** DailyLoad rows are their owner's alone (see OwnedPolicy). */
class DailyLoadPolicy extends OwnedPolicy {}
