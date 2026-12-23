<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Domain\Nutrition\Support\Stale;
use App\Models\Photo;
use Illuminate\Database\Eloquent\Model;

/**
 * One photo as every payload prints it. `url` is the signed-in route that serves the bytes to
 * their owner only (GET /api/v1/photos/{id}); `thumb_url` the same at thumbnail size. Never a
 * storage path or a public URL.
 */
final class PhotoView
{
    /** @return array<string, mixed> */
    public static function of(Photo $photo): array
    {
        $id = (int) $photo->getKey();

        return [
            'id' => $id,
            'kind' => $photo->kind?->value,
            'mime' => $photo->mime,
            'bytes' => $photo->bytes,
            'width' => $photo->width,
            'height' => $photo->height,
            'position' => $photo->position,
            'taken_on' => $photo->taken_on?->format('Y-m-d'),
            'attached' => $photo->photoable_type !== null,
            'url' => "/api/v1/photos/{$id}",
            'thumb_url' => "/api/v1/photos/{$id}?size=thumb",
            'created_at' => Stale::stamp($photo->created_at),
        ];
    }

    /**
     * The photos of a row (a meal), in their order: the loaded relation when there is one.
     *
     * @return list<array<string, mixed>>
     */
    public static function listOf(Model $owner): array
    {
        if (! method_exists($owner, 'photos')) {
            return [];
        }
        $photos = $owner->relationLoaded('photos') ? $owner->getRelation('photos') : $owner->photos()->get();

        return $photos->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn (Photo $p) => self::of($p))->values()->all();
    }
}
