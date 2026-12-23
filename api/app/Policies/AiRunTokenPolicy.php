<?php

namespace App\Policies;

/** AiRunToken rows are their owner's alone (see OwnedPolicy); no route reads or writes them. */
class AiRunTokenPolicy extends OwnedPolicy {}
