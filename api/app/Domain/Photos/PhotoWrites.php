<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Domain\Nutrition\MealShape;
use App\Domain\Nutrition\Payloads\DiaryPayload;
use App\Domain\Nutrition\RecipeView;
use App\Domain\Nutrition\Support\Input;
use App\Domain\Nutrition\Writes\WriteResult;
use App\Domain\Training\Payloads\Context;
use App\Models\Enums\PhotoKind;
use App\Models\Meal;
use App\Models\Photo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Photos of the food log: an upload stands alone until a meal
 * takes it (POST /meals with `photos`, or POST /meals/{id}/photos); the kind is the user's choice -
 * the dish itself (`meal`) or a nutrition label (`food_label`, which processing reads as a label).
 *
 * - An upload is checked by its bytes (JPEG, PNG or WebP; at most PhotoFiles::MAX_BYTES and
 *   MAX_PIXELS), a JPEG loses its metadata (GPS), and it is stored under a minted name. The same
 *   bytes uploaded again while the first is still unattached answer that photo (a retried upload
 *   is never a second file).
 * - An unattached upload older than a day is swept (PhotoSweep); so is a photo a deleted meal let
 *   go, a day after - which is what lets "Vrati" re-attach it.
 */
final class PhotoWrites
{
    /** Kinds a user picks for a food-log photo. */
    public const USER_KINDS = [PhotoKind::Meal->value, PhotoKind::FoodLabel->value];

    /**
     * Photos on one meal - and so every one reaches the processing run's model: the pinned Claude Code counts
     * an image in a tool result as 1,600 tokens and checks a result above half its 25,000-token
     * MCP limit with an extra count_tokens request; six and the meal's
     * JSON stay under that.
     */
    public const MAX_PER_MEAL = 6;

    /** Uploads not yet on a meal, per user (a client that uploads and never saves fills nothing). */
    public const MAX_PENDING = 50;

    /** POST /api/v1/photos (multipart: file, kind). */
    public static function upload(Context $ctx, ?UploadedFile $file, array $body): WriteResult
    {
        $data = Input::validate($body, ['kind' => ['nullable', Rule::in(self::USER_KINDS)]]);
        $kind = $data['kind'] ?? PhotoKind::Meal->value;
        if ($file === null) {
            Input::fail('file', 'required');
        }
        if (! $file->isValid()) {
            Input::fail('file', in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too_large' : 'not_an_image');
        }
        $info = PhotoFiles::inspect((string) $file->getRealPath());
        if (is_string($info)) {
            Input::fail('file', $info);
        }
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        if ($info['mime'] === 'image/jpeg') {
            $bytes = PhotoFiles::withoutJpegMetadata($bytes);
        }
        $sha = hash('sha256', $bytes);

        return DB::transaction(function () use ($ctx, $kind, $info, $bytes, $sha) {
            // the same picture again while the first still waits for its meal: that photo
            $same = Photo::query()->whereNull('photoable_type')->where('sha256', $sha)->lockForUpdate()->first();
            if ($same !== null) {
                $same->kind = $kind;
                $same->touch();

                return new WriteResult(200, ['photo' => PhotoView::of($same), 'deduped' => true]);
            }
            if (Photo::query()->whereNull('photoable_type')->count() >= self::MAX_PENDING) {
                Input::fail('file', 'too_many_pending');
            }
            $path = PhotoFiles::mint($info['mime'], $ctx->today);
            $written = PhotoFiles::write((int) $ctx->user->getKey(), $path, $bytes);
            DB::afterRollBack(fn () => @unlink($written));
            $photo = Photo::query()->create([
                'kind' => $kind,
                'path' => $path,
                'mime' => $info['mime'],
                'bytes' => strlen($bytes),
                'width' => $info['width'],
                'height' => $info['height'],
                'sha256' => $sha,
                'position' => 0,
                'taken_on' => $ctx->today,
            ]);

            return new WriteResult(201, ['photo' => PhotoView::of($photo), 'deduped' => false]);
        });
    }

    /** PATCH /api/v1/photos/{photo} {kind}: the dish or a label. */
    public static function update(Context $ctx, Photo $photo, array $body): WriteResult
    {
        $data = Input::validate($body, ['kind' => ['required', Rule::in(self::USER_KINDS)]]);
        $meal = self::mealOf($photo);
        if ($photo->photoable_type !== null && $meal === null) {
            Input::fail('kind', 'immutable'); // a recipe's or a gym session's photo keeps its kind
        }
        $photo->kind = $data['kind'];
        $photo->save();

        return new WriteResult(200, ['photo' => PhotoView::of($photo)] + self::mealAndDay($ctx, $meal));
    }

    /** DELETE /api/v1/photos/{photo}: the row and its files (the files once the delete commits). */
    public static function delete(Context $ctx, Photo $photo): WriteResult
    {
        $meal = self::mealOf($photo);
        $id = (int) $photo->getKey();
        DB::transaction(function () use ($photo) {
            $photo->delete();
            PhotoFiles::forget($photo);
        });

        return new WriteResult(200, ['deleted' => $id] + self::mealAndDay($ctx, $meal?->fresh()));
    }

    /** POST /api/v1/nutrition/meals/{meal}/photos {photos: [{id, kind?}]}. */
    public static function addToMeal(Context $ctx, Meal $meal, array $body): WriteResult
    {
        $photos = self::read($body, true);
        DB::transaction(fn () => self::attach($meal, $photos));

        return new WriteResult(200, self::mealAndDay($ctx, $meal->fresh() ?? $meal));
    }

    /**
     * The `photos` of a write's body, validated: [{id, kind|null}], ids once each. 422 codes:
     * `photos: [too_many_photos | required]`, `photos.N.id: [required, integer]`,
     * `photos.N.kind: [in]`.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{id: int, kind: string|null}>
     */
    public static function read(array $body, bool $required = false): array
    {
        if (! Input::present($body, 'photos') || $body['photos'] === null) {
            if ($required) {
                Input::fail('photos', 'required');
            }

            return [];
        }
        if (! is_array($body['photos']) || ! array_is_list($body['photos'])) {
            Input::fail('photos', 'array');
        }
        if (count($body['photos']) > self::MAX_PER_MEAL) {
            Input::fail('photos', 'too_many_photos');
        }
        $data = Input::validate(['photos' => $body['photos']], [
            'photos' => ['array'],
            'photos.*' => ['array'],
            'photos.*.id' => ['required', 'integer', 'min:1'],
            'photos.*.kind' => ['nullable', Rule::in(self::USER_KINDS)],
        ]);
        $out = [];
        foreach (array_values($data['photos']) as $p) {
            $out[(int) $p['id']] = ['id' => (int) $p['id'], 'kind' => $p['kind'] ?? null];
        }
        if ($required && $out === []) {
            Input::fail('photos', 'required');
        }

        return array_values($out);
    }

    /**
     * Put uploaded photos on a meal, after the ones it has. A photo already on this meal stays
     * (its kind may change); one on another row is 422 `photo_in_use`; an id that is not the
     * user's is 422 `not_found`. Runs inside the caller's transaction.
     *
     * @param  list<array{id: int, kind: string|null}>  $photos
     */
    public static function attach(Meal $meal, array $photos): void
    {
        if ($photos === []) {
            return;
        }
        $type = $meal->getMorphClass();
        $mine = Photo::query()->where('photoable_type', $type)->where('photoable_id', $meal->getKey())->get();
        $rows = Photo::query()->whereIn('id', array_column($photos, 'id'))->lockForUpdate()->get()->keyBy('id');
        $adding = 0;
        foreach ($photos as $i => $p) {
            $row = $rows->get($p['id']);
            if ($row === null) {
                Input::fail("photos.{$i}.id", 'not_found');
            }
            $onThis = $row->photoable_type === $type && (int) $row->photoable_id === (int) $meal->getKey();
            if ($row->photoable_type !== null && ! $onThis) {
                Input::fail("photos.{$i}.id", 'photo_in_use');
            }
            if ($p['kind'] === null && ! in_array($row->kind?->value, self::USER_KINDS, true)) {
                Input::fail("photos.{$i}.kind", 'in');
            }
            $adding += $onThis ? 0 : 1;
        }
        if ($mine->count() + $adding > self::MAX_PER_MEAL) {
            Input::fail('photos', 'too_many_photos');
        }
        $position = (int) ($mine->max('position') ?? -1) + 1;
        foreach ($photos as $p) {
            $row = $rows->get($p['id']);
            $onThis = $row->photoable_type === $type;
            if (! $onThis) {
                $row->photoable_type = $type;
                $row->photoable_id = $meal->getKey();
                $row->position = $position++;
            }
            if ($p['kind'] !== null) {
                $row->kind = $p['kind'];
            }
            $row->save();
        }
    }

    /**
     * A copy of a waiting meal's photos on its copy (Kopiraj: the picture is part of what is
     * still to be costed). New files under new names; runs inside the caller's transaction, and
     * a rollback removes the copied files.
     */
    public static function copyTo(Meal $from, Meal $to): void
    {
        foreach ($from->photos()->get() as $photo) {
            $source = PhotoFiles::path($photo);
            if (! is_file($source)) {
                continue;
            }
            $path = PhotoFiles::mint((string) $photo->mime, $to->local_date->format('Y-m-d'));
            $written = PhotoFiles::write((int) $to->user_id, $path, (string) file_get_contents($source));
            DB::afterRollBack(fn () => @unlink($written));
            $to->photos()->create($photo->only(['kind', 'mime', 'bytes', 'width', 'height', 'sha256', 'position', 'taken_on']) + ['path' => $path]);
        }
    }

    /** The meal a photo is on, or null (unattached, or on another kind of row). */
    public static function mealOf(Photo $photo): ?Meal
    {
        if ($photo->photoable_type !== (new Meal)->getMorphClass() || $photo->photoable_id === null) {
            return null;
        }

        return Meal::query()->find($photo->photoable_id);
    }

    /** @return array{meal: array<string, mixed>|null, day: array<string, mixed>|null} */
    private static function mealAndDay(Context $ctx, ?Meal $meal): array
    {
        if ($meal === null) {
            return ['meal' => null, 'day' => null];
        }
        $meal->load(['items', 'photos']);

        return [
            'meal' => MealShape::meal($meal, RecipeView::many($meal->recipe_id === null ? [] : [(int) $meal->recipe_id])),
            'day' => DiaryPayload::build($ctx, $meal->local_date->format('Y-m-d')),
        ];
    }
}
