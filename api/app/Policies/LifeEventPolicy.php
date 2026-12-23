<?php

namespace App\Policies;

/** LifeEvent rows are their owner's alone (see OwnedPolicy). */
class LifeEventPolicy extends OwnedPolicy {}
