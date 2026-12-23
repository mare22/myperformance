<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Import\Training\RawStore;
use App\Domain\Photos\PhotoStore;
use Illuminate\Support\Facades\File;

/**
 * The folders that hold one user's files outside the database: the raw store (Strava JSON and
 * streams, with GPS: {raw_root}/{id}/) and the photo store ({uploads_root}/{id}/). Deleting a
 * user deletes them (User's "deleted" event, after the transaction commits), so an account that
 * is gone leaves no personal data behind.
 */
final class UserFiles
{
    /** @return list<string> absolute folders, whether or not they exist */
    public static function folders(int $userId): array
    {
        return [RawStore::root().'/'.$userId, PhotoStore::root().'/'.$userId];
    }

    /** Remove every folder of this user; returns how many existed. */
    public static function delete(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $removed = 0;
        foreach (self::folders($userId) as $folder) {
            // a root that is empty or "/" would make this a path outside any store
            if (! str_starts_with($folder, '/') || dirname($folder) === '/' || ! is_dir($folder)) {
                continue;
            }
            File::deleteDirectory($folder);
            $removed++;
        }

        return $removed;
    }
}
