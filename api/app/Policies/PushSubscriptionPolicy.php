<?php

namespace App\Policies;

/** PushSubscription rows are their owner's alone (see OwnedPolicy). */
class PushSubscriptionPolicy extends OwnedPolicy {}
