<?php

declare(strict_types=1);

namespace App\Domain\Garmin;

use App\Domain\Sources\Contracts\SourceClient;
use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;
use App\Models\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use ZipArchive;

/**
 * Garmin's Personal API for one connected user and one run:
 * the activity list, an activity's detail and its original file. Every request counts toward the
 * run's share (`max_requests_per_run`: Garmin publishes no limits, so the share is small).
 *
 * - A token from GarminTokens (reused, exchanged rarely); a 401 exchanges once more if allowed.
 * - 429: the connection is paused, longer each time in a row, and the run ends; nothing sleeps
 *   except the short retries (2, 4, 8 s) after a 5xx or a lost connection.
 * - 404 is null: a deleted activity (detail) or no file (a manual entry).
 */
final class GarminClient implements SourceClient
{
    private int $requests = 0;

    public function __construct(
        private readonly GarminTokens $tokens,
        private readonly SourceConnection $connection,
        private readonly ?int $cap,
        private readonly string $timezone,
    ) {}

    /** @return iterable<ListedActivity> */
    public function listSince(?CarbonImmutable $since): iterable
    {
        $size = max(1, (int) config('garmin.list_page_size'));
        $query = ['limit' => $size, 'excludeChildren' => 'false', 'endDate' => now($this->timezone)->addDay()->toDateString()];
        if ($since !== null) {
            // the listing reads local dates: a day before the anchor's covers any zone
            $query['startDate'] = $since->setTimezone($this->timezone)->subDay()->toDateString();
        }
        for ($start = 0; ; $start += $size) {
            $page = $this->get('/activitylist-service/activities/search/activities', $query + ['start' => $start]);
            $rows = is_array($page) && array_is_list($page) ? array_values(array_filter($page, 'is_array')) : [];
            foreach ($rows as $summary) {
                $listed = self::listed($summary);
                if ($listed !== null && $listed->startUtc->gte($since ?? CarbonImmutable::createFromTimestampUTC(0))) {
                    yield $listed;
                }
            }
            if (count($rows) < $size) {
                break;
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function detail(string $externalId): ?array
    {
        $detail = $this->get('/activity-service/activity/'.rawurlencode($externalId));

        return is_array($detail) ? $detail : null;
    }

    public function file(string $externalId): ?RawFile
    {
        $zip = $this->get('/download-service/files/activity/'.rawurlencode($externalId), raw: true);
        if (! is_string($zip) || $zip === '') {
            return RawFile::none(RawFile::FIT); // a manual entry has no file
        }
        $fit = self::fitInZip($zip);

        return $fit === null ? RawFile::none(RawFile::FIT) : RawFile::fit($fit);
    }

    public function requests(): int
    {
        return $this->requests;
    }

    /** A listed summary as the engine reads it, or null without an id or a start (a multisport parent is skipped: its parts are listed). */
    public static function listed(array $summary): ?ListedActivity
    {
        $id = $summary['activityId'] ?? null;
        $gmt = is_string($summary['startTimeGMT'] ?? null) ? $summary['startTimeGMT'] : null;
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id)) || $gmt === null || ($summary['isParent'] ?? false) === true) {
            return null;
        }

        return new ListedActivity((string) $id, CarbonImmutable::parse($gmt, 'UTC'), $summary);
    }

    /** The first .fit entry of a zip, or null. */
    public static function fitInZip(string $zip): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'mp-garmin-');
        if ($path === false) {
            return null;
        }
        try {
            file_put_contents($path, $zip);
            $archive = new ZipArchive;
            if ($archive->open($path) !== true) {
                return str_starts_with(substr($zip, 8, 4), '.FIT') ? $zip : null; // a bare FIT file
            }
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = (string) $archive->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.fit')) {
                    $bytes = $archive->getFromIndex($i);
                    $archive->close();

                    return is_string($bytes) && $bytes !== '' ? $bytes : null;
                }
            }
            $archive->close();

            return null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>|string|null JSON as an array, the body when $raw, null on 404
     */
    private function get(string $path, array $query = [], bool $raw = false): array|string|null
    {
        $refused = 0;
        $failures = 0;
        while (true) {
            if ($this->cap !== null && $this->requests >= $this->cap) {
                throw new GarminError('run_cap', 'This run used its share of Garmin requests; the next run continues.', 429);
            }
            $token = $this->tokens->accessToken($this->connection);
            $this->requests++;
            try {
                $response = Http::withToken($token)->accept($raw ? '*/*' : 'application/json')
                    ->timeout(GarminConfig::timeout())->get(GarminConfig::apiBase().$path, $query);
            } catch (ConnectionException) {
                if (++$failures > 3) {
                    throw GarminError::unavailable();
                }
                Sleep::for(2 ** $failures)->seconds();

                continue;
            }
            if ($response->successful()) {
                return $raw ? $response->body() : self::json($response);
            }
            if ($response->status() === 404) {
                return null;
            }
            if ($response->status() === 401 && ++$refused <= 1) {
                $this->tokens->exchange($this->connection, force: true);

                continue;
            }
            if ($response->status() === 429) {
                $retry = $response->json('retryInSeconds');
                $e = GarminTokens::blocked(is_numeric($retry) ? (int) $retry : 0);
                GarminTokens::record($this->connection, $e);
                throw GarminError::paused(CarbonImmutable::parse($this->connection->paused_until ?? now()));
            }
            if ($response->serverError() && ++$failures <= 3) {
                Sleep::for(2 ** $failures)->seconds();

                continue;
            }

            throw $response->status() === 401
                ? new GarminError('token_rejected', 'Garmin refused the token it issued; the next run tries again.', 502)
                : ($response->serverError() ? GarminError::unavailable() : new GarminError('garmin_error', 'Garmin refused a request.', 502, ['garmin_status' => $response->status()]));
        }
    }

    /** @return array<mixed>|null */
    private static function json(Response $response): ?array
    {
        $json = $response->json();

        return is_array($json) ? $json : null;
    }
}
