<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A synthetic Strava (OAuth + API v3) behind Http::fake, so no test ever reaches strava.com.
 * It behaves like the real one where the app depends on it:
 *
 * - a refresh token is used once: an exchange rotates it, and the old one is refused (400);
 * - the API reports both rate limits in X-RateLimit-* and X-ReadRateLimit-* headers and answers
 *   429 once the 15-minute budget is spent; the streams endpoint sends no rate headers;
 * - a deleted activity is a 404; a revoked grant is a 401 and its refresh token a 400.
 *
 * State can live in a file (shared(): the token-rotation test forks real processes, each with its
 * own Http::fake, and they must see one Strava), guarded by flock.
 */
final class MockStrava
{
    public const CLIENT_ID = '424242';

    public const CLIENT_SECRET = 'synthetic-client-secret';

    public const VERIFY_TOKEN = 'synthetic-verify-token';

    /** the webhook subscription the application made (events carry it) */
    public const SUBSCRIPTION_ID = 99;

    /** @var array<string, mixed> */
    private array $s;

    private ?string $file = null;

    public function __construct(public int $athleteId = 7001)
    {
        $this->s = [
            'codes' => [],              // code => athlete id
            'access' => [],             // token => [athlete, expires]
            'refresh' => [],            // token => athlete (valid ones)
            'used_refresh' => [],       // tokens Strava has already replaced
            'activities' => [],         // id => summary
            'details' => [],            // id => detail extras
            'streams' => [],            // id => streams
            'deleted' => [],            // id => true
            'calls' => [],              // "METHOD path" list
            'token_calls' => 0,
            'deauthorized' => 0,
            'short_used' => 0, 'daily_used' => 0, 'short_limit' => 200, 'daily_limit' => 2000,
            'read_short_used' => 0, 'read_daily_used' => 0, 'read_short_limit' => 100, 'read_daily_limit' => 1000,
            'fail_next' => [],          // status codes to answer the next API requests with
            'subscriptions' => [],
        ];
    }

    public static function credentials(): array
    {
        return ['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET, 'verify_token' => self::VERIFY_TOKEN,
            'subscription_id' => self::SUBSCRIPTION_ID];
    }

    /** Configure the app for it and install the fake (strays refused). */
    public function install(): self
    {
        config(['strava.credentials' => self::credentials()]);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->handle($request));

        return $this;
    }

    /** Keep the state in a file instead of memory (shared by forked processes). */
    public function shared(string $file): self
    {
        $this->file = $file;
        file_put_contents($file, serialize($this->s));

        return $this;
    }

    public function code(?int $athlete = null): string
    {
        $code = 'code-'.Str::random(12);
        $this->mutate(fn (array &$s) => $s['codes'][$code] = $athlete ?? $this->athleteId);

        return $code;
    }

    /** Tokens as if a connect happened: [access, refresh]; access expires in $expiresIn seconds. */
    public function grant(int $expiresIn = 6 * 3600, ?int $athlete = null): array
    {
        $access = 'acc-'.Str::random(16);
        $refresh = 'ref-'.Str::random(16);
        $athlete ??= $this->athleteId;
        $this->mutate(function (array &$s) use ($access, $refresh, $athlete, $expiresIn) {
            $s['access'][$access] = [$athlete, time() + $expiresIn];
            $s['refresh'][$refresh] = $athlete;
        });

        return [$access, $refresh];
    }

    /** A synthetic run (or other sport) $daysAgo before now, with detail and streams. */
    public function activity(int $id, int $daysAgo, string $sport = 'Run', array $extra = []): self
    {
        $start = CarbonImmutable::now('UTC')->subDays($daysAgo)->setTime(6, 30);
        $summary = array_replace([
            'id' => $id, 'id_str' => (string) $id, 'name' => "Synthetic {$sport} {$id}", 'sport_type' => $sport, 'type' => $sport,
            'start_date' => $start->format('Y-m-d\TH:i:s\Z'), 'start_date_local' => $start->addHour()->format('Y-m-d\TH:i:s\Z'),
            'timezone' => '(GMT+01:00) Europe/Belgrade', 'utc_offset' => 3600.0,
            'distance' => $sport === 'WeightTraining' ? 0.0 : 8000.0, 'moving_time' => 2700, 'elapsed_time' => 2800,
            'total_elevation_gain' => 40.0, 'elev_high' => 120.0, 'elev_low' => 80.0,
            'average_speed' => 2.96, 'max_speed' => 4.1, 'has_heartrate' => true, 'average_heartrate' => 142.0, 'max_heartrate' => 165.0,
            'manual' => false, 'trainer' => false, 'commute' => false, 'private' => false, 'workout_type' => null,
            'map' => ['summary_polyline' => null], 'athlete' => ['id' => $this->athleteId],
        ], $extra);
        $n = 60;
        $streams = [
            'time' => ['data' => range(0, ($n - 1) * 45, 45)],
            'distance' => ['data' => array_map(fn ($i) => round($i * 8000 / ($n - 1), 1), range(0, $n - 1))],
            'heartrate' => ['data' => array_map(fn ($i) => 120 + intdiv($i, 2), range(0, $n - 1))],
            'altitude' => ['data' => array_map(fn ($i) => 80 + ($i % 20), range(0, $n - 1))],
            'velocity_smooth' => ['data' => array_fill(0, $n, 2.96)],
            'moving' => ['data' => array_fill(0, $n, true)],
        ];
        $this->mutate(function (array &$s) use ($id, $summary, $streams) {
            $s['activities'][$id] = $summary;
            $s['details'][$id] = ['description' => null, 'calories' => 520.0, 'laps' => [
                ['id' => $id * 10 + 1, 'lap_index' => 1, 'distance' => 8000.0, 'elapsed_time' => 2800, 'moving_time' => 2700, 'average_speed' => 2.96, 'average_heartrate' => 142.0],
            ], 'splits_metric' => [['split' => 1, 'distance' => 1000.0, 'elapsed_time' => 340, 'moving_time' => 338, 'average_speed' => 2.96]], 'best_efforts' => []];
            $s['streams'][$id] = $streams;
        });

        return $this;
    }

    public function deleteActivity(int $id): self
    {
        $this->mutate(function (array &$s) use ($id) {
            unset($s['activities'][$id]);
            $s['deleted'][$id] = true;
        });

        return $this;
    }

    /** Revoke every grant (the athlete deauthorized the app on strava.com). */
    public function revokeAll(): self
    {
        $this->mutate(function (array &$s) {
            $s['access'] = [];
            $s['refresh'] = [];
        });

        return $this;
    }

    /** Answer the next API requests with these statuses (e.g. [401], [429], [500, 500]). */
    public function failNext(int ...$statuses): self
    {
        $this->mutate(fn (array &$s) => $s['fail_next'] = array_merge($s['fail_next'], $statuses));

        return $this;
    }

    public function usage(int $short, int $daily = 0): self
    {
        $this->mutate(function (array &$s) use ($short, $daily) {
            $s['short_used'] = $s['read_short_used'] = $short;
            $s['daily_used'] = $s['read_daily_used'] = $daily;
        });

        return $this;
    }

    /** @return mixed a piece of state ("token_calls", "calls", "refresh", ...) */
    public function get(string $key): mixed
    {
        return $this->load()[$key];
    }

    /** @return list<string> the API calls made, as "GET /athlete/activities" */
    public function calls(string $prefix = ''): array
    {
        return array_values(array_filter($this->get('calls'), fn ($c) => str_starts_with($c, $prefix)));
    }

    public function handle(Request $request): mixed
    {
        $url = parse_url($request->url());
        $path = $url['path'] ?? '';
        parse_str($url['query'] ?? '', $query);
        $method = $request->method();
        $this->mutate(fn (array &$s) => $s['calls'][] = "{$method} ".preg_replace('#^/(api/v3|oauth)#', '', $path));

        if (str_starts_with($path, '/oauth/')) {
            return $this->oauth(substr($path, 7), $request->data());
        }
        if (str_starts_with($path, '/api/v3/push_subscriptions')) {
            return Http::response($this->load()['subscriptions']);
        }

        return $this->api(substr($path, 7), $query, $request);
    }

    /** @param  array<string, mixed>  $form */
    private function oauth(string $what, array $form): mixed
    {
        return $this->mutate(function (array &$s) use ($what, $form) {
            if ($what === 'deauthorize') {
                $athlete = $s['access'][$form['access_token'] ?? '']['0'] ?? null;
                if ($athlete === null) {
                    return Http::response(['message' => 'Authorization Error'], 401);
                }
                $s['deauthorized']++;
                $s['access'] = array_filter($s['access'], fn ($a) => $a[0] !== $athlete);
                $s['refresh'] = array_filter($s['refresh'], fn ($a) => $a !== $athlete);

                return Http::response(['access_token' => $form['access_token']]);
            }
            if (($form['client_id'] ?? null) !== self::CLIENT_ID || ($form['client_secret'] ?? null) !== self::CLIENT_SECRET) {
                return Http::response(['message' => 'Bad Request'], 400);
            }
            $s['token_calls']++;
            if (($form['grant_type'] ?? null) === 'authorization_code') {
                $athlete = $s['codes'][$form['code'] ?? ''] ?? null;
                unset($s['codes'][$form['code'] ?? '']);
                if ($athlete === null) {
                    return Http::response(['message' => 'Bad Request', 'errors' => [['resource' => 'AuthorizationCode', 'code' => 'invalid']]], 400);
                }

                return Http::response($this->issue($s, $athlete) + ['athlete' => ['id' => $athlete, 'firstname' => 'Synthetic', 'lastname' => 'Athlete']]);
            }
            $old = $form['refresh_token'] ?? '';
            $athlete = $s['refresh'][$old] ?? null;
            if ($athlete === null) {
                return Http::response(['message' => 'Bad Request', 'errors' => [['resource' => 'RefreshToken', 'field' => 'refresh_token', 'code' => 'invalid']]], 400);
            }
            unset($s['refresh'][$old]);
            $s['used_refresh'][] = $old;
            usleep(20000); // a real exchange takes a while: long enough for racing workers to overlap

            return Http::response($this->issue($s, $athlete));
        });
    }

    /** @param  array<string, mixed>  $s */
    private function issue(array &$s, int $athlete): array
    {
        $access = 'acc-'.Str::random(16);
        $refresh = 'ref-'.Str::random(16);
        $s['access'][$access] = [$athlete, time() + 6 * 3600];
        $s['refresh'][$refresh] = $athlete;

        return ['token_type' => 'Bearer', 'access_token' => $access, 'refresh_token' => $refresh,
            'expires_at' => time() + 6 * 3600, 'expires_in' => 6 * 3600];
    }

    /** @param  array<string, mixed>  $query */
    private function api(string $path, array $query, Request $request): mixed
    {
        return $this->mutate(function (array &$s) use ($path, $query, $request) {
            $streams = (bool) preg_match('#^/activities/\d+/streams$#', $path);
            if ($s['fail_next'] !== []) {
                $status = array_shift($s['fail_next']);

                return Http::response(['message' => 'synthetic failure'], $status, $streams ? [] : $this->headers($s));
            }
            $token = trim(str_replace('Bearer', '', $request->header('Authorization')[0] ?? ''));
            $grant = $s['access'][$token] ?? null;
            if ($grant === null || $grant[1] < time()) {
                return Http::response(['message' => 'Authorization Error'], 401, $this->headers($s));
            }
            if (! $streams) {
                if ($s['short_used'] >= $s['short_limit'] || $s['read_short_used'] >= $s['read_short_limit']) {
                    return Http::response(['message' => 'Rate Limit Exceeded'], 429, $this->headers($s));
                }
                $s['short_used']++;
                $s['daily_used']++;
                $s['read_short_used']++;
                $s['read_daily_used']++;
            }
            $headers = $streams ? [] : $this->headers($s);

            if ($path === '/athlete') {
                return Http::response(['id' => $grant[0], 'firstname' => 'Synthetic'], 200, $headers);
            }
            if ($path === '/athlete/activities') {
                $after = isset($query['after']) ? (int) $query['after'] : null;
                $list = array_values(array_filter($s['activities'], fn ($a) => $after === null || strtotime($a['start_date']) > $after));
                usort($list, fn ($a, $b) => strcmp($b['start_date'], $a['start_date']));
                $per = (int) ($query['per_page'] ?? 30);
                $page = (int) ($query['page'] ?? 1);

                return Http::response(array_slice($list, ($page - 1) * $per, $per), 200, $headers);
            }
            if (preg_match('#^/activities/(\d+)$#', $path, $m)) {
                $id = (int) $m[1];
                if (! isset($s['activities'][$id])) {
                    return Http::response(['message' => 'Record Not Found'], 404, $headers);
                }

                return Http::response($s['activities'][$id] + $s['details'][$id], 200, $headers);
            }
            if ($streams && preg_match('#^/activities/(\d+)/streams$#', $path, $m)) {
                $id = (int) $m[1];

                return isset($s['activities'][$id])
                    ? Http::response($s['streams'][$id], 200)
                    : Http::response(['message' => 'Record Not Found'], 404);
            }

            return Http::response(['message' => 'Record Not Found'], 404, $headers);
        });
    }

    /** @param  array<string, mixed>  $s */
    private function headers(array $s): array
    {
        return [
            'X-RateLimit-Limit' => "{$s['short_limit']},{$s['daily_limit']}",
            'X-RateLimit-Usage' => "{$s['short_used']},{$s['daily_used']}",
            'X-ReadRateLimit-Limit' => "{$s['read_short_limit']},{$s['read_daily_limit']}",
            'X-ReadRateLimit-Usage' => "{$s['read_short_used']},{$s['read_daily_used']}",
        ];
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        if ($this->file === null) {
            return $this->s;
        }
        $fh = fopen($this->file, 'r');
        flock($fh, LOCK_SH);
        $s = unserialize((string) stream_get_contents($fh));
        flock($fh, LOCK_UN);
        fclose($fh);

        return $s;
    }

    /**
     * Change the state under the file lock (or in memory), returning what $fn returns.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>&): T  $fn
     * @return T
     */
    private function mutate(callable $fn): mixed
    {
        if ($this->file === null) {
            return $fn($this->s);
        }
        $fh = fopen($this->file, 'c+');
        flock($fh, LOCK_EX);
        $s = unserialize((string) stream_get_contents($fh));
        $result = $fn($s);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, serialize($s));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return $result;
    }
}
