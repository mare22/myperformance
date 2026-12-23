<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds only shared reference data (the exercise catalogue), never a user: this runs against
 * production too, and a seeded user with a known password would be a way in. The account is
 * created with `php artisan mp:user-create`. Idempotent.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ExerciseCatalogSeeder::class);
    }
}
