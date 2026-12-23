<?php

namespace App\Policies;

/** FoodPortion: the shared catalogue is read by everyone, own rows by their owner (see SharedCatalogPolicy). */
class FoodPortionPolicy extends SharedCatalogPolicy {}
