<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * A synthetic Garmin Personal API behind Http::fake, so no test ever reaches Garmin. It behaves
 * like the real one where the app depends on it:
 *
 * - the token endpoint takes `Authorization: ApiKey <key>` and answers the bare JWT as plain text,
 *   its `exp` 24 h on, its `garmin_guid` the account; an unknown key is a 401; blocked() makes it
 *   answer Garmin's `{"count":..,"limit":100,"retryInSeconds":-1}`;
 * - the data endpoints take the bearer JWT (a 401 when it is unknown or expired), list activities
 *   by local date, newest first, in pages, answer a detail, and a zip with the activity's FIT file
 *   (synthetic, Tests\Support\FitBuilder); a deleted activity or a manual one without a file is 404.
 */
final class MockGarmin
{
    public const KEY = 'synthetic-personal-api-key';

    public const GUID = '6f1c2a54-0b7e-4c1d-9a3e-5d2f7e8b9c01';

    /** @var array<string, mixed> */
    public array $s = [
        'keys' => [self::KEY => self::GUID],
        'tokens' => [],
        'activities' => [],
        'details' => [],
        'files' => [],
        'calls' => [],
        'token_calls' => 0,
        'blocked' => false,
        'fail_next' => [],
    ];

    public function install(): self
    {
        config(['garmin.enabled' => true, 'garmin.api_base' => 'https://personal.connectapi.garmin.com']);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->handle($request));

        return $this;
    }

    /** Another key, for another Garmin account. */
    public function key(string $key, string $guid): self
    {
        $this->s['keys'][$key] = $guid;

        return $this;
    }

    public function blocked(bool $on = true): self
    {
        $this->s['blocked'] = $on;

        return $this;
    }

    /** Answer the next data requests with these statuses (e.g. 429, 500). */
    public function failNext(int ...$statuses): self
    {
        $this->s['fail_next'] = array_merge($this->s['fail_next'], $statuses);

        return $this;
    }

    /** Forget every token issued (they expired or were revoked). */
    public function expireTokens(): self
    {
        $this->s['tokens'] = [];

        return $this;
    }

    /**
     * A synthetic activity $daysAgo before now at 06:30 UTC (07:30 in Belgrade), with its detail and,
     * unless manual, a FIT file of $samples one-second samples.
     *
     * @param  array<string, mixed>  $extra  list-summary fields to replace
     */
    public function activity(int $id, int $daysAgo, string $type = 'running', array $extra = [], int $samples = 120): self
    {
        $start = CarbonImmutable::now('UTC')->subDays($daysAgo)->setTime(6, 30);
        $foot = in_array($type, ['running', 'trail_running', 'treadmill_running', 'walking', 'hiking'], true);
        $summary = array_replace([
            'activityId' => $id,
            'activityName' => "Synthetic {$type} {$id}",
            'description' => null,
            'startTimeLocal' => $start->addHour()->format('Y-m-d H:i:s'),
            'startTimeGMT' => $start->format('Y-m-d H:i:s'),
            'activityType' => ['typeId' => 1, 'typeKey' => $type, 'parentTypeId' => 17],
            'eventType' => ['typeId' => 9, 'typeKey' => 'uncategorized'],
            'distance' => $type === 'strength_training' ? 0.0 : 3.0 * ($samples - 1),
            'duration' => (float) ($samples - 1),
            'elapsedDuration' => (float) ($samples - 1),
            'movingDuration' => (float) ($samples - 1),
            'elevationGain' => $type === 'strength_training' ? 0.0 : 12.0,
            'elevationLoss' => $type === 'strength_training' ? 0.0 : 10.0,
            'minElevation' => 100.0,
            'maxElevation' => 112.0,
            'averageSpeed' => 3.0,
            'maxSpeed' => 3.4,
            'hasPolyline' => $type !== 'strength_training',
            'calories' => 300.0,
            'averageHR' => 140.0,
            'maxHR' => 160.0,
            'averageRunningCadenceInStepsPerMinute' => $foot ? 170.0 : null,
            'privacy' => ['typeId' => 2, 'typeKey' => 'private'],
            'manufacturer' => 'GARMIN',
            'manualActivity' => false,
        ], $extra);
        $this->s['activities'][$id] = $summary;
        $this->s['details'][$id] = [
            'activityId' => $id,
            'timeZoneUnitDTO' => ['unitId' => 124, 'unitKey' => 'Europe/Belgrade', 'timeZone' => 'Europe/Belgrade'],
            'metadataDTO' => ['manualActivity' => (bool) ($summary['manualActivity'] ?? false), 'trimmed' => false],
            'summaryDTO' => ['startTimeGMT' => $start->format('Y-m-d\TH:i:s.0'), 'startTimeLocal' => $start->addHour()->format('Y-m-d\TH:i:s.0'),
                'distance' => $summary['distance'], 'averageRunCadence' => $summary['averageRunningCadenceInStepsPerMinute'], 'directWorkoutRpe' => 60],
        ];
        $this->s['files'][$id] = ($summary['manualActivity'] ?? false) ? null : self::zip($id, self::fit($start, $samples, $type === 'strength_training'));

        return $this;
    }

    public function deleteActivity(int $id): self
    {
        unset($this->s['activities'][$id], $this->s['details'][$id], $this->s['files'][$id]);

        return $this;
    }

    /** @return list<string> "METHOD path" of every request */
    public function calls(string $prefix = ''): array
    {
        return array_values(array_filter($this->s['calls'], fn ($c) => str_starts_with($c, $prefix)));
    }

    /** A synthetic FIT run (or a gym session: heart rate only) from Tests\Support\FitBuilder. */
    public static function fit(CarbonImmutable $start, int $samples, bool $gym = false): string
    {
        $t0 = $start->getTimestamp();
        $b = (new FitBuilder)->message('file_id', ['type' => 4, 'manufacturer' => 1, 'product' => 4315, 'time_created' => $t0]);
        for ($i = 0; $i < $samples; $i++) {
            $b->message('record', $gym ? ['timestamp' => $t0 + $i, 'heart_rate' => 110 + $i % 20] : [
                'timestamp' => $t0 + $i, 'distance' => 3.0 * $i, 'enhanced_speed' => 3.0, 'enhanced_altitude' => 100.0 + 0.1 * $i,
                'heart_rate' => 130 + $i % 20, 'cadence' => 85, 'position_lat' => FitBuilder::semicircles(45.25 + $i * 0.00003),
                'position_long' => FitBuilder::semicircles(19.85),
            ]);
        }
        $end = $t0 + $samples - 1;

        return $b->message('lap', ['timestamp' => $end, 'start_time' => $t0, 'total_elapsed_time' => $samples - 1, 'total_timer_time' => $samples - 1,
            'total_distance' => $gym ? 0.0 : 3.0 * ($samples - 1), 'avg_heart_rate' => 140])
            ->message('activity', ['timestamp' => $end, 'local_timestamp' => $end + 3600, 'num_sessions' => 1, 'type' => 0])
            ->bytes();
    }

    public static function zip(int $id, string $fit): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mp-mockgarmin-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString("{$id}_ACTIVITY.fit", $fit);
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** A JWT shaped like Garmin's (the app reads `exp` and `garmin_guid`, never the signature). */
    public static function jwt(string $guid, int $exp): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $claims = ['client_ecosystem' => 'GARMIN', 'client_id' => 'personal-api', 'client_type' => 'PERSONAL', 'exp' => $exp,
            'garmin_guid' => $guid, 'iat' => $exp - 86400, 'iss' => 'synthetic', 'jti' => Str::random(12), 'scope' => ['CONNECT_READ']];

        return $b64('{"alg":"RS256","typ":"JWT"}').'.'.$b64((string) json_encode($claims)).'.'.$b64(Str::random(32));
    }

    public function handle(Request $request): mixed
    {
        $url = parse_url($request->url());
        $path = $url['path'] ?? '';
        parse_str($url['query'] ?? '', $query);
        $this->s['calls'][] = $request->method().' '.$path;
        if (str_ends_with($path, '/activities/search/activities')) {
            $this->s['searches'][] = $query; // the listing's window, for tests
        }

        if (str_ends_with($path, '/personal-api-key/token')) {
            $this->s['token_calls']++;
            if ($this->s['blocked']) {
                return Http::response(['count' => 244, 'limit' => 100, 'retryInSeconds' => -1], 429);
            }
            $key = preg_replace('/^ApiKey\s+/', '', $request->header('Authorization')[0] ?? '');
            $guid = $this->s['keys'][$key] ?? null;
            if ($guid === null) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }
            $exp = CarbonImmutable::now()->addDay()->getTimestamp();
            $jwt = self::jwt($guid, $exp);
            $this->s['tokens'][$jwt] = [$guid, $exp];

            return Http::response($jwt, 200, ['Content-Type' => 'text/plain']);
        }

        $bearer = preg_replace('/^Bearer\s+/', '', $request->header('Authorization')[0] ?? '');
        [$guid, $exp] = $this->s['tokens'][$bearer] ?? [null, 0];
        if ($guid === null || $exp < CarbonImmutable::now()->getTimestamp()) {
            return Http::response(['message' => 'Unauthorized'], 401);
        }
        if ($this->s['fail_next'] !== []) {
            $status = array_shift($this->s['fail_next']);

            return Http::response($status === 429 ? ['count' => 101, 'limit' => 100, 'retryInSeconds' => 600] : ['message' => 'error'], $status);
        }

        if ($path === '/activitylist-service/activities/search/activities') {
            $rows = array_values(array_filter($this->s['activities'], function (array $a) use ($query) {
                $date = substr($a['startTimeLocal'], 0, 10);

                return (! isset($query['startDate']) || $date >= $query['startDate']) && (! isset($query['endDate']) || $date <= $query['endDate']);
            }));
            usort($rows, fn ($a, $b) => strcmp($b['startTimeGMT'], $a['startTimeGMT']));

            return Http::response(array_slice($rows, (int) ($query['start'] ?? 0), (int) ($query['limit'] ?? 99)));
        }
        if (preg_match('#^/activity-service/activity/(\d+)$#', $path, $m)) {
            return isset($this->s['details'][(int) $m[1]]) ? Http::response($this->s['details'][(int) $m[1]]) : Http::response(['message' => 'Not Found'], 404);
        }
        if (preg_match('#^/download-service/files/activity/(\d+)$#', $path, $m)) {
            $zip = $this->s['files'][(int) $m[1]] ?? null;

            return $zip === null ? Http::response('', 404) : Http::response($zip, 200, ['Content-Type' => 'application/x-zip-compressed']);
        }

        return Http::response(['message' => 'Not Found'], 404);
    }
}
