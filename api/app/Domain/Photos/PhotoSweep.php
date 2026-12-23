<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Models\Food;
use App\Models\Meal;
use App\Models\Photo;
use App\Models\Recipe;
use App\Models\Scopes\UserScope;
use App\Models\StrengthSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The scheduler's photo housekeeping (mp:photos-sweep, hourly; routes/console.php):
 *
 * 1. A photo whose row is gone (a meal deleted by a query, which fires no model event) is let go:
 *    unattached, like the photos of a meal deleted through the app (Meal's "deleting" event).
 * 2. An unattached photo untouched for a day - an upload never saved with a meal, or a deleted
 *    meal's photo nobody brought back - is deleted with its files.
 *
 * Maintenance across users (Photo::acrossUsers to find who has any); every delete then runs as
 * that user (UserScope::actingAs), so it reaches their rows only.
 */
final class PhotoSweep
{
    public const KEEP_HOURS = 24;

    /** The models photos attach to (the photos_photoable_owner trigger lists the same). */
    private const OWNERS = [Meal::class, Recipe::class, StrengthSession::class, Food::class];

    /** @return array{orphaned: int, deleted: int, users: int} */
    public static function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $orphaned = 0;
        foreach (self::OWNERS as $class) {
            $model = new $class;
            $orphaned += Photo::acrossUsers()
                ->where('photoable_type', $model->getMorphClass())
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from($model->getTable().' as o')->whereColumn('o.id', 'photos.photoable_id'))
                ->update(['photoable_type' => null, 'photoable_id' => null, 'position' => 0, 'updated_at' => $now]);
        }

        $cut = $now->subHours(self::KEEP_HOURS);
        $users = Photo::acrossUsers()->whereNull('photoable_type')->where('updated_at', '<', $cut)
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $deleted = 0;
        foreach ($users as $userId) {
            $deleted += UserScope::actingAs($userId, function () use ($cut) {
                $n = 0;
                Photo::query()->whereNull('photoable_type')->where('updated_at', '<', $cut)->orderBy('id')
                    ->chunkById(200, function ($photos) use (&$n) {
                        foreach ($photos as $photo) {
                            DB::transaction(function () use ($photo) {
                                $photo->delete();
                                PhotoFiles::forget($photo);
                            });
                            $n++;
                        }
                    });

                return $n;
            });
        }

        return ['orphaned' => $orphaned, 'deleted' => $deleted, 'users' => count($users)];
    }
}
