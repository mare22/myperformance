<?php

use App\Models\Exercise;
use Database\Seeders\ExerciseCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

/*
| The exercise catalogue ships with the repo (database/catalogue/exercises.json): a fresh install
| gets it from `php artisan db:seed --force`, and a second run changes nothing.
*/

uses(RefreshDatabase::class);

it('seeds the committed exercise catalogue, once', function () {
    $payload = json_decode((string) file_get_contents(database_path(ExerciseCatalogSeeder::PATH)), true, 512, JSON_THROW_ON_ERROR);
    expect($payload['source'])->toBe('yuhonas/free-exercise-db')
        ->and($payload['license'])->toBe('Unlicense');

    expect(Artisan::call('db:seed', ['--force' => true]))->toBe(0);
    expect(Exercise::query()->count())->toBe(count($payload['exercises']))
        ->and(Exercise::query()->where('slug', 'Back_Squat')->value('name_sr'))->toBe('zadnji čučanj')
        ->and(Exercise::query()->where('slug', 'Back_Squat')->value('pattern'))->toBe('cucanj');

    Artisan::call('db:seed', ['--class' => ExerciseCatalogSeeder::class, '--force' => true]);
    expect(Artisan::output())->toContain('0 created, 0 updated, '.count($payload['exercises']).' unchanged, 0 skipped');
});
