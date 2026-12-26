<?php

use App\Domain\Import\Strength\ExerciseCatalog;
use App\Domain\Strength\Payloads\WeeksPayload;
use App\Domain\Strength\Rules;
use App\Domain\Training\Payloads\Context;
use App\Models\Exercise;
use App\Models\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Database\Seeders\ExerciseCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Strength\StrengthFixture as F;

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
        ->and(Exercise::query()->where('slug', 'Back_Squat')->value('pattern'))->toBe('squat');

    Artisan::call('db:seed', ['--class' => ExerciseCatalogSeeder::class, '--force' => true]);
    expect(Artisan::output())->toContain('0 created, 0 updated, '.count($payload['exercises']).' unchanged, 0 skipped');
});

it('files every exercise under a pattern the app knows: a word it does not know would become none, without an error', function () {
    $payload = json_decode((string) file_get_contents(database_path(ExerciseCatalogSeeder::PATH)), true, 512, JSON_THROW_ON_ERROR);
    $file = array_count_values(array_map(fn (array $e) => $e['pattern'] ?? 'none', $payload['exercises']));
    expect(array_keys($file))->toEqualCanonicalizing(ExerciseCatalog::PATTERNS)
        ->and(Rules::LEDGER_PATTERNS)->toBe(['squat', 'hinge', 'push', 'pull', 'core'])
        ->and(array_diff([...Rules::LEDGER_PATTERNS, ...Rules::NO_HARD_SET_PATTERNS], ExerciseCatalog::PATTERNS))->toBe([]);

    Artisan::call('db:seed', ['--class' => ExerciseCatalogSeeder::class, '--force' => true]);
    $stored = Exercise::query()->toBase()->selectRaw("coalesce(pattern, 'none') as p, count(*) as n")->groupBy('p')->pluck('n', 'p')->map(fn ($n) => (int) $n)->all();
    expect($stored)->toEqualCanonicalizing($file);
});

it('fills the five rows of the weekly ledger from the shipped catalogue', function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    Artisan::call('db:seed', ['--class' => ExerciseCatalogSeeder::class, '--force' => true]);
    $user = F::user();
    $lines = array_map(fn (string $pattern) => [
        'exercise' => Exercise::query()->where('pattern', $pattern)->where('metric', 'weight_reps')->where('category', 'strength')->orderBy('id')->value('slug'),
        'sets' => [['reps' => 5, 'weight_kg' => 40]],
    ], Rules::LEDGER_PATTERNS);
    F::write($user, ['local_date' => F::TODAY, 'exercises' => $lines]);

    $rows = UserScope::actingAs($user, fn () => WeeksPayload::build(Context::for($user), ['weeks' => '4']))['patterns'];
    expect(array_map(fn (array $r) => [$r['pattern'], $r['sets'], $r['no_record']], $rows))
        ->toEqual(array_map(fn (string $p) => [$p, 1.0, false], Rules::LEDGER_PATTERNS));
});
