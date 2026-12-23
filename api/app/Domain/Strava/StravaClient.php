<?php

declare(strict_types=1);

namespace App\Domain\Strava;

use App\Domain\Sources\Contracts\SourceClient;
use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;
use App\Models\SourceConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Strava API v3 for one connected account: every request is
 * checked against the application's shared budget first (Budget::preflight), updates it from the
 * response headers, and counts toward this run's share (`max_requests_per_run`).
 *
 * - 401: the access token is refreshed once (forced) and the request repeated.
 * - 429: the window is marked spent and RateLimited is thrown (no sleeping in a job).
 * - 5xx and a lost connection: retried with 2, 4, 8 s of backoff, then a StravaError.
 * - 404 is null where the caller allows it (a deleted activity).
 *
 * It is the Strava side of SourceClient: listSince() pages through the
 * athlete's activities.
 */
final class StravaClient implements SourceClient
{
    public int $requests = 0;

    public function __construct(
        private readonly TokenManager $tokens,
        private readonly SourceConnection $account,
        private readonly ?int $cap = null,
    ) {}

    /**
     * Every activity after $since (whole seconds; null: the whole history), page by page, 200 a
     * page, until a page comes back short. A summary without an id is skipped.
     *
     * @return iterable<ListedActivity>
     */
    public function listSince(?CarbonImmutable $since): iterable
    {
        $after = $since?->getTimestamp();
        for ($page = 1; ; $page++) {
            $batch = $this->activities($after, $page);
            foreach ($batch as $summary) {
                $id = StravaId::of($summary);
                if ($id === null) {
                    continue;
                }
                yield new ListedActivity(
                    (string) $id,
                    CarbonImmutable::parse(is_string($summary['start_date'] ?? null) ? $summary['start_date'] : '1970-01-01T00:00:00Z')->utc(),
                    $summary,
                );
            }
            if (count($batch) < 200) {
                break;
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function detail(string $externalId): ?array
    {
        return $this->activity((int) $externalId);
    }

    public function file(string $externalId): ?RawFile
    {
        return RawFile::stravaStreams($this->streams((int) $externalId));
    }

    public function requests(): int
    {
        return $this->requests;
    }

    /** @return array<string, mixed> */
    public function athlete(): array
    {
        return (array) $this->get('/athlete');
    }

    /**
     * One page of the athlete's activity summaries.
     *
     * @return list<array<string, mixed>>
     */
    public function activities(?int $afterEpoch, int $page, int $perPage = 200): array
    {
        $query = ['per_page' => $perPage, 'page' => $page];
        if ($afterEpoch !== null) {
            $query['after'] = $afterEpoch;
        }

        return array_values(array_filter((array) $this->get('/athlete/activities', $query), 'is_array'));
    }

    /** @return array<string, mixed>|null null when Strava says 404 (deleted, or not visible) */
    public function activity(int $id): ?array
    {
        return $this->get("/activities/{$id}", ['include_all_efforts' => 'true'], allow404: true);
    }

    /** @return array<string, mixed>|null the streams keyed by type, null on 404 */
    public function streams(int $id): ?array
    {
        return $this->get("/activities/{$id}/streams", ['keys' => (string) config('strava.stream_keys'), 'key_by_type' => 'true'], allow404: true);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>|null
     */
    public function get(string $path, array $query = [], bool $allow404 = false): ?array
    {
        $unauthorized = 0;
        $failures = 0;
        while (true) {
            if ($this->cap !== null && $this->requests >= $this->cap) {
                throw new StravaError('run_cap', 'This run used its share of the Strava budget; the next run continues.', 429);
            }
            Budget::preflight();
            $token = $this->tokens->accessToken($this->account);
            $this->requests++;
            try {
                $response = Http::baseUrl((string) config('strava.api_base'))->acceptJson()
                    ->timeout((int) config('strava.timeout_seconds'))->withToken($token)->get($path, $query);
            } catch (ConnectionException) {
                if (++$failures > 3) {
                    throw new StravaError('strava_unreachable', 'Strava could not be reached; the next run tries again.', 502);
                }
                Sleep::for(2 ** $failures)->seconds();

                continue;
            }
            Budget::update($response->headers());

            if ($response->successful()) {
                $json = $response->json();

                return is_array($json) ? $json : null;
            }
            if ($response->status() === 404 && $allow404) {
                return null;
            }
            if ($response->status() === 401 && ++$unauthorized <= 1) {
                $this->tokens->refresh($this->account, force: true);

                continue;
            }
            if ($response->status() === 429) {
                throw Budget::exhausted($response->headers());
            }
            if ($response->serverError() && ++$failures <= 3) {
                Sleep::for(2 ** $failures)->seconds();

                continue;
            }

            throw $this->failure($response);
        }
    }

    private function failure(Response $response): StravaError
    {
        return match (true) {
            $response->status() === 401 => StravaError::tokenInvalid(),
            $response->serverError() => new StravaError('strava_unavailable', 'Strava is not answering properly; the next run tries again.', 502),
            default => new StravaError('strava_error', 'Strava refused a request.', 502, ['strava_status' => $response->status()]),
        };
    }
}
