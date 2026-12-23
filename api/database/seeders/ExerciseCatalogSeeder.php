<?php

namespace Database\Seeders;

use App\Domain\Import\ImportReport;
use App\Domain\Import\Strength\ExerciseCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The global exercise catalogue from database/catalogue/exercises.json: the exercises of
 * yuhonas/free-exercise-db (https://github.com/yuhonas/free-exercise-db, Unlicense: public
 * domain), with a movement pattern, a metric and Serbian aliases added, plus a few rows of our
 * own (source "seed"). Idempotent: rows are upserted by their catalogue id (exercises.slug).
 *
 *   php artisan db:seed --class=ExerciseCatalogSeeder --force
 */
class ExerciseCatalogSeeder extends Seeder
{
    public const PATH = 'catalogue/exercises.json';

    public function run(): void
    {
        $path = database_path(self::PATH);
        if (! is_file($path)) {
            throw new RuntimeException("exercise catalogue not found at {$path}");
        }
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new RuntimeException('the exercise catalogue is not a JSON object');
        }

        $report = new ImportReport('exercises');
        DB::transaction(fn () => ExerciseCatalog::sync($payload, $report));

        $counts = $report->counts()['exercises'] ?? [];
        $this->command?->info(sprintf(
            'exercises: %d created, %d updated, %d unchanged, %d skipped',
            $counts['created'] ?? 0, $counts['updated'] ?? 0, $counts['unchanged'] ?? 0, $counts['skipped'] ?? 0,
        ));
    }
}
