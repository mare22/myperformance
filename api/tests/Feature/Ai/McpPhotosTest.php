<?php

use App\Domain\Photos\PhotoFiles;
use App\Domain\Photos\PhotoImages;
use App\Domain\Photos\PhotoStore;
use App\Models\AiRunToken;
use App\Models\Food;
use App\Models\Meal;
use App\Models\Photo;
use App\Models\Scopes\UserScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Nutrition\NutritionFixture;

/*
| Processing sees a meal's photos: meal_to_cost hands them to the model as MCP image content after the
| meal's JSON, each after a caption naming it and its kind, at the size the model reads, and says
| which were sent. Synthetic pictures (tests/Fixtures/photos); today is Wednesday 2026-06-17.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    File::deleteDirectory(PhotoStore::root());
    $this->travelTo(NutritionFixture::NOW_UTC);
    $this->user = NutritionFixture::user();
    NutritionFixture::goal($this->user);
});

afterEach(fn () => File::deleteDirectory(PhotoStore::root()));

/** A waiting meal of $user with these photos ([fixture => kind]), uploaded and attached through the API. */
function mealWithPhotos($user, string $sentence, array $photos): Meal
{
    test()->actingAs($user);
    $ids = [];
    foreach ($photos as $file => $kind) {
        $tmp = tempnam(sys_get_temp_dir(), 'mp-photo-');
        copy(base_path('tests/Fixtures/photos/'.$file), $tmp);
        $ids[] = ['id' => test()->post('/api/v1/photos', ['file' => new UploadedFile($tmp, $file, null, null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->json('photo.id'), 'kind' => $kind];
    }
    $id = test()->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'dinner', 'sentence' => $sentence, 'photos' => $ids])
        ->assertCreated()->json('meal.id');
    freshGuards();

    return Meal::query()->acrossUsers()->findOrFail($id);
}

function photoMealToken(Meal $meal): string
{
    return McpFixture::token($meal->user()->firstOrFail(), AiRunToken::SCOPE_MEAL_PARSE, $meal);
}

it('hands the model the meal\'s photos as image content after its JSON, each with its caption', function () {
    $meal = mealWithPhotos($this->user, 'pola ovoga', ['label-48x64.png' => 'food_label', 'meal-64x48.jpg' => 'meal']);
    $result = McpFixture::tool(photoMealToken($meal), 'meal_to_cost');

    expect($result['isError'])->toBeFalse()
        ->and(array_column($result['content'], 'type'))->toBe(['text', 'text', 'image', 'text', 'image']);
    $json = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    $photos = Photo::query()->acrossUsers()->where('photoable_id', $meal->id)->orderBy('position')->get();
    expect($json['meal']['sentence'])->toBe('pola ovoga')
        ->and($json['meal'])->not->toHaveKey('photos') // the URLs mean nothing to the model
        ->and($json['photos'])->toHaveCount(2)
        ->and($json['photos'][0])->toMatchArray(['id' => $photos[0]->id, 'kind' => 'food_label', 'what' => 'a nutrition label', 'sent' => true, 'reason' => null, 'width' => 48, 'height' => 64])
        ->and($json['photos'][1])->toMatchArray(['id' => $photos[1]->id, 'kind' => 'meal', 'what' => 'the dish', 'sent' => true]);

    expect($result['content'][1]['text'])->toBe("Photo {$photos[0]->id} (food_label: a nutrition label), 48x64:")
        ->and($result['content'][2]['mimeType'])->toBe('image/png')
        ->and(base64_decode($result['content'][2]['data']))->toBe(file_get_contents(base_path('tests/Fixtures/photos/label-48x64.png')))
        ->and($result['content'][3]['text'])->toBe("Photo {$photos[1]->id} (meal: the dish), 64x48:")
        ->and($result['content'][4]['mimeType'])->toBe('image/jpeg')
        ->and(base64_decode($result['content'][4]['data']))->toBe(file_get_contents(base_path('tests/Fixtures/photos/meal-64x48.jpg')));
});

it('sends a photo above 1568 px at 1568 px where PHP can resize, else the original', function () {
    $meal = mealWithPhotos($this->user, '', ['label-1200x1600.jpg' => 'food_label']);
    $result = McpFixture::tool(photoMealToken($meal), 'meal_to_cost');
    $json = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    $sent = getimagesizefromstring(base64_decode($result['content'][2]['data']));

    if (PhotoImages::canResize()) {
        expect([$sent[0], $sent[1]])->toBe([1176, 1568])
            ->and($json['photos'][0])->toMatchArray(['sent' => true, 'sent_width' => 1176, 'sent_height' => 1568])
            ->and($result['content'][2]['mimeType'])->toBe('image/jpeg');
    } else {
        // the Messages API scales it to 1568 px itself; only the bytes on the way are more
        expect([$sent[0], $sent[1]])->toBe([1200, 1600])
            ->and($json['photos'][0])->toMatchArray(['sent' => true, 'sent_width' => 1200, 'sent_height' => 1600]);
    }
    expect($json['meal']['sentence'])->toBe('')->and($json['costable'])->toBeTrue();
});

it('says which photos did not reach the model, and why, never sending them', function () {
    $meal = mealWithPhotos($this->user, 'tanjir', ['meal-64x48.jpg' => 'meal', 'label-48x64.png' => 'food_label', 'dish-40x30.webp' => 'meal']);
    $photos = Photo::query()->acrossUsers()->where('photoable_id', $meal->id)->orderBy('position')->get();
    unlink(PhotoFiles::path($photos[2]));
    // the first (1,322 bytes) fits; the second (6,559) does not fit what is left of 4,000
    config(['ai.mcp.max_images_bytes' => 4_000]);

    $result = McpFixture::tool(photoMealToken($meal), 'meal_to_cost');
    $json = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($result['content'], 'type'))->toBe(['text', 'text', 'image'])
        ->and(array_map(fn ($p) => [$p['sent'], $p['reason']], $json['photos']))->toBe([[true, null], [false, 'over_budget'], [false, 'file_missing']]);

    config(['ai.mcp.max_images_bytes' => 8_000_000, 'ai.mcp.max_image_bytes' => 2_000]);
    $json = McpFixture::read(photoMealToken($meal), 'meal_to_cost');
    expect(array_column($json['photos'], 'reason'))->toBe([null, 'too_large', 'file_missing']);
});

it('answers text alone for a meal without photos, as before', function () {
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'lunch', 'dve kriške hleba');
    $result = McpFixture::tool(photoMealToken($meal), 'meal_to_cost');
    expect(array_column($result['content'], 'type'))->toBe(['text'])
        ->and(json_decode($result['content'][0]['text'], true)['photos'])->toBe([]);
});

it('shows a run only its own meal\'s photos', function () {
    $mine = mealWithPhotos($this->user, 'moje', ['meal-64x48.jpg' => 'meal']);
    $other = NutritionFixture::user();
    $theirs = mealWithPhotos($other, 'njihovo', ['label-48x64.png' => 'food_label', 'dish-40x30.webp' => 'meal']);

    $result = McpFixture::tool(photoMealToken($mine), 'meal_to_cost');
    $json = json_decode($result['content'][0]['text'], true);
    $theirIds = Photo::query()->acrossUsers()->where('photoable_id', $theirs->id)->pluck('id')->all();
    expect(array_column($json['photos'], 'id'))->not->toContain($theirIds[0])->toHaveCount(1)
        ->and(array_column($result['content'], 'type'))->toBe(['text', 'text', 'image'])
        ->and(base64_decode($result['content'][2]['data']))->toBe(file_get_contents(base_path('tests/Fixtures/photos/meal-64x48.jpg')));
    // the tool takes no argument that could name the other meal
    expect(McpFixture::error(photoMealToken($mine), 'meal_to_cost', ['meal_id' => $theirs->id]))->toContain('invalid_arguments');
});

it('stores what a label photo shows as a label food when the model costs a photo-only meal', function () {
    $meal = mealWithPhotos($this->user, '', ['label-48x64.png' => 'food_label']);
    $token = photoMealToken($meal);
    McpFixture::read($token, 'meal_to_cost');
    $out = McpFixture::read($token, 'cost_meal', [
        'foods' => [['ref' => 'jogurt', 'name' => 'Sintetički jogurt 2,8 %', 'brand' => 'Primer', 'kcal' => 61, 'protein_g' => 3.2, 'carb_g' => 4.5, 'fat_g' => 2.8, 'source' => 'label', 'source_note' => 'sa fotografije deklaracije']],
        'items' => [['line' => 'jogurt sa fotografije', 'food' => 'jogurt', 'amount' => 250, 'unit' => 'g', 'confidence' => 'medium', 'assumption' => 'cela čaša, 250 g sa deklaracije']],
    ]);
    expect($out['meal']['status'])->toBe('parsed')
        ->and($out['meal']['items'][0])->toMatchArray(['line' => 'jogurt sa fotografije', 'kcal' => 152.5])
        ->and($out['meal']['photos'])->toHaveCount(1)
        ->and(Food::ownedBy($this->user)->where('name', 'Sintetički jogurt 2,8 %')->value('source')->value)->toBe('label');
});

it('sends six photos at most (an older meal may hold more), naming the rest', function () {
    $meal = NutritionFixture::pending($this->user, '2026-06-17', 'lunch', 'tanjiri');
    $bytes = file_get_contents(base_path('tests/Fixtures/photos/meal-64x48.jpg'));
    UserScope::actingAs($this->user, function () use ($meal, $bytes) {
        foreach (range(0, 6) as $i) {
            $path = PhotoFiles::mint('image/jpeg', '2026-06-17');
            PhotoFiles::write($this->user->id, $path, $bytes);
            $meal->photos()->create(['kind' => 'meal', 'path' => $path, 'mime' => 'image/jpeg', 'bytes' => strlen($bytes), 'width' => 64, 'height' => 48, 'position' => $i]);
        }
    });
    $result = McpFixture::tool(photoMealToken($meal), 'meal_to_cost');
    $json = json_decode($result['content'][0]['text'], true);
    expect(count(array_filter($result['content'], fn ($c) => $c['type'] === 'image')))->toBe(6)
        ->and(array_column($json['photos'], 'reason'))->toBe([null, null, null, null, null, null, 'too_many']);
});
