<?php

declare(strict_types=1);

namespace App\Domain\Import\Strength;

use App\Domain\Import\ImportReport;
use App\Domain\Import\Support\Values as V;
use App\Domain\Import\Upsert;
use App\Models\Enums\ExerciseMetric;
use App\Models\Exercise;

/**
 * The global exercise catalogue from database/catalogue/exercises.json (free-exercise-db plus a few
 * seed rows; Database\Seeders\ExerciseCatalogSeeder). Identity is the catalogue id, kept as
 * exercises.slug. Names stay English; name_sr is a display gloss (NAME_SR, generic gym
 * vocabulary) and is never resolved. pattern comes from the catalogue's own field. Rows are
 * upserted by slug and never deleted (users' books point at them).
 */
final class ExerciseCatalog
{
    /** Serbian display glosses by catalogue id. */
    public const NAME_SR = [
        'Back_Squat' => 'zadnji čučanj',
        'Front_Squat_Clean_Grip' => 'prednji čučanj',
        'Barbell_Deadlift' => 'mrtvo dizanje',
        'Sumo_Deadlift' => 'sumo mrtvo dizanje',
        'Romanian_Deadlift' => 'rumunsko mrtvo dizanje',
        'Barbell_Bench_Press_-_Medium_Grip' => 'bench press',
        'Standing_Military_Press' => 'vojnički potisak',
        'Weighted_Pull_Ups' => 'zgibovi sa tegom',
        'Pullups' => 'zgibovi',
        'Chin-Up' => 'zgibovi podhvatom',
        'Pushups' => 'sklekovi',
        'Sit-Up' => 'trbušnjaci',
        'Superman' => 'supermen',
        'Bulgarian_Split_Squat' => 'bugarski čučanj',
        'Goblet_Squat' => 'gobelet čučanj',
        'Hanging_Leg_Raise' => 'podizanje nogu u visu',
        'Kettlebell_Swing' => 'zamasi girjom',
        'Dips_-_Chest_Version' => 'propadanja',
        'Parallel_Bar_Dip' => 'propadanja na razboju',
        'Suitcase_Carry' => 'nošenje u jednoj ruci',
        'Farmers_Walk' => 'farmerski hod',
        'Dumbbell_Lunges' => 'iskoraci sa bučicama',
        'Dumbbell_Rear_Lunge' => 'iskoraci unazad',
        'Standing_Calf_Raises' => 'podizanje na prste',
        'Dumbbell_Bicep_Curl' => 'biceps pregib sa bučicama',
    ];

    public const PATTERNS = ['cucanj', 'kuk', 'potisak', 'vuca', 'trup', 'noge', 'istezanje', 'ostalo'];

    /**
     * Upsert every row of a decoded exercises.json into exercises.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function sync(array $payload, ImportReport $report): void
    {
        $rows = is_array($payload['exercises'] ?? null) ? $payload['exercises'] : [];
        $existing = Exercise::query()->get()->keyBy('slug');
        $seen = [];

        foreach ($rows as $row) {
            $slug = is_array($row) ? V::str($row['id'] ?? null, 128) : null;
            $name = is_array($row) ? V::str($row['name'] ?? null) : null;
            if ($slug === null || $name === null || $slug !== trim((string) $row['id'])) {
                $report->skipped('exercises', 1, 'a catalogue row without an id or a name');

                continue;
            }
            if (isset($seen[$slug])) {
                $report->skipped('exercises', 1, 'a catalogue id that appears twice (the first kept)');

                continue;
            }
            $seen[$slug] = true;
            $exercise = $existing->get($slug) ?? new Exercise;
            Upsert::save($report, 'exercises', $exercise, [
                'slug' => $slug,
                'name_en' => $name,
                'name_sr' => self::NAME_SR[$slug] ?? null,
                'aliases' => V::strings($row['aliases'] ?? []),
                'category' => V::str($row['category'] ?? null, 32),
                'equipment' => V::str($row['equipment'] ?? null, 32),
                'force' => V::str($row['force'] ?? null, 16),
                'level' => V::str($row['level'] ?? null, 16),
                'mechanic' => V::str($row['mechanic'] ?? null, 16),
                'metric' => V::oneOf($row['metric'] ?? null, ExerciseMetric::values(), ExerciseMetric::WeightReps->value),
                'pattern' => V::oneOf($row['pattern'] ?? null, self::PATTERNS),
                'primary_muscles' => V::strings($row['primary'] ?? []),
                'secondary_muscles' => V::strings($row['secondary'] ?? []),
                'instructions' => is_array($row['instructions'] ?? null) ? V::strings($row['instructions']) : null,
                'source' => V::str($row['source'] ?? null, 64),
            ]);
        }
    }
}
