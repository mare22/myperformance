<?php

namespace App\Policies;

/** ShoppingListItem rows are their owner's alone (see OwnedPolicy). */
class ShoppingListItemPolicy extends OwnedPolicy {}
