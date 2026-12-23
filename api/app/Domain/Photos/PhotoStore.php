<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Domain\Import\ImportException;
use App\Models\User;

/**
 * Where photo files live: {uploads_root}/{user id}/ (config import.uploads_root, env
 * MP_UPLOADS_ROOT, default storage/app/uploads). photos.path is relative to the owner's folder
 * ("food/<name>", "strength/<name>", ...); absolute() is the one way from a row to a file.
 */
final class PhotoStore
{
    /**
     * A photos.path: one store folder and one plain file name, never "..". The database checks
     * the same shape (photos_path_check), so no row can name a file outside its owner's folder.
     */
    public const PATH = '/^(food|strength|recipe|label)\/[0-9A-Za-z][0-9A-Za-z._-]*$/D';

    public static function root(): string
    {
        return rtrim((string) config('import.uploads_root', storage_path('app/uploads')), '/');
    }

    /**
     * Absolute path of a photos.path for a user. Refuses anything that is not a store path
     * (PATH), so a path from a row can never reach another user's folder.
     *
     * @throws ImportException
     */
    public static function absolute(User|int $user, string $path): string
    {
        if (! preg_match(self::PATH, $path) || str_contains($path, '..')) {
            throw new ImportException('not a photo store path');
        }
        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return self::root().'/'.$id.'/'.$path;
    }
}
