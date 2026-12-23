<?php

declare(strict_types=1);

namespace App\Domain\Photos;

use App\Models\Photo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bytes of a photo on disk: what an upload must be, the server-minted name it is stored
 * under, and its removal.
 *
 * The store is {uploads_root}/{user id}/ (PhotoStore::root()), so deleting a user deletes every
 * photo of theirs (App\Support\UserFiles). photos.path is
 * relative to that folder and only ever minted here: "food/<local date>-<16 base36>.<ext>", the
 * shape the database checks (photos_path_check) - no part of a client's file name reaches a path.
 * Smaller copies (a thumbnail, the size the model reads) live under "cache/<edge>/" beside it
 * (PhotoImages) and go with the photo.
 */
final class PhotoFiles
{
    /** The largest upload (the web app sends a ~2048 px JPEG of well under 2 MB). */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** The most pixels a stored photo may have (a decoded 40 MP image is ~160 MB in memory). */
    public const MAX_PIXELS = 40_000_000;

    /** What is stored (the database checks the same list: photos_mime_check). */
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Image types a phone or a browser may send that the store does not take. */
    private const OTHER_IMAGES = ['image/heic', 'image/heif', 'image/avif', 'image/gif', 'image/tiff', 'image/bmp', 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon'];

    /**
     * What an uploaded file is, read from its bytes (never from the name or the type the client
     * claims): {mime, width, height}, or the 422 code that refuses it - `unsupported_type` (an
     * image of another kind, e.g. HEIC), `not_an_image`, `too_large` (bytes or pixels).
     *
     * @return array{mime: string, width: int, height: int}|string
     */
    public static function inspect(string $file): array|string
    {
        $bytes = @filesize($file);
        if ($bytes === false || $bytes === 0) {
            return 'not_an_image';
        }
        if ($bytes > self::MAX_BYTES) {
            return 'too_large';
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file);
        if (! isset(self::MIMES[$mime])) {
            return in_array($mime, self::OTHER_IMAGES, true) || str_starts_with($mime, 'image/') ? 'unsupported_type' : 'not_an_image';
        }
        $size = @getimagesize($file);
        if (! is_array($size) || ($size[0] ?? 0) < 1 || ($size[1] ?? 0) < 1 || ($size['mime'] ?? null) !== $mime) {
            return 'not_an_image';
        }
        if ((int) $size[0] * (int) $size[1] > self::MAX_PIXELS) {
            return 'too_large';
        }

        return ['mime' => $mime, 'width' => (int) $size[0], 'height' => (int) $size[1]];
    }

    /**
     * A JPEG without the segments that carry metadata: EXIF and XMP (APP1, where a phone writes
     * the GPS position), IPTC (APP13), comments and the other application segments; JFIF (APP0),
     * the colour profile (APP2) and Adobe's colour marker (APP14) stay. Everything from the
     * start of the scan on is copied as it is. The web app's own photos never carry any (a
     * canvas re-encode drops them); this covers any other client. Anything that does not walk
     * as a JPEG comes back unchanged.
     */
    public static function withoutJpegMetadata(string $jpeg): string
    {
        if (strlen($jpeg) < 4 || $jpeg[0] !== "\xFF" || $jpeg[1] !== "\xD8") {
            return $jpeg;
        }
        $keep = [0xE0, 0xE2, 0xEE];
        $out = "\xFF\xD8";
        $i = 2;
        $n = strlen($jpeg);
        while ($i + 4 <= $n) {
            if ($jpeg[$i] !== "\xFF") {
                return $jpeg;
            }
            $marker = ord($jpeg[$i + 1]);
            if ($marker === 0xFF) { // fill byte
                $i++;

                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) { // start of scan / end of image: the rest as it is
                return $out.substr($jpeg, $i);
            }
            $length = (ord($jpeg[$i + 2]) << 8) | ord($jpeg[$i + 3]);
            if ($length < 2 || $i + 2 + $length > $n) {
                return $jpeg;
            }
            $drop = ($marker >= 0xE0 && $marker <= 0xEF && ! in_array($marker, $keep, true)) || $marker === 0xFE;
            if (! $drop) {
                $out .= substr($jpeg, $i, 2 + $length);
            }
            $i += 2 + $length;
        }

        return $jpeg;
    }

    /** A new store path for a photo of this type, taken on a local date. */
    public static function mint(string $mime, string $date): string
    {
        $ext = self::MIMES[$mime] ?? 'jpg';
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d');

        return "food/{$day}-".Str::lower(Str::random(16)).".{$ext}";
    }

    /** The absolute file of a photo row (PhotoStore::absolute refuses any path not of the store's shape). */
    public static function path(Photo $photo): string
    {
        return PhotoStore::absolute((int) $photo->user_id, (string) $photo->path);
    }

    /** The folder of a photo's smaller copies at one edge length. */
    public static function cacheFile(Photo $photo, int $edge): string
    {
        $name = pathinfo((string) $photo->path, PATHINFO_FILENAME);

        return PhotoStore::root().'/'.(int) $photo->user_id.'/cache/'.$edge.'/'.$name.'.jpg';
    }

    /** Write bytes to a store path atomically (a temp file in the same folder, then a rename). */
    public static function write(int $userId, string $path, string $bytes): string
    {
        $target = PhotoStore::absolute($userId, $path);
        self::writeFile($target, $bytes);

        return $target;
    }

    public static function writeFile(string $target, string $bytes): void
    {
        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new \RuntimeException('cannot create the photo folder');
        }
        $tmp = $target.'.tmp-'.Str::lower(Str::random(8));
        if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || ! @rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write the photo');
        }
    }

    /**
     * Remove a photo's file and its smaller copies once the surrounding transaction commits (at
     * once outside one), so a rolled-back delete never loses the bytes of a row that stays.
     */
    public static function forget(Photo $photo): void
    {
        $files = [self::path($photo)];
        foreach ([PhotoImages::THUMB, PhotoImages::MODEL] as $edge) {
            $files[] = self::cacheFile($photo, $edge);
        }
        DB::afterCommit(function () use ($files) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        });
    }
}
