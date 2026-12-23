<?php

declare(strict_types=1);

namespace App\Domain\Import\Training;

use App\Domain\Import\ImportException;
use App\Models\Activity;
use App\Models\User;
use JsonException;

/**
 * Reads the raw store (config import.raw_root, default storage/app/raw): every Strava
 * response as received, one folder per user. activities.raw_path ("activities/{id}.json") and
 * activity_streams.path ("streams/{id}.json.gz") are relative to the owner's folder,
 * {root}/{user_id}/. Everything in the database is rebuilt from these files, never by
 * downloading again.
 */
final class RawStore
{
    public static function root(): string
    {
        return rtrim((string) config('import.raw_root', storage_path('app/raw')), '/');
    }

    /** Absolute path of a stored relative path; refuses anything that climbs out of the store. */
    public static function path(User|int $user, string $relative): string
    {
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
            throw new ImportException('not a raw store path');
        }
        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return self::root().'/'.$id.'/'.$relative;
    }

    /**
     * The cached activity record {summary, detail, fetched}, or null when there is no file.
     *
     * @return array<string, mixed>|null
     */
    public static function activity(Activity $activity): ?array
    {
        if ($activity->raw_path === null) {
            return null;
        }
        $path = self::path((int) $activity->user_id, $activity->raw_path);
        if (! is_file($path)) {
            return null;
        }
        try {
            $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImportException('raw activity is not valid JSON', 0, $e);
        }

        return is_array($record) ? $record : null;
    }

    /**
     * An activity's streams as {type: [values...]}; []
     * when Strava answered with none, null when there is no stream file.
     *
     * @return array<string, list<mixed>>|null
     */
    public static function streams(Activity $activity): ?array
    {
        $relative = $activity->stream?->path ?? "streams/{$activity->strava_id}.json.gz";
        $path = self::path((int) $activity->user_id, $relative);
        if (! is_file($path)) {
            return null;
        }
        $json = @gzdecode((string) file_get_contents($path));
        if ($json === false) {
            throw new ImportException('raw stream file is not gzip');
        }
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImportException('raw stream file is not valid JSON', 0, $e);
        }
        $out = [];
        foreach ((is_array($payload['streams'] ?? null) ? $payload['streams'] : []) as $key => $stream) {
            $data = is_array($stream) && array_key_exists('data', $stream) ? $stream['data'] : $stream;
            if (is_array($data)) {
                $out[(string) $key] = $data;
            }
        }

        return $out;
    }
}
