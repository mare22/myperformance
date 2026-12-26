<?php

use App\Domain\Photos\PhotoFiles;
use App\Domain\Photos\PhotoImages;
use App\Domain\Photos\PhotoStore;
use App\Domain\Photos\PhotoSweep;
use App\Domain\Photos\PhotoWrites;
use App\Models\Meal;
use App\Models\Photo;
use App\Models\Scopes\UserScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Nutrition\NutritionFixture as F;

/*
| Photos of the food log: an upload is checked by its bytes and
| stored under a minted name in its owner's folder, served to that owner only, put on a meal when
| the meal is made or later, and swept when nobody kept it. Synthetic pictures only
| (tests/Fixtures/photos: gradients drawn by a browser canvas). The photo store is
| MP_UPLOADS_ROOT=/tmp/mp-test-uploads (phpunit.xml), emptied around every test.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    File::deleteDirectory(PhotoStore::root());
    $this->travelTo(CarbonImmutable::parse(F::NOW_UTC, 'UTC'));
    $this->user = F::user();
    F::goal($this->user);
});

afterEach(fn () => File::deleteDirectory(PhotoStore::root()));

function photoFixture(string $name): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/photos/'.$name));
}

/** An uploaded file with these bytes (the name and type a client claims mean nothing). */
function photoUpload(string $bytes, string $name = 'IMG_0001.jpg', string $type = 'image/jpeg'): UploadedFile
{
    $tmp = tempnam(sys_get_temp_dir(), 'mp-photo-');
    file_put_contents($tmp, $bytes);

    return new UploadedFile($tmp, $name, $type, null, true);
}

function uploadPhoto(string $bytes, array $fields = [], string $name = 'IMG_0001.jpg'): TestResponse
{
    return test()->post('/api/v1/photos', ['file' => photoUpload($bytes, $name)] + $fields, ['Accept' => 'application/json']);
}

/** A JPEG with an EXIF segment (APP1) holding a "GPS" marker, as a phone camera writes one. */
function jpegWithExif(): string
{
    $jpeg = photoFixture('meal-64x48.jpg');
    $exif = "Exif\0\0".'MM'.str_repeat("\0", 8).'GPSLatitude 46.36 GPSLongitude 14.11';

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

/** The small JPEG with its frame header saying $w x $h (getimagesize reads the SOF). */
function jpegClaiming(int $w, int $h): string
{
    $jpeg = photoFixture('meal-64x48.jpg');
    $sof = strpos($jpeg, "\xFF\xC0");
    expect($sof)->not->toBeFalse();

    return substr_replace($jpeg, pack('n', $h).pack('n', $w), $sof + 5, 4);
}

function storedFile(Photo $photo): string
{
    return PhotoFiles::path($photo);
}

// --- upload ------------------------------------------------------------------------------------

it('stores a JPEG, PNG or WebP under a name it mints, in its owner\'s folder, read from its bytes', function () {
    $this->actingAs($this->user);
    foreach ([['meal-64x48.jpg', 'image/jpeg', 64, 48, 'jpg'], ['label-48x64.png', 'image/png', 48, 64, 'png'], ['dish-40x30.webp', 'image/webp', 40, 30, 'webp']] as [$file, $mime, $w, $h, $ext]) {
        // the client's name and type say nothing: "../../evil.php" is just a label
        $res = uploadPhoto(photoFixture($file), ['kind' => 'food_label'], '../../evil.php')->assertCreated();
        $photo = $res->json('photo');
        expect($photo)->toMatchArray(['kind' => 'food_label', 'mime' => $mime, 'width' => $w, 'height' => $h, 'attached' => false, 'taken_on' => F::TODAY])
            ->and($photo['url'])->toBe("/api/v1/photos/{$photo['id']}")
            ->and($photo['thumb_url'])->toBe("/api/v1/photos/{$photo['id']}?size=thumb")
            ->and($res->json('deduped'))->toBeFalse();
        $row = Photo::query()->findOrFail($photo['id']);
        expect($row->path)->toMatch('#^food/'.F::TODAY.'-[0-9a-z]{16}\.'.$ext.'$#')
            ->and($row->user_id)->toBe($this->user->id)
            ->and(storedFile($row))->toStartWith(PhotoStore::root().'/'.$this->user->id.'/food/')
            ->and(file_get_contents(storedFile($row)))->toBe(photoFixture($file))
            ->and($row->sha256)->toBe(hash('sha256', photoFixture($file)));
    }
});

it('drops a JPEG\'s metadata (the GPS a phone writes) and keeps the picture', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(jpegWithExif())->assertCreated()->json('photo.id');
    $stored = file_get_contents(storedFile(Photo::query()->findOrFail($id)));
    expect($stored)->not->toContain('GPSLatitude')->not->toContain('Exif')
        ->and($stored)->toBe(photoFixture('meal-64x48.jpg'))
        ->and(getimagesizefromstring($stored))->toMatchArray([0 => 64, 1 => 48]);
});

it('answers the same photo for the same bytes while the first still waits for its meal', function () {
    $this->actingAs($this->user);
    $first = uploadPhoto(photoFixture('meal-64x48.jpg'))->assertCreated()->json('photo.id');
    $again = uploadPhoto(photoFixture('meal-64x48.jpg'), ['kind' => 'food_label'])->assertOk();
    expect($again->json('photo.id'))->toBe($first)->and($again->json('deduped'))->toBeTrue()
        ->and($again->json('photo.kind'))->toBe('food_label')
        ->and(Photo::query()->count())->toBe(1);
});

it('refuses what is not a JPEG, PNG or WebP, or is too large, with a code, and stores nothing', function () {
    $this->actingAs($this->user);
    $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
    $huge = photoFixture('meal-64x48.jpg').str_repeat("\0", PhotoFiles::MAX_BYTES);

    $cases = [
        [$heic, 'unsupported_type'],   // what an iPhone stores; the web app sends it as a JPEG
        [$gif, 'unsupported_type'],
        ['not a picture at all', 'not_an_image'],
        ["\xFF\xD8\xFF\xE0 broken", 'not_an_image'],
        [$huge, 'too_large'],
        [jpegClaiming(8000, 6000), 'too_large'], // 48 MP
    ];
    foreach ($cases as [$bytes, $code]) {
        uploadPhoto($bytes)->assertStatus(422)->assertJson(['code' => 'invalid', 'errors' => ['file' => [$code]]]);
    }
    $this->post('/api/v1/photos', [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('errors.file', ['required']);
    uploadPhoto(photoFixture('meal-64x48.jpg'), ['kind' => 'recipe'])->assertStatus(422)->assertJsonPath('errors.kind', ['in']);

    expect(Photo::query()->count())->toBe(0)
        ->and(is_dir(PhotoStore::root().'/'.$this->user->id.'/food') ? File::files(PhotoStore::root().'/'.$this->user->id.'/food') : [])->toBe([]);
});

it('takes at most 50 uploads that wait for a meal', function () {
    Photo::factory()->for($this->user)->count(PhotoWrites::MAX_PENDING)->create(['photoable_type' => null, 'photoable_id' => null]);
    $this->actingAs($this->user);
    uploadPhoto(photoFixture('meal-64x48.jpg'))->assertStatus(422)->assertJsonPath('errors.file', ['too_many_pending']);
});

it('needs a signed-in user to upload', function () {
    uploadPhoto(photoFixture('meal-64x48.jpg'))->assertUnauthorized();
    expect(Photo::query()->count())->toBe(0);
});

// --- serving -----------------------------------------------------------------------------------

it('serves the bytes to their owner only, private and revalidated, and 404 to anyone else', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(photoFixture('label-48x64.png'))->json('photo.id');

    $res = $this->get("/api/v1/photos/{$id}")->assertOk();
    expect($res->headers->get('Content-Type'))->toBe('image/png')
        ->and($res->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=0')->toContain('must-revalidate')->not->toContain('public')
        ->and($res->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($res->headers->get('ETag'))->not->toBeNull()
        ->and($res->streamedContent())->toBe(photoFixture('label-48x64.png'));

    // a browser that has it asks again and gets "not modified"
    $this->get("/api/v1/photos/{$id}", ['If-None-Match' => $res->headers->get('ETag')])->assertStatus(304);
    // the thumbnail: the original while PHP cannot resize (and a picture this small is never upscaled)
    expect($this->get("/api/v1/photos/{$id}?size=thumb")->assertOk()->streamedContent())->toBe(photoFixture('label-48x64.png'));

    freshGuards();
    $other = F::user();
    $this->actingAs($other)->get("/api/v1/photos/{$id}")->assertNotFound();
    $this->actingAs($other)->patchJson("/api/v1/photos/{$id}", ['kind' => 'meal'])->assertNotFound();
    $this->actingAs($other)->deleteJson("/api/v1/photos/{$id}")->assertNotFound();
    expect(Photo::query()->acrossUsers()->whereKey($id)->exists())->toBeTrue();

    freshGuards();
    app('auth')->guard('web')->logout();
    $this->app['auth']->forgetGuards();
    $this->getJson("/api/v1/photos/{$id}")->assertUnauthorized();
});

it('serves a thumbnail of 480 px where PHP can resize (kept, and deleted with the photo), else the original', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(photoFixture('label-1200x1600.jpg'))->json('photo.id');
    $photo = Photo::query()->findOrFail($id);
    $thumb = $this->get("/api/v1/photos/{$id}?size=thumb")->assertOk();
    $size = getimagesizefromstring($thumb->streamedContent());

    if (PhotoImages::canResize()) {
        expect([$size[0], $size[1]])->toBe([360, 480])
            ->and($thumb->headers->get('Content-Type'))->toBe('image/jpeg')
            ->and($thumb->headers->get('ETag'))->not->toBe($this->get("/api/v1/photos/{$id}")->headers->get('ETag'))
            ->and(is_file(PhotoFiles::cacheFile($photo, 480)))->toBeTrue();
        $this->deleteJson("/api/v1/photos/{$id}")->assertOk();
        expect(is_file(PhotoFiles::cacheFile($photo, 480)))->toBeFalse()->and(is_file(storedFile($photo)))->toBeFalse();
    } else {
        expect([$size[0], $size[1]])->toBe([1200, 1600]);
    }
});

it('answers 404 for a photo whose file is gone', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    unlink(storedFile(Photo::query()->findOrFail($id)));
    $this->get("/api/v1/photos/{$id}")->assertNotFound();
});

// --- on a meal ---------------------------------------------------------------------------------

it('makes a waiting meal of photos and few words or none, shown on the day', function () {
    $this->actingAs($this->user);
    $label = uploadPhoto(photoFixture('label-48x64.png'))->json('photo.id');
    $dish = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');

    $res = $this->postJson('/api/v1/nutrition/meals', [
        'kind' => 'sentence', 'client_id' => 'cid-photo-0001', 'slot' => 'dinner', 'sentence' => 'pola ovoga',
        'photos' => [['id' => $label, 'kind' => 'food_label'], ['id' => $dish]],
    ])->assertCreated()->json();
    expect($res['meal'])->toMatchArray(['status' => 'pending', 'kind' => 'sentence', 'sentence' => 'pola ovoga'])
        ->and(array_column($res['meal']['photos'], 'id'))->toBe([$label, $dish])
        ->and(array_column($res['meal']['photos'], 'kind'))->toBe(['food_label', 'meal'])
        ->and(array_column($res['meal']['photos'], 'position'))->toBe([0, 1])
        ->and($res['meal']['photos'][0]['attached'])->toBeTrue()
        ->and($res['day']['unparsed'])->toBe(1);
    $slot = collect($res['day']['slots'])->firstWhere('slot', 'dinner');
    expect(array_column($slot['meals'][0]['photos'], 'id'))->toBe([$label, $dish]);

    // no words at all, one photo
    $only = uploadPhoto(photoFixture('dish-40x30.webp'))->json('photo.id');
    $meal = $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => '  ', 'photos' => [['id' => $only]]])
        ->assertCreated()->json('meal');
    expect($meal)->toMatchArray(['sentence' => '', 'status' => 'pending'])->and($meal['photos'])->toHaveCount(1);

    // the outbox repeats the create: the same meal, its photos once
    $again = $this->postJson('/api/v1/nutrition/meals', [
        'kind' => 'sentence', 'client_id' => 'cid-photo-0001', 'slot' => 'dinner', 'sentence' => 'pola ovoga', 'photos' => [['id' => $label], ['id' => $dish]],
    ])->assertOk();
    expect($again->json('replayed'))->toBeTrue()->and($again->json('meal.id'))->toBe($res['meal']['id'])
        ->and(Photo::query()->where('photoable_id', $res['meal']['id'])->count())->toBe(2);

    // the diary reads them, in order
    $day = $this->getJson('/api/v1/nutrition/diary/'.F::TODAY)->assertOk()->json();
    $meals = collect($day['slots'])->flatMap(fn ($s) => $s['meals']);
    expect($meals->firstWhere('id', $res['meal']['id'])['photos'])->toHaveCount(2);
});

it('refuses a meal\'s photos that are not this user\'s, on another meal, too many, or no words and no photo', function () {
    $this->actingAs($this->user);
    $mine = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    $other = F::user();
    $theirs = Photo::factory()->for($other)->create(['photoable_type' => null, 'photoable_id' => null]);
    $sentence = fn (array $photos, string $text = 'x') => $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => $text, 'photos' => $photos]);

    $sentence([['id' => $theirs->id]])->assertStatus(422)->assertJsonPath('errors', ['photos.0.id' => ['not_found']]);
    $sentence([['id' => $mine, 'kind' => 'recipe']])->assertStatus(422)->assertJsonPath('errors', ['photos.0.kind' => ['in']]);
    $sentence(array_map(fn ($i) => ['id' => $i], range(1, 9)))->assertStatus(422)->assertJsonPath('errors', ['photos' => ['too_many_photos']]);
    $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => ' '])
        ->assertStatus(422)->assertJsonPath('errors.sentence', ['required']);
    expect(Meal::query()->count())->toBe(0);

    $first = $sentence([['id' => $mine]])->assertCreated()->json('meal.id');
    $sentence([['id' => $mine]])->assertStatus(422)->assertJsonPath('errors', ['photos.0.id' => ['photo_in_use']]);
    expect(Meal::query()->count())->toBe(1)
        ->and(Photo::query()->findOrFail($mine)->photoable_id)->toBe($first)
        ->and($theirs->fresh()->photoable_id)->toBeNull();
});

it('adds photos to a meal that exists, changes their kind and deletes one with its file', function () {
    $this->actingAs($this->user);
    $meal = F::meal($this->user, F::TODAY, 'lunch', 500.0);
    $a = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    $b = uploadPhoto(photoFixture('label-48x64.png'))->json('photo.id');

    $res = $this->postJson("/api/v1/nutrition/meals/{$meal->id}/photos", ['photos' => [['id' => $a], ['id' => $b, 'kind' => 'food_label']]])->assertOk()->json();
    expect(array_column($res['meal']['photos'], 'id'))->toBe([$a, $b])
        ->and($res['day']['date'])->toBe(F::TODAY);
    // asking again changes nothing
    $this->postJson("/api/v1/nutrition/meals/{$meal->id}/photos", ['photos' => [['id' => $a]]])->assertOk();
    $this->postJson("/api/v1/nutrition/meals/{$meal->id}/photos", ['photos' => []])->assertStatus(422)->assertJsonPath('errors.photos', ['required']);

    $patched = $this->patchJson("/api/v1/photos/{$a}", ['kind' => 'food_label'])->assertOk()->json();
    expect($patched['photo']['kind'])->toBe('food_label')->and($patched['meal']['id'])->toBe($meal->id)
        ->and($patched['day']['date'])->toBe(F::TODAY);
    $this->patchJson("/api/v1/photos/{$a}", ['kind' => 'strength'])->assertStatus(422)->assertJsonPath('errors.kind', ['in']);

    $file = storedFile(Photo::query()->findOrFail($a));
    $gone = $this->deleteJson("/api/v1/photos/{$a}")->assertOk()->json();
    expect($gone['deleted'])->toBe($a)->and(array_column($gone['meal']['photos'], 'id'))->toBe([$b])
        ->and(Photo::query()->find($a))->toBeNull()
        ->and(is_file($file))->toBeFalse();

    // another user's meal is a 404, and nothing moves
    freshGuards();
    $other = F::user();
    $this->actingAs($other)->postJson("/api/v1/nutrition/meals/{$meal->id}/photos", ['photos' => [['id' => $b]]])->assertNotFound();
});

it('takes photo changes on an imported meal like on any other', function () {
    $this->actingAs($this->user);
    $meal = F::pending($this->user, F::TODAY, 'lunch');
    $meal->forceFill(['source' => 'import'])->save();
    $photo = Photo::factory()->for($this->user)->create(['photoable_type' => $meal->getMorphClass(), 'photoable_id' => $meal->id]);
    $new = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');

    $this->postJson("/api/v1/nutrition/meals/{$meal->id}/photos", ['photos' => [['id' => $new]]])->assertOk();
    $this->patchJson("/api/v1/photos/{$photo->id}", ['kind' => 'food_label'])->assertOk();
    $this->deleteJson("/api/v1/photos/{$photo->id}")->assertOk();
});

it('lets a deleted meal\'s photos go for a day, so "Restore" can put them back', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    $meal = $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => 'tanjir', 'photos' => [['id' => $id]]])->json('meal.id');

    $this->deleteJson("/api/v1/nutrition/meals/{$meal}")->assertOk();
    $photo = Photo::query()->findOrFail($id);
    expect($photo->photoable_type)->toBeNull()->and(is_file(storedFile($photo)))->toBeTrue();

    $back = $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => 'tanjir', 'photos' => [['id' => $id, 'kind' => 'meal']]])
        ->assertCreated()->json('meal');
    expect(array_column($back['photos'], 'id'))->toBe([$id]);
});

it('copies a waiting meal with its photos (new files), a costed one without', function () {
    $this->actingAs($this->user);
    $id = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => '', 'photos' => [['id' => $id, 'kind' => 'food_label']]])->assertCreated();

    $copy = $this->postJson('/api/v1/nutrition/meals/copy-slot', ['client_id' => 'cid-copy-photo-1', 'from_date' => F::TODAY, 'from_slot' => 'lunch', 'to_date' => '2026-06-18'])
        ->assertCreated()->assertJsonCount(1, 'meals')->json('meals.0');
    expect($copy['photos'])->toHaveCount(1)->and($copy['photos'][0]['kind'])->toBe('food_label')
        ->and($copy['photos'][0]['id'])->not->toBe($id);
    $copied = Photo::query()->findOrFail($copy['photos'][0]['id']);
    expect($copied->path)->not->toBe(Photo::query()->findOrFail($id)->path)
        ->and(file_get_contents(storedFile($copied)))->toBe(photoFixture('meal-64x48.jpg'));

    $costed = F::meal($this->user, F::TODAY, 'dinner', 300.0);
    Photo::factory()->for($this->user)->create(['photoable_type' => $costed->getMorphClass(), 'photoable_id' => $costed->id]);
    expect($this->postJson('/api/v1/nutrition/meals/copy-slot', ['from_date' => F::TODAY, 'from_slot' => 'dinner', 'to_date' => '2026-06-18'])
        ->assertCreated()->assertJsonCount(1, 'meals')->json('meals.0.photos'))->toBe([]);
});

// --- the sweep ---------------------------------------------------------------------------------

it('sweeps photos nobody kept for a day, with their files, and only those', function () {
    $this->actingAs($this->user);
    $kept = uploadPhoto(photoFixture('meal-64x48.jpg'))->json('photo.id');
    $meal = $this->postJson('/api/v1/nutrition/meals', ['kind' => 'sentence', 'slot' => 'lunch', 'sentence' => 'x', 'photos' => [['id' => $kept]]])->json('meal.id');
    $old = uploadPhoto(photoFixture('label-48x64.png'))->json('photo.id');
    $fresh = uploadPhoto(photoFixture('dish-40x30.webp'))->json('photo.id');
    $oldFile = storedFile(Photo::query()->findOrFail($old));
    // another user's upload of the same age is swept the same way, in their own scope
    freshGuards();
    $other = F::user();
    $theirs = $this->actingAs($other)->post('/api/v1/photos', ['file' => photoUpload(photoFixture('label-48x64.png'))], ['Accept' => 'application/json'])->json('photo.id');
    DB::table('photos')->whereIn('id', [$old, $theirs])->update(['updated_at' => now()->subHours(25)]);
    DB::table('photos')->where('id', $kept)->update(['updated_at' => now()->subDays(30)]); // on a meal: never swept

    expect(PhotoSweep::run())->toMatchArray(['deleted' => 2, 'users' => 2]);
    $all = Photo::acrossUsers()->pluck('id')->all();
    expect($all)->toContain($kept)->toContain($fresh)->not->toContain($old)->not->toContain($theirs)
        ->and(is_file($oldFile))->toBeFalse();

    // a meal deleted by a query (no model event): its photos are let go now, swept a day later
    UserScope::actingAs($this->user, fn () => Meal::query()->whereKey($meal)->delete());
    expect(PhotoSweep::run())->toMatchArray(['orphaned' => 1, 'deleted' => 0])
        ->and(Photo::acrossUsers()->findOrFail($kept)->photoable_type)->toBeNull();
    $this->travel(25)->hours();
    expect(PhotoSweep::run()['deleted'])->toBe(2) // the let-go photo and the upload that was fresh
        ->and(Photo::acrossUsers()->count())->toBe(0);
    $this->artisan('mp:photos-sweep')->assertSuccessful();
});
