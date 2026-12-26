<?php

use App\Domain\Nutrition\Catalogue\CatalogueRow;
use App\Domain\Nutrition\Catalogue\CatalogueWriter;
use App\Domain\Nutrition\Catalogue\UsdaUnits;
use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Text;
use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use App\Models\MealItem;
use App\Models\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| The shared food catalogue: the USDA FoodData Central and Open Food Facts imports
| (tiny synthetic fixtures in both datasets' formats, tests/Fixtures/catalogue), what a re-run
| does, what it never touches, copy on write, the barcode lookup and the search tiers. Nothing here
| reaches the network: --download is faked.
*/

uses(RefreshDatabase::class);

const CAT_FIXTURES = __DIR__.'/../../Fixtures/catalogue';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->tmp = sys_get_temp_dir().'/mp-catalogue-test-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->tmp);
    config([
        'catalogue.path' => $this->tmp,
        'catalogue.usda.mapping' => CAT_FIXTURES.'/usda/mapping.json',
        'catalogue.usda.datasets.foundation.version' => '2026-10-29',
        'catalogue.usda.datasets.sr_legacy.version' => '2018-04',
    ]);
    $this->user = F::user();
});

afterEach(fn () => File::deleteDirectory($this->tmp));

/** A copy of the SR Legacy fixture folder (to change it between runs). */
function catSrFolder(string $tmp): string
{
    $dir = "{$tmp}/sr";
    File::copyDirectory(CAT_FIXTURES.'/usda/sr_legacy', $dir);

    return $dir;
}

/** The Foundation fixture as the release ships: a zip holding one JSON file. */
function catFoundationZip(string $tmp): string
{
    $zip = new ZipArchive;
    $path = "{$tmp}/foundation.zip";
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFile(CAT_FIXTURES.'/usda/foundation.json', 'FoodData_Central_foundation_food_json_test.json');
    $zip->close();

    return $path;
}

function catImportSr(string $path): void
{
    test()->artisan('mp:catalogue-usda', ['--only' => 'sr_legacy', '--path' => $path])->assertExitCode(0);
}

function catShared(string $dataset, string $id): ?Food
{
    return Food::shared()->where('dataset', $dataset)->where('external_id', $id)->first();
}

it('imports USDA per 100 g with units mapped, Serbian names, portions, and what is not stated left null', function () {
    catImportSr(catSrFolder($this->tmp));
    $this->artisan('mp:catalogue-usda', ['--only' => 'foundation', '--path' => catFoundationZip($this->tmp)])->assertExitCode(0);

    $grain = catShared('usda_fdc', '900001');
    expect($grain)->not->toBeNull()
        ->and($grain->user_id)->toBeNull()
        ->and($grain->name)->toBe('Sintetičko zrno, kuvano')
        ->and($grain->name_en)->toBe('Synthetic grain, cooked')
        ->and($grain->name_original)->toBe('Synthetic grain, cooked')
        ->and($grain->language)->toBe('sr')
        ->and($grain->key)->toBe('fdc-900001')
        ->and($grain->source->value)->toBe('web')
        ->and($grain->source_note)->toContain('USDA FoodData Central, SR Legacy 2018-04, FDC 900001')
        ->and($grain->dataset_version)->toBe('SR Legacy 2018-04')
        ->and($grain->licence)->toBe('CC0-1.0')
        ->and($grain->kcal)->toEqual(130.0)
        ->and($grain->protein_g)->toEqual(2.7)
        ->and($grain->carb_g)->toEqual(28.2)
        ->and($grain->fat_g)->toEqual(0.3)
        ->and($grain->fiber_g)->toEqual(0.4)
        ->and($grain->sugar_g)->toEqual(0.05)
        ->and($grain->saturated_fat_g)->toBeNull()   // not stated: null, never 0
        ->and($grain->ethanol_g)->toBeNull()
        ->and($grain->aliases)->toBe(['kuvano-zrno', 'sintetika'])
        ->and($grain->search_folded)->toContain('sinteticko zrno, kuvano')->toContain('synthetic grain, cooked');

    // household measures -> portions: a cup is a šolja, ounces need none
    $units = fn (Food $f) => FoodPortion::query()->where('food_id', $f->id)->orderBy('unit')->pluck('grams', 'unit')->map(fn ($g) => (float) $g)->all();
    expect($units($grain))->toBe(['šolja' => 158.0]);

    // sodium (mg) -> salt (g x 2.5); a size becomes "veliki komad" and, the only size, "kom"; the
    // meat a pound of chicken yields (57 g, first in the file) is no "kom"
    $breast = catShared('usda_fdc', '900002');
    expect($breast->salt_g)->toEqual(0.11)
        ->and($breast->saturated_fat_g)->toEqual(0.6)
        ->and($units($breast))->toBe(['kom' => 200.0, 'prsa' => 236.0, 'veliki komad' => 200.0]);

    // a drink of all zeros is real in a curated table; fluid ounces become its density (g per ml)
    $drink = catShared('usda_fdc', '900003');
    expect($drink->kcal)->toEqual(0.0)
        ->and($drink->language)->toBe('en')
        ->and($drink->name)->toBe('Synthetic drink, unsweetened')
        ->and($units($drink))->toBe(['ml' => round(240 / (8 * 29.5735), 3)]);

    // no energy at all: left out; a sample food the release does not list: left out; pure fat (902) is in
    expect(catShared('usda_fdc', '900004'))->toBeNull()
        ->and(catShared('usda_fdc', '800001'))->toBeNull()
        ->and(catShared('usda_fdc', '900005')?->kcal)->toEqual(902.0);

    // Foundation (JSON): Atwater specific factors before general, NLEA fat, a carbohydrate a hair
    // under zero is none, sugars from 1063, the RACC is a serving
    $legume = catShared('usda_fdc', '910001');
    expect($legume->kcal)->toEqual(116.4)
        ->and($legume->fat_g)->toEqual(0.4)
        ->and($legume->carb_g)->toEqual(0.0)
        ->and($legume->sugar_g)->toEqual(1.8)
        ->and($legume->dataset_version)->toBe('Foundation Foods 2026-10-29')
        ->and($legume->source_note)->toContain('energy: Atwater specific factors')
        ->and($units($legume))->toBe(['porcija' => 130.0, 'šolja' => 198.0])
        ->and(catShared('usda_fdc', '910002'))->toBeNull();
});

it('re-runs idempotently: nothing new, nothing rewritten; a changed figure is updated by its id, server-side', function () {
    $dir = catSrFolder($this->tmp);
    catImportSr($dir);
    $grain = catShared('usda_fdc', '900001');
    $count = Food::shared()->count();
    $portions = FoodPortion::shared()->count();
    $stamp = $grain->updated_at;

    $this->travel(5)->minutes();
    catImportSr($dir);
    expect(Food::shared()->count())->toBe($count)
        ->and(FoodPortion::shared()->count())->toBe($portions)
        ->and(catShared('usda_fdc', '900001')->updated_at->equalTo($stamp))->toBeTrue();

    // the dataset corrects a figure: the same row (same id) takes it
    File::put("{$dir}/food_nutrient.csv", str_replace('"1","900001","1008","130"', '"1","900001","1008","131"', File::get("{$dir}/food_nutrient.csv")));
    catImportSr($dir);
    $again = catShared('usda_fdc', '900001');
    expect($again->id)->toBe($grain->id)
        ->and($again->kcal)->toEqual(131.0)
        ->and(Food::shared()->count())->toBe($count);
});

it('never touches a user\'s own food, not even their copy of a catalogue row or one with the same key and barcode', function () {
    $mine = F::food($this->user, 'Sintetičko zrno, kuvano', 900.0, 1.0, 1.0, 1.0, ['key' => 'fdc-900001', 'barcode' => '8600000000017']);
    $before = $mine->fresh()->toArray();
    catImportSr(catSrFolder($this->tmp));
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);

    $shared = catShared('usda_fdc', '900001');
    $copy = $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$shared->id}/copy", ['kcal' => 140])->assertCreated()->json('food');
    $copyBefore = Food::query()->withoutGlobalScopes()->find($copy['id'])->toArray();

    catImportSr(catSrFolder($this->tmp.'/again'));
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-14'])->assertExitCode(0);

    expect(Food::query()->withoutGlobalScopes()->find($mine->id)->toArray())->toBe($before)
        ->and(Food::query()->withoutGlobalScopes()->find($copy['id'])->toArray())->toBe($copyBefore)
        ->and(Food::query()->withoutGlobalScopes()->whereNotNull('user_id')->count())->toBe(2);
});

it('withdraws what a new release no longer has: retired when someone uses it, deleted when nobody does, restored when it returns', function () {
    $dir = catSrFolder($this->tmp);
    catImportSr($dir);
    $grain = catShared('usda_fdc', '900001');   // a meal will use it
    $breast = catShared('usda_fdc', '900002');  // starred by someone
    $drink = catShared('usda_fdc', '900003');   // nobody's
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $grain->id, 'amount' => 150, 'slot' => 'lunch'])->assertCreated();
    $other = F::user();
    $this->actingAs($other)->putJson("/api/v1/nutrition/foods/{$breast->id}/favourite")->assertOk();

    // the next release has none of the three
    $keep = fn (string $file) => File::put("{$dir}/{$file}", implode("\n", array_filter(explode("\n", File::get("{$dir}/{$file}")),
        fn ($l) => ! preg_match('/"9000(01|02|03)"/', $l))));
    $keep('food.csv');
    config(['catalogue.usda.datasets.sr_legacy.version' => '2019-01']);
    catImportSr($dir);

    $grainNow = Food::query()->withoutGlobalScopes()->find($grain->id);
    expect($grainNow)->not->toBeNull()
        ->and($grainNow->archived_at)->not->toBeNull()
        ->and($grainNow->withdrawn_at)->not->toBeNull()
        ->and(Food::query()->withoutGlobalScopes()->find($breast->id)?->archived_at)->not->toBeNull()
        ->and(Food::query()->withoutGlobalScopes()->find($drink->id))->toBeNull()                 // deleted
        ->and(FoodPortion::query()->withoutGlobalScopes()->where('food_id', $drink->id)->count())->toBe(0)
        ->and(MealItem::query()->withoutGlobalScopes()->where('food_id', $grain->id)->count())->toBe(1) // the meal keeps its link
        ->and(FoodFavourite::query()->withoutGlobalScopes()->where('food_id', $breast->id)->count())->toBe(1)
        ->and(catShared('usda_fdc', '900005')->dataset_version)->toBe('SR Legacy 2019-01');

    // a retired row leaves search; it comes back with the release that has it again
    $names = fn () => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=sinteticko')->json('foods'))->pluck('name')->all();
    expect($names())->not->toContain('Sintetičko zrno, kuvano');
    File::copy(CAT_FIXTURES.'/usda/sr_legacy/food.csv', "{$dir}/food.csv");
    config(['catalogue.usda.datasets.sr_legacy.version' => '2020-01']);
    catImportSr($dir);
    expect(Food::query()->withoutGlobalScopes()->find($grain->id)->archived_at)->toBeNull()
        ->and(Food::query()->withoutGlobalScopes()->find($grain->id)->withdrawn_at)->toBeNull()
        ->and($names())->toContain('Sintetičko zrno, kuvano');
});

it('imports Open Food Facts products of the region only, label or web by completeness, junk left out, units mapped', function () {
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);

    expect(Food::shared()->where('dataset', 'off')->orderBy('external_id')->pluck('external_id')->all())
        ->toBe(['3830000000033', '3870000000025', '3890000000108', '8600000000017', '8600000000123']);

    // a name the app cannot read (a few signs, another script) gives way to a readable generic
    // name; with neither the product is junk
    expect(catShared('off', '8600000000123')->name)->toBe('Probni kreker')
        ->and(catShared('off', '8600000000123')->name_original)->toBe('Probni kreker')
        ->and(catShared('off', '8600000000130'))->toBeNull();

    $yog = catShared('off', '8600000000017');
    expect($yog->name)->toBe('Probni jogurt 2,8%')
        ->and($yog->brand)->toBe('Probna mlekara')
        ->and($yog->barcode)->toBe('8600000000017')
        ->and($yog->source->value)->toBe('label')          // complete, photographed, all seven EU figures
        ->and($yog->licence)->toBe('ODbL-1.0')
        ->and($yog->attribution)->toBe('Open Food Facts')
        ->and($yog->dataset_version)->toBe('2026-11-13')
        ->and($yog->language)->toBeNull()                   // the export does not say
        ->and($yog->fiber_g)->toBeNull()
        ->and($yog->salt_g)->toEqual(0.12)
        ->and(FoodPortion::query()->where('food_id', $yog->id)->orderBy('unit')->get(['unit', 'grams', 'note'])->toArray())
        ->toBe([['unit' => 'pakovanje', 'grams' => 180.0, 'note' => null], ['unit' => 'porcija', 'grams' => 180.0, 'note' => '180 g']]);

    // Cyrillic in Latin (the original kept), kcal from kJ, salt from sodium, incomplete -> web
    $biscuit = catShared('off', '3870000000025');
    expect($biscuit->name)->toBe('Probni keks')
        ->and($biscuit->name_original)->toBe('Пробни кекс')
        ->and($biscuit->brand)->toBe('Probna fabrika')
        ->and($biscuit->kcal)->toEqual(round(1966 / 4.184, 2))
        ->and($biscuit->salt_g)->toEqual(0.5)
        ->and($biscuit->source->value)->toBe('web');
    // alcohol % vol -> grams
    expect(catShared('off', '3830000000033')->ethanol_g)->toEqual(3.95);
    expect(FoodPortion::query()->where('food_id', catShared('off', '3890000000108')->id)->where('unit', 'porcija')->value('note'))->toBe('1 kašika (15 g)');
    // a food is counted in its serving, never in a big package (a 350 g jar is no default)
    $countable = fn (string $code) => $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/'.catShared('off', $code)->id)->json('countable.unit');
    expect($countable('3890000000108'))->toBe('porcija')
        ->and($countable('8600000000017'))->toBe('porcija');

    // the same file gzip'd reads the same; a re-run changes nothing
    $gz = "{$this->tmp}/products.tsv.gz";
    File::put($gz, gzencode(File::get(CAT_FIXTURES.'/off/products.tsv')));
    $before = Food::shared()->where('dataset', 'off')->pluck('updated_at', 'id')->map(fn ($d) => (string) $d)->all();
    $this->artisan('mp:catalogue-off', ['--path' => $gz, '--dump-date' => '2026-11-13'])->assertExitCode(0);
    expect(Food::shared()->where('dataset', 'off')->pluck('updated_at', 'id')->map(fn ($d) => (string) $d)->all())->toBe($before);
});

it('streams the dump with --download, keeps only the filtered lines, and records the dump date', function () {
    $lines = explode("\n", trim(File::get(CAT_FIXTURES.'/off/products.tsv')));
    // two gzip members back to back, as a concatenated stream would be
    $body = gzencode(implode("\n", array_slice($lines, 0, 4))."\n").gzencode(implode("\n", array_slice($lines, 4))."\n");
    Http::fake(['*' => Http::response($body, 200, ['Last-Modified' => 'Fri, 13 Nov 2026 10:12:03 GMT', 'Content-Length' => (string) strlen($body)])]);

    $this->artisan('mp:catalogue-off', ['--download' => true])->assertExitCode(0);

    expect(Food::shared()->where('dataset', 'off')->count())->toBe(5)
        ->and(catShared('off', '8600000000017')->dataset_version)->toBe('2026-11-13');
    $extract = "{$this->tmp}/off/off-region-2026-11-13.tsv.gz";
    expect(is_file($extract))->toBeTrue()
        ->and(is_file("{$extract}.meta.json"))->toBeTrue();
    $kept = explode("\n", trim(gzdecode(File::get($extract))));
    expect($kept[0])->toBe($lines[0])                               // the header
        ->and(count($kept))->toBe(1 + 11)                            // the products of the region, verbatim
        ->and(implode("\n", $kept))->not->toContain('4000000000046'); // nothing sold elsewhere
    expect(json_decode(File::get("{$extract}.meta.json"), true))->toMatchArray(['version' => '2026-11-13', 'dataset' => 'off']);
});

it('copies a shared food on write: the user\'s own copy takes the edit, provenance kept, the catalogue and the diary untouched', function () {
    catImportSr(catSrFolder($this->tmp));
    $shared = catShared('usda_fdc', '900002');
    $meal = $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $shared->id, 'amount' => 100, 'slot' => 'lunch'])
        ->assertCreated()->json('meal');

    $this->actingAs($this->user)->patchJson("/api/v1/nutrition/foods/{$shared->id}", ['kcal' => 125])->assertForbidden()->assertJson(['code' => 'shared_food_readonly']);
    $res = $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$shared->id}/copy", ['client_id' => 'copy-client-0001', 'kcal' => 125, 'name' => 'Moja prsa'])
        ->assertCreated();
    $copy = $res->json('food');
    expect($copy)->toMatchArray(['own' => true, 'name' => 'Moja prsa', 'copied_from_id' => $shared->id, 'source' => 'athlete'])
        ->and($copy['per_100g']['kcal'])->toEqual(125.0)
        ->and($copy['per_100g']['protein_g'])->toEqual(22.5)        // what was not edited came along
        ->and($copy['key'])->not->toBe($shared->key)
        ->and($copy['provenance'])->toMatchArray(['dataset' => 'usda_fdc', 'external_id' => '900002', 'licence' => 'CC0-1.0'])
        ->and($copy['source_note'])->toBeNull()                       // no note of ours: provenance says it, in the reader's language
        ->and(collect($copy['portions'])->pluck('own')->unique()->all())->toBe([true])
        ->and(collect($copy['portions'])->pluck('unit')->sort()->values()->all())->toBe(['kom', 'prsa', 'veliki komad']);

    // asked again (the outbox, a second tab): the same copy
    $again = $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$shared->id}/copy", ['client_id' => 'copy-client-0002'])->assertOk();
    expect($again->json('food.id'))->toBe($copy['id'])->and($again->json('replayed'))->toBeTrue();

    // the catalogue row, the diary's link and its frozen numbers stay as they were
    $fresh = Food::query()->withoutGlobalScopes()->find($shared->id);
    expect($fresh->kcal)->toEqual(120.0)->and($fresh->name)->toBe('Sintetička prsa, sirova')
        ->and(MealItem::query()->withoutGlobalScopes()->where('meal_id', $meal['id'])->value('food_id'))->toBe($shared->id);

    // the shared detail names the copy; search offers the copy instead of the original
    expect($this->actingAs($this->user)->getJson("/api/v1/nutrition/foods/{$shared->id}")->json('own_copy_id'))->toBe($copy['id']);
    $names = collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=prsa')->json('foods'))->pluck('id')->all();
    expect($names)->toContain($copy['id'])->not->toContain($shared->id);

    // copying one's own food is not a thing
    $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$copy['id']}/copy", [])->assertStatus(422)->assertJsonPath('errors.food', ['not_shared']);
});

it('never shows one user\'s copy to another, and their search still has the catalogue row', function () {
    catImportSr(catSrFolder($this->tmp));
    $shared = catShared('usda_fdc', '900002');
    $copy = $this->actingAs($this->user)->postJson("/api/v1/nutrition/foods/{$shared->id}/copy", ['name' => 'Moja prsa'])->assertCreated()->json('food');
    $other = F::user();
    freshGuards();

    $this->actingAs($other)->getJson("/api/v1/nutrition/foods/{$copy['id']}")->assertNotFound();
    $this->actingAs($other)->postJson("/api/v1/nutrition/foods/{$copy['id']}/copy", [])->assertNotFound();
    $ids = collect($this->actingAs($other)->getJson('/api/v1/nutrition/foods/search?q=prsa')->json('foods'))->pluck('id')->all();
    expect($ids)->toContain($shared->id)->not->toContain($copy['id'])
        ->and($this->actingAs($other)->getJson("/api/v1/nutrition/foods/{$shared->id}")->json('own_copy_id'))->toBeNull();

    // the database refuses a copy pointing at another user's food
    $theirs = F::food($other, 'Njihova', 100.0, 1.0, 1.0, 1.0);
    $state = function () use ($theirs) {
        try {
            DB::transaction(fn () => UserScope::actingAs($this->user, fn () => Food::query()->create(['key' => 'kradja', 'name' => 'Krađa', 'kcal' => 1, 'copied_from_id' => $theirs->id])));
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'accepted';
    };
    expect($state())->toBe('23503');
});

it('finds a food by barcode: one\'s own first, then the catalogue, with or without leading zeros; 404 when unknown', function () {
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);
    $shared = catShared('off', '8600000000017');

    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/8600000000017')->assertOk()
        ->assertJsonPath('match', 'catalogue')->assertJsonPath('food.id', $shared->id)
        ->assertJsonPath('food.provenance.dataset', 'off')->assertJsonPath('food.provenance.url', 'https://world.openfoodfacts.org/product/8600000000017');
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/1234567890123')->assertNotFound()->assertJson(['code' => 'not_found']);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/12ab')->assertNotFound(); // not a code: the router's 404

    // another user's own food with the code is never found; one's own is found first
    $other = F::user();
    F::food($other, 'Njihov jogurt', 50.0, 3.0, 4.0, 1.0, ['barcode' => '8600000000017']);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/8600000000017')->assertJsonPath('food.id', $shared->id);
    $mine = F::food($this->user, 'Moj jogurt', 60.0, 3.0, 4.0, 2.0, ['barcode' => '08600000000017']);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/8600000000017')->assertOk()
        ->assertJsonPath('match', 'own')->assertJsonPath('food.id', $mine->id)->assertJsonPath('others.0.id', $shared->id);
    // a UPC typed without its leading zero finds the EAN-13
    F::food($this->user, 'Uvozni sok', 40.0, 0.0, 10.0, 0.0, ['barcode' => '0012345678905']);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/012345678905')->assertJsonPath('food.name', 'Uvozni sok');
});

it('ranks own foods, then Serbian catalogue names, then regional products, then English-only rows; prefix before contains', function () {
    catImportSr(catSrFolder($this->tmp));
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);
    F::food($this->user, 'Moje sintetičko jelo', 200.0, 10.0, 20.0, 5.0);
    Food::factory()->shared()->create(['key' => 'synthetic-english', 'name' => 'Synthetic snack, english only', 'dataset' => 'usda_fdc', 'external_id' => '999999', 'language' => 'en', 'kcal' => 400.0]);
    $search = fn (string $q) => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q='.urlencode($q).'&limit=50')->assertOk()->json('foods'));

    // "sint" (folded both ways: sintetičko/sinteticko): own, then sr catalogue (a name that starts with it first)
    expect($search('sint')->pluck('name')->take(3)->all())->toBe(['Moje sintetičko jelo', 'Sintetička prsa, sirova', 'Sintetičko zrno, kuvano']);
    // an English word finds the Serbian row by its English name; regional products, then English-only rows
    $synthetic = $search('synthetic')->pluck('name')->all();
    expect(array_search('Sintetičko zrno, kuvano', $synthetic, true))->toBeLessThan(array_search('Synthetic snack, english only', $synthetic, true));
    $found = $search('prob')->pluck('name')->all();
    expect($found)->toContain('Probni jogurt 2,8%', 'Probni keks', 'Probno pivo', 'Probni ajvar');
    // an alias, and Cyrillic typed for a Latin name
    expect($search('probna piletina')->pluck('name')->all())->toBe(['Sintetička prsa, sirova'])
        ->and($search('кекс')->pluck('name')->all())->toBe(['Probni keks'])
        ->and($search('keks')->first()['provenance']['dataset'])->toBe('off');
    // one or two letters reach the catalogue only by the start of a name
    expect($search('pr')->pluck('name')->all())->toContain('Probni jogurt 2,8%')->not->toContain('Sintetička prsa, sirova');
    // within a tier, prefix before contains
    Food::factory()->shared()->create(['key' => 'syn-a', 'name' => 'Jogurt probni', 'kcal' => 60.0]);
    Food::factory()->shared()->create(['key' => 'syn-b', 'name' => 'Grčki jogurt probni', 'kcal' => 90.0]);
    expect($search('jogurt')->pluck('name')->take(2)->all())->toBe(['Jogurt probni', 'Grčki jogurt probni']);
});

it('lists the pantry as one\'s own foods plus the catalogue rows one uses; a search reaches the whole catalogue', function () {
    catImportSr(catSrFolder($this->tmp));
    F::food($this->user, 'Moja ovsena kaša', 380.0, 13.0, 60.0, 7.0);
    $starred = catShared('usda_fdc', '900002');
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/foods/{$starred->id}/favourite")->assertOk();

    $list = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods')->assertOk();
    expect(collect($list->json('foods'))->pluck('name')->all())->toBe(['Moja ovsena kaša', 'Sintetička prsa, sirova'])
        ->and($list->json('scope'))->toBe('pantry')
        ->and($list->json('pantry'))->toBe(['foods' => 2, 'own' => 1, 'catalogue' => Food::shared()->whereNull('archived_at')->count()]);
    $found = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?q=sint')->assertOk();
    expect($found->json('scope'))->toBe('all')->and($found->json('total'))->toBe(2);
    $all = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?scope=all&limit=200')->assertOk();
    expect($all->json('total'))->toBe(1 + Food::shared()->count());
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?scope=everything')->assertOk()->assertJsonPath('filters.unreadable', ['scope']);
});

it('lets meals, recipes, stars and shopping lines point at a catalogue row (the owner triggers allow shared targets)', function () {
    catImportSr(catSrFolder($this->tmp));
    $grain = catShared('usda_fdc', '900001');

    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $grain->id, 'amount' => 1, 'unit' => 'šolja', 'slot' => 'lunch'])
        ->assertCreated()->assertJsonPath('meal.items.0.grams', 158);
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/recipes', ['name' => 'Probni recept', 'servings' => 2, 'items' => [['food_id' => $grain->id, 'grams' => 300]]])
        ->assertCreated()->assertJsonPath('recipe.loggable', true);
    $this->actingAs($this->user)->putJson("/api/v1/nutrition/foods/{$grain->id}/favourite")->assertOk();
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/shopping/items', ['name' => 'Zrno', 'food_id' => $grain->id, 'quantity' => 500, 'unit' => 'g'])->assertCreated();
    // a portion of one's own on it, too
    UserScope::actingAs($this->user, fn () => FoodPortion::query()->create(['food_id' => $grain->id, 'unit' => 'tanjir', 'grams' => 250, 'source' => 'athlete']));
    expect(FoodPortion::query()->withoutGlobalScopes()->where('food_id', $grain->id)->whereNotNull('user_id')->count())->toBe(1);
});

it('reads plan and wish sentences against one\'s own foods first, then the curated catalogue by an exact name', function () {
    catImportSr(catSrFolder($this->tmp));
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);
    $wish = fn (string $text) => $this->actingAs($this->user)->postJson('/api/v1/nutrition/plan/wishes', ['text' => $text])->assertCreated()->json('wish');

    // a catalogue alias, exactly: costed from the catalogue (130 kcal per 100 g)
    expect($wish('200 g kuvano zrno')['kcal'])->toEqual(260.0);
    // a branded product's free-text name is never read into a sentence
    expect($wish('100 g probni keks')['unresolved'][0]['reason'] ?? null)->toBe('no_food');
    // one's own food of that name wins over the catalogue
    F::food($this->user, 'Kuvano zrno', 100.0, 3.0, 20.0, 1.0);
    expect($wish('200 g kuvano zrno')['kcal'])->toEqual(200.0);
});

it('never reads a yield from a pound as one piece; one chop cooked from one raw stays', function () {
    expect(UsdaUnits::portion(1, 'undetermined', 'unit (yield from 1 lb ready-to-cook chicken)', '', 57.0))->toBeNull()
        ->and(UsdaUnits::portion(1, '', 'piece, cooked, excluding refuse (yield from 1 lb raw meat with refuse)', '', 240.0))->toBeNull()
        ->and(UsdaUnits::portion(1, '', 'unit, cooked (yield from 1 lb raw meat)', '', 300.0))->toBeNull()
        ->and(UsdaUnits::portion(1, '', 'chop, excluding refuse (yield from 1 raw chop, with refuse, weighing 150 g)', '', 110.0))
        ->toMatchArray(['unit' => 'kotlet', 'grams' => 110.0])
        ->and(UsdaUnits::portion(1, '', 'piece', '', 30.0))->toMatchArray(['unit' => 'kom', 'grams' => 30.0]);
});

it('finds a food by every word in any order, punctuation or not, in the search and in Namirnice', function () {
    Food::factory()->shared()->create(['key' => 'syn-krompir', 'name' => 'Krompir, kuvan (oljušten)', 'kcal' => 86.0, 'dataset' => 'usda_fdc', 'external_id' => '990001', 'language' => 'sr']);
    Food::factory()->shared()->create(['key' => 'syn-hleb', 'name' => 'Integralni hleb', 'kcal' => 250.0, 'dataset' => 'usda_fdc', 'external_id' => '990002', 'language' => 'sr']);
    Food::factory()->shared()->create(['key' => 'syn-feta', 'name' => 'Beli sir (FETA)', 'brand' => 'Probna mlekara', 'kcal' => 260.0, 'dataset' => 'off', 'external_id' => '8600000000901']);
    Food::factory()->shared()->create(['key' => 'syn-mleko', 'name' => 'Mleko 2.8%', 'kcal' => 60.0, 'dataset' => 'off', 'external_id' => '8600000000902']);
    $search = fn (string $q) => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q='.urlencode($q))->assertOk()->json('foods'))->pluck('name')->all();

    expect($search('krompir kuvan'))->toBe(['Krompir, kuvan (oljušten)'])      // a comma in the name
        ->and($search('kuvan krompir'))->toBe(['Krompir, kuvan (oljušten)'])   // another order
        ->and($search('krompir, kuvan'))->toBe(['Krompir, kuvan (oljušten)'])  // a comma typed
        ->and($search('oljušten krompir'))->toBe(['Krompir, kuvan (oljušten)']) // a word in brackets
        ->and($search('hleb integralni'))->toBe(['Integralni hleb'])
        ->and($search('sir feta'))->toBe(['Beli sir (FETA)'])
        ->and($search('mlekara feta'))->toBe(['Beli sir (FETA)'])               // the brand is a spelling too
        ->and($search('krompir pečen'))->toBe([])                               // every word, not any
        ->and($search('mleko 2,8'))->toBe(['Mleko 2.8%'])                       // a decimal with either separator
        ->and($search('2,8 mleko'))->toBe(['Mleko 2.8%'])
        ->and($search(', -'))->toBe([]);                                        // no words: nothing
    // a word of one or two letters narrows what a longer word found
    expect($search('hleb i'))->toBe(['Integralni hleb'])
        ->and($search('hleb x'))->toBe([]);
    // Namirnice's search reads the text the same way
    $list = $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods?q='.urlencode('kuvan krompir'))->assertOk();
    expect(collect($list->json('foods'))->pluck('name')->all())->toBe(['Krompir, kuvan (oljušten)'])->and($list->json('total'))->toBe(1);
});

it('ranks a strong match in any tier before a weak one in a better tier; own foods always first', function () {
    $sr = fn (string $key, string $name, array $more = []) => Food::factory()->shared()->create(['key' => $key, 'name' => $name, 'kcal' => 300.0, 'dataset' => 'usda_fdc', 'external_id' => (string) crc32($key), 'language' => 'sr', ...$more]);
    $off = fn (string $code, string $name, array $more = []) => Food::factory()->shared()->create(['key' => "off-{$code}", 'name' => $name, 'kcal' => 300.0, 'dataset' => 'off', 'external_id' => $code, 'barcode' => $code, ...$more]);
    $sr('syn-secer', 'Smeđi šećer');                   // contains "med" inside a word
    $sr('syn-dinja', 'Dinja, medna');                  // a word starts with it
    $sr('syn-medenjaci', 'Medenjaci');                 // the name starts with it
    $off('8600000000801', 'Med', ['brand' => 'Probni pčelar']);
    $sr('syn-feta', 'Feta', ['aliases' => ['sir-feta']]);
    $off('8600000000802', 'Beli sir (FETA)');
    F::food($this->user, 'Moj domaći med', 304.0, 0.3, 82.0, 0.0);
    $search = fn (string $q) => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q='.urlencode($q))->assertOk()->json('foods'))->pluck('name')->all();

    // own; then strong matches by tier (the Serbian catalogue, then the products); then the weak one
    expect($search('med'))->toBe(['Moj domaći med', 'Medenjaci', 'Dinja, medna', 'Med', 'Smeđi šećer']);
    // an alias that is exactly the text is a strong match: the Serbian row before the product
    expect($search('sir feta'))->toBe(['Feta', 'Beli sir (FETA)']);
});

it('shows a product repeated under several barcodes once in a search; the barcode still finds each', function () {
    $make = fn (string $code, string $source, array $more = []) => Food::factory()->shared()->create([
        'key' => "off-{$code}", 'name' => 'Probna plazma', 'brand' => 'Probni pekar', 'dataset' => 'off', 'external_id' => $code, 'barcode' => $code,
        'kcal' => 430.0, 'protein_g' => 11.0, 'carb_g' => 68.0, 'fat_g' => 12.0, 'source' => $source, ...$more]);
    $web = $make('8600000000701', 'web');
    $label = $make('8600000000702', 'label');
    $make('8600000000703', 'label');
    $other = $make('8600000000704', 'label', ['kcal' => 457.0]);  // other figures: another row
    $rows = fn () => collect($this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/search?q=plazma')->assertOk()->json('foods'));

    expect($rows()->pluck('id')->all())->toBe([$label->id, $other->id]);  // label before web, then the oldest
    // the one the user logged stands for the group
    $this->actingAs($this->user)->postJson('/api/v1/nutrition/meals', ['kind' => 'food', 'food_id' => $web->id, 'amount' => 30, 'slot' => 'snack'])->assertCreated();
    expect($rows()->pluck('id')->all())->toContain($web->id)->not->toContain($label->id);
    $this->actingAs($this->user)->getJson('/api/v1/nutrition/foods/barcode/8600000000703')->assertOk()->assertJsonPath('food.barcode', '8600000000703');
});

it('reads a plan line against the curated catalogue once per pantry; two curated rows with one spelling mean neither', function () {
    catImportSr(catSrFolder($this->tmp));
    Food::factory()->shared()->create(['key' => 'syn-a', 'name' => 'Probni pasulj A', 'aliases' => ['pasulj'], 'kcal' => 100.0, 'dataset' => 'usda_fdc', 'external_id' => '990011', 'language' => 'sr']);
    Food::factory()->shared()->create(['key' => 'syn-b', 'name' => 'Probni pasulj B', 'aliases' => ['pasulj'], 'kcal' => 120.0, 'dataset' => 'usda_fdc', 'external_id' => '990012', 'language' => 'sr']);
    $read = UserScope::actingAs($this->user, function () {
        $pantry = Pantry::load();
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $out = [$pantry->readLine('200 g kuvano zrno'), $pantry->readLine('100 g sintetika'), $pantry->readLine('100 g pasulj'), $pantry->readLine('100 g nepostojece')];

        return [$out, $queries];
    });
    [[$grain, $alias, $twice, $none], $queries] = $read;
    expect($grain['kcal'])->toEqual(260.0)
        ->and($alias['food_id'])->toBe($grain['food_id'])
        ->and($twice['reason'])->toBe('no_food')
        ->and($none['reason'])->toBe('no_food')
        ->and($queries)->toBeLessThanOrEqual(3);   // the spellings once, then the one food and its portions
});

it('withdraws a product a re-read of the same dump no longer accepts', function () {
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);
    $biscuit = catShared('off', '3870000000025');
    // the same dump read again, the biscuit's name now unreadable: it goes (nobody uses it)
    $tsv = str_replace("\tПробни кекс\t", "\t?\t", File::get(CAT_FIXTURES.'/off/products.tsv'));
    File::put("{$this->tmp}/same.tsv", $tsv);
    $this->artisan('mp:catalogue-off', ['--path' => "{$this->tmp}/same.tsv", '--dump-date' => '2026-11-13'])->assertExitCode(0);
    expect(Food::query()->withoutGlobalScopes()->find($biscuit->id))->toBeNull()
        ->and(catShared('off', '8600000000017'))->not->toBeNull();
});

it('never withdraws on a short read: a cut gzip stream, a body short of its length, a region that shrank', function () {
    $this->artisan('mp:catalogue-off', ['--path' => CAT_FIXTURES.'/off/products.tsv', '--dump-date' => '2026-11-13'])->assertExitCode(0);
    $before = Food::shared()->where('dataset', 'off')->count();
    $gz = gzencode(File::get(CAT_FIXTURES.'/off/products.tsv'));

    // the gzip stream stops in the middle of its member
    File::put("{$this->tmp}/cut.tsv.gz", substr($gz, 0, (int) (strlen($gz) * 0.6)));
    $this->artisan('mp:catalogue-off', ['--path' => "{$this->tmp}/cut.tsv.gz", '--dump-date' => '2026-11-14'])->assertExitCode(1);
    // the download ends before its Content-Length (one fake answers with whatever $next is)
    $next = null;
    Http::fake(function () use (&$next) {
        return $next;
    });
    $next = Http::response($gz, 200, ['Last-Modified' => 'Sat, 14 Nov 2026 10:00:00 GMT', 'Content-Length' => (string) (strlen($gz) + 5000)]);
    $this->artisan('mp:catalogue-off', ['--download' => true])->assertExitCode(1);
    expect(Food::shared()->where('dataset', 'off')->count())->toBe($before)
        ->and(Food::shared()->where('dataset', 'off')->where('dataset_version', '<>', '2026-11-13')->count())->toBe(0)
        ->and(glob("{$this->tmp}/off/*") ?: [])->toBe([]);

    // a good download keeps its extract and counts the region
    $next = Http::response($gz, 200, ['Last-Modified' => 'Sat, 14 Nov 2026 10:00:00 GMT', 'Content-Length' => (string) strlen($gz)]);
    $this->artisan('mp:catalogue-off', ['--download' => true])->assertExitCode(0);
    expect(is_file("{$this->tmp}/off/off-region-2026-11-14.tsv.gz.meta.json"))->toBeTrue();
    // the next dump has a third of the region: refused (nothing withdrawn, the extract kept) unless forced
    $lines = explode("\n", trim(File::get(CAT_FIXTURES.'/off/products.tsv')));
    $small = gzencode(implode("\n", array_slice($lines, 0, 4))."\n");
    $next = Http::response($small, 200, ['Last-Modified' => 'Sun, 15 Nov 2026 10:00:00 GMT', 'Content-Length' => (string) strlen($small)]);
    $this->artisan('mp:catalogue-off', ['--download' => true])->assertExitCode(1);
    expect(Food::shared()->where('dataset', 'off')->count())->toBe($before)
        ->and(is_file("{$this->tmp}/off/off-region-2026-11-14.tsv.gz"))->toBeTrue()
        ->and(is_file("{$this->tmp}/off/off-region-2026-11-15.tsv.gz"))->toBeFalse();
    $next = Http::response($small, 200, ['Last-Modified' => 'Sun, 15 Nov 2026 10:00:00 GMT', 'Content-Length' => (string) strlen($small)]);
    $this->artisan('mp:catalogue-off', ['--download' => true, '--force' => true])->assertExitCode(0);
    expect(Food::shared()->where('dataset', 'off')->count())->toBe(3);
});

it('keeps the committed Serbian names well formed: numeric ids, one food per name or alias', function () {
    $data = json_decode(File::get(database_path('catalogue/usda-sr.json')), true, 32, JSON_THROW_ON_ERROR);
    $foods = $data['foods'];
    expect(count($foods))->toBeGreaterThanOrEqual(800);
    $seen = [];
    foreach ($foods as $id => $entry) {
        expect((string) $id)->toMatch('/^\d+$/')
            ->and($entry['name'] ?? null)->toBeString()->not->toBe('')
            ->and($entry['en'] ?? null)->toBeString();
        foreach ([$entry['name'], ...($entry['aliases'] ?? [])] as $spelling) {
            $folded = Text::fold(str_replace('-', ' ', $spelling));
            expect($seen[$folded] ?? $id)->toBe($id, "\"{$spelling}\" names two foods");
            $seen[$folded] = $id;
        }
    }
});

it('gives a name without letters the one word that names no food, and never files it as an alias', function () {
    expect(Text::slug(''))->toBe('unknown')->and(Text::slug(' ?! '))->toBe('unknown')->and(Text::slug(null))->toBe('unknown');

    $writer = new CatalogueWriter('usda_fdc');
    $writer->add(new CatalogueRow('usda_fdc', '990020', 'test', 'Synthetic oats', ['kcal' => 380.0], 'web', 'synthetic', 'CC0-1.0', 'synthetic', aliases: ['ovas', '?!', 'nepoznato']));
    $writer->flush();
    expect(catShared('usda_fdc', '990020')->aliases)->toBe(['ovas']);
});
