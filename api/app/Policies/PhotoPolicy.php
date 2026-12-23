<?php

namespace App\Policies;

/** Photo rows are their owner's alone (see OwnedPolicy). */
class PhotoPolicy extends OwnedPolicy {}
