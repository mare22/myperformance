<?php

namespace App\Policies;

/** ActivityMetric rows are their owner's alone (see OwnedPolicy). */
class ActivityMetricPolicy extends OwnedPolicy {}
