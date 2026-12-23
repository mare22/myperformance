<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Models\Photo;

/**
 * A photo at a smaller size: the thumbnail the diary draws (THUMB) and the size the model reads
 * (MODEL: the Messages API scales anything with a longer side above 1568 px down to it before the
 * model sees it, so more pixels only cost bytes on the way).
 *
 * A copy is a JPEG made once with GD and kept under "cache/<edge>/" in the owner's folder
 * (PhotoFiles::cacheFile; deleted with the photo). Where a photo is already that small, or PHP has
 * no GD, or the photo is too large to decode safely, the
 * original is used - every caller gets a file it can send, and `resized` says which it is.
 */
final class PhotoImages
{
    public const THUMB = 480;

    public const MODEL = 1568;

    /** Above this many pixels a photo is not decoded here (GD holds ~4 bytes a pixel). */
    private const MAX_DECODE_PIXELS = 25_000_000;

    public static function canResize(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    /**
     * The file to send for a photo at a longest side of $edge (null = the original).
     *
     * @return array{path: string, mime: string, width: int|null, height: int|null, resized: bool}
     */
    public static function variant(Photo $photo, ?int $edge): array
    {
        $original = ['path' => PhotoFiles::path($photo), 'mime' => (string) $photo->mime, 'width' => $photo->width, 'height' => $photo->height, 'resized' => false];
        $w = (int) ($photo->width ?? 0);
        $h = (int) ($photo->height ?? 0);
        if ($edge === null || $w < 1 || $h < 1 || max($w, $h) <= $edge || ! self::canResize() || $w * $h > self::MAX_DECODE_PIXELS) {
            return $original;
        }
        $scale = $edge / max($w, $h);
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $cached = PhotoFiles::cacheFile($photo, $edge);
        if (is_file($cached) && filesize($cached) > 0) {
            return ['path' => $cached, 'mime' => 'image/jpeg', 'width' => $tw, 'height' => $th, 'resized' => true];
        }
        if (! is_file($original['path'])) {
            return $original;
        }
        $jpeg = self::downscale((string) file_get_contents($original['path']), $tw, $th);
        if ($jpeg === null) {
            return $original;
        }
        try {
            PhotoFiles::writeFile($cached, $jpeg);
        } catch (\RuntimeException) {
            return $original;
        }

        return ['path' => $cached, 'mime' => 'image/jpeg', 'width' => $tw, 'height' => $th, 'resized' => true];
    }

    /** Decode, resample to $w x $h on white (a transparent PNG has no black behind it), JPEG at 85. */
    public static function downscale(string $bytes, int $w, int $h): ?string
    {
        if (! self::canResize()) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $dst = imagecreatetruecolor($w, $h);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        imagedestroy($src);
        ob_start();
        $ok = imagejpeg($dst, null, 85);
        $out = (string) ob_get_clean();
        imagedestroy($dst);

        return $ok && $out !== '' ? $out : null;
    }
}
