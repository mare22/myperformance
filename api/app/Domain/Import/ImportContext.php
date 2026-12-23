<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Models\User;
use JsonException;

/**
 * What one import run reads from and writes files to: the snapshot folder (read-only, $root) and
 * the raw store this app keeps (storage/app/raw).
 *
 * Paths given to the helpers are relative to the snapshot root ("config/journal.json").
 */
final class ImportContext
{
    public readonly string $root;

    public readonly string $rawRoot;

    public function __construct(
        string $root,
        string $rawRoot,
        /**
         * The source holds only some files (the Strava sync's staging folder):
         * a file that is absent says nothing, so nothing is reported missing.
         */
        public readonly bool $partial = false,
    ) {
        $this->root = rtrim($root, '/');
        $this->rawRoot = rtrim($rawRoot, '/');
    }

    /** Absolute path of a snapshot file. */
    public function path(string $relative): string
    {
        return $this->root.'/'.ltrim($relative, '/');
    }

    public function exists(string $relative): bool
    {
        return is_file($this->path($relative));
    }

    /**
     * The decoded JSON of a snapshot file, or null when the file is absent.
     *
     * @throws ImportException when it exists but is not readable JSON
     */
    public function readJson(string $relative): mixed
    {
        $text = $this->readText($relative);
        if ($text === null) {
            return null;
        }

        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImportException("{$relative} is not valid JSON: {$e->getMessage()}", 0, $e);
        }
    }

    /** A snapshot file's text, or null when it is absent. */
    public function readText(string $relative): ?string
    {
        $path = $this->path($relative);
        if (! is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new ImportException("{$relative} exists but cannot be read");
        }

        return $text;
    }

    /**
     * Snapshot files in one folder matching a glob pattern, as absolute paths in natural order
     * (so numeric names sort as numbers).
     *
     * @return list<string>
     */
    public function files(string $relativeDir, string $pattern = '*'): array
    {
        $files = glob($this->path($relativeDir).'/'.$pattern, GLOB_NOSORT) ?: [];
        $files = array_values(array_filter($files, 'is_file'));
        natsort($files);

        return array_values($files);
    }

    /**
     * Absolute path in a user's raw store: "{rawRoot}/{user}/{relative}". $relative is what
     * activities.raw_path and activity_streams.path hold ("activities/123.json").
     */
    public function rawPath(User|int $user, string $relative): string
    {
        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return $this->rawRoot.'/'.$id.'/'.ltrim($relative, '/');
    }

    /**
     * Copy a file into place atomically (temp file + rename), creating folders as needed. Does
     * nothing when the target already holds the same bytes (SHA-256), so reading a file again
     * does not rewrite the raw store. The copy keeps the bytes exactly:
     * raw files stay the source of truth.
     *
     * @return bool whether a file was written
     */
    public function copyFile(string $source, string $target, ?string $sourceSha256 = null): bool
    {
        if ($this->sameFile($source, $target, $sourceSha256)) {
            return false;
        }
        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new ImportException("cannot create {$dir}");
        }
        $tmp = $target.'.tmp-'.getmypid();
        if (! @copy($source, $tmp)) {
            @unlink($tmp);
            throw new ImportException('cannot copy '.basename($source).' into '.$dir);
        }
        if (! @rename($tmp, $target)) {
            @unlink($tmp);
            throw new ImportException('cannot move '.basename($target).' into place');
        }

        return true;
    }

    /** Whether $target already holds the same bytes as $source (size first, then SHA-256). */
    public function sameFile(string $source, string $target, ?string $sourceSha256 = null): bool
    {
        if (! is_file($target) || @filesize($target) !== @filesize($source)) {
            return false;
        }

        return hash_file('sha256', $target) === ($sourceSha256 ?? hash_file('sha256', $source));
    }
}
