<?php

namespace App\Policies;

/** ChatMessage rows are their owner's alone (see OwnedPolicy). */
class ChatMessagePolicy extends OwnedPolicy {}
