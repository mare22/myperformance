<?php

namespace App\Policies;

/** ChatThread rows are their owner's alone (see OwnedPolicy). */
class ChatThreadPolicy extends OwnedPolicy {}
