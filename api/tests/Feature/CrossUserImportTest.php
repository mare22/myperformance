<?php

use App\Domain\Import\ImportContext;
use App\Domain\Import\ImportRunner;
use App\Models\Activity;
use App\Models\ActivityMetric;
use App\Models\DailyLoad;
use App\Models\Food;
use App\Models\FoodPortion;
use App\Models\Race;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| Verification: the import and the derive run for one user only. A second synthetic user imports
| the very same synthetic snapshot first (same ids, keys, file names), then the first user
| imports it, has it changed (rows deleted and edited in the source files) and imports and derives
| again. Every row the second user owns, in every table with a user_id, and every file in their
| raw and photo stores must come out byte for byte as it was.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/mp-xu-import-'.bin2hex(random_bytes(6));
    $this->snapshot = $this->tmp.'/snapshot';
    config([
        'import.raw_root' => $this->tmp.'/raw',
        'import.uploads_root' => $this->tmp.'/uploads',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->tmp);
});

/** Copy a committed synthetic snapshot into the temporary source folder (streams gzipped). */
function xuImpFixture(string $snapshot, string $fixture): void
{
    File::copyDirectory(__DIR__.'/Import/'.$fixture, $snapshot);
    foreach (glob($snapshot.'/raw/streams/*.json') as $json) {
        file_put_contents($json.'.gz', gzencode((string) file_get_contents($json)));
        unlink($json);
    }
}

/** Rewrite a JSON file of the temporary snapshot. */
function xuImpEdit(string $path, Closure $edit): void
{
    $data = json_decode((string) file_get_contents($path), true);
    file_put_contents($path, json_encode($edit($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/**
 * Import the given groups for a user; every importer must succeed.
 *
 * @return array{created: int, updated: int, deleted: int}
 */
function xuImpRun(User $user, array $only): array
{
    $import = app(ImportRunner::class);
    $result = $import->run($user, new ImportContext(test()->snapshot, config('import.raw_root')), $import->resolve($only));

    $sum = ['created' => 0, 'updated' => 0, 'deleted' => 0];
    foreach ($result['reports'] as $report) {
        expect($report->error())->toBeNull($report->importer);
        foreach ($report->counts() as $kinds) {
            foreach (array_keys($sum) as $kind) {
                $sum[$kind] += $kinds[$kind] ?? 0;
            }
        }
    }

    return $sum;
}

/** @return list<string> every table with a user_id column */
function xuImpOwnedTables(): array
{
    return DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('column_name', 'user_id')
        ->orderBy('table_name')->pluck('table_name')->all();
}

/**
 * Everything a user owns, read past every scope: their rows in every table with a user_id, and
 * the checksum of every file in their raw and photo stores.
 *
 * @return array{rows: array<string, list<array<string, mixed>>>, files: array<string, string>}
 */
function xuImpSnapshot(User $user): array
{
    $rows = [];
    foreach (xuImpOwnedTables() as $table) {
        $rows[$table] = DB::table($table)->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (object $row) => (array) $row)->all();
    }

    $files = [];
    foreach ([config('import.raw_root'), config('import.uploads_root')] as $root) {
        $folder = rtrim((string) $root, '/').'/'.$user->id;
        if (is_dir($folder)) {
            foreach (File::allFiles($folder) as $file) {
                $files[$file->getRelativePathname()] = sha1_file($file->getPathname());
            }
        }
    }
    ksort($files);

    return ['rows' => $rows, 'files' => $files];
}

/** Row counts per table and the file count: the shape of a snapshot, not its values. */
function xuImpShape(array $snapshot): array
{
    return ['rows' => array_map('count', $snapshot['rows']), 'files' => count($snapshot['files'])];
}

dataset('xu import halves', [
    'training and wellness' => [
        'TrainingFixture', ['training'], true,
        fn (User $user) => null,
        function (string $snapshot): void {
            xuImpEdit($snapshot.'/config/journal.json', function (array $j) {
                array_shift($j['entries']);
                $j['wellness'][0]['note'] = 'Synthetic note, edited';

                return $j;
            });
            xuImpEdit($snapshot.'/config/races.json', function (array $r) {
                $r['races'][0]['name'] .= ' (edited)';

                return $r;
            });
        },
    ],
    'plans' => [
        'PlansFixtures', ['plans'], false,
        function (User $user): void {
            Carbon::setTestNow('2026-03-05 10:00:00'); // the plan's week, as PlansImportTest
            Race::factory()->for($user)->create(['slug' => 'synthetic-10k']);
            Activity::factory()->for($user)->create(['strava_id' => 7001]);
        },
        function (string $snapshot): void {
            // a load becomes a dash and a row goes: sessions updated and deleted
            $path = $snapshot.'/training_plan/2026-03-02_speed-block.md';
            $text = (string) file_get_contents($path);
            $text = str_replace('| 2026-03-03 | Run | 10km | ~60 |', '| 2026-03-03 | Run | 10km | - |', $text);
            $text = str_replace("| 2026-03-08 | Run | 3km | ~15 | foo | Drugi trening istog dana |\n", '', $text);
            file_put_contents($path, $text);
        },
    ],
]);

it('imports and derives one user without touching a second user who imported the same snapshot', function (
    string $fixture, array $only, bool $derive, Closure $prepare, Closure $change,
) {
    xuImpFixture($this->snapshot, $fixture);
    $b = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    $a = User::factory()->create(['timezone' => 'Europe/Belgrade']);
    $prepare($b);
    $prepare($a);

    // B first: the same ids, keys and file names are already taken by another user
    $first = xuImpRun($b, $only);
    if ($derive) {
        expect(Artisan::call('mp:derive', ['user' => (string) $b->id, '--all' => true]))->toBe(0);
    }
    $before = xuImpSnapshot($b);
    expect($first['created'])->toBeGreaterThan(0);

    // A gets exactly as much as B did, in rows of its own
    xuImpRun($a, $only);
    if ($derive) {
        expect(Artisan::call('mp:derive', ['user' => (string) $a->id, '--all' => true]))->toBe(0);
        expect(ActivityMetric::forUser($a)->count())->toBeGreaterThan(0)
            ->and(DailyLoad::forUser($a)->count())->toBeGreaterThan(0);
    }
    expect(xuImpShape(xuImpSnapshot($a)))->toBe(xuImpShape($before));

    // the source files change: A's run deletes and updates its own rows (and files) only
    $change($this->snapshot);
    $second = xuImpRun($a, $only);
    if ($derive) {
        expect(Artisan::call('mp:derive', ['user' => (string) $a->id, '--all' => true]))->toBe(0);
    }
    expect($second['deleted'] + $second['updated'])->toBeGreaterThan(0)
        ->and(xuImpSnapshot($b))->toBe($before);

    // nothing landed in the shared catalogue, and nobody is left in context
    expect(Food::shared()->count())->toBe(0)
        ->and(FoodPortion::shared()->count())->toBe(0)
        ->and(UserScope::userId())->toBeNull()
        ->and(DB::table('users')->count())->toBe(2);
    foreach (xuImpOwnedTables() as $table) {
        expect(DB::table($table)->whereNotIn('user_id', [$a->id, $b->id])->count())->toBe(0, $table);
    }
})->with('xu import halves');
