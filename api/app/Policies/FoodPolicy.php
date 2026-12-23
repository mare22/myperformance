<?php

namespace App\Policies;

/** Food: the shared catalogue is read by everyone, own rows by their owner (see SharedCatalogPolicy). */
class FoodPolicy extends SharedCatalogPolicy {}
