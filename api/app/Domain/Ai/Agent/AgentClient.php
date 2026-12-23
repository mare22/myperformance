<?php

declare(strict_types=1);

namespace App\Domain\Ai\Agent;

use App\Console\Commands\E2eUserCommand;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Laravel -> mp-agent: start a run, cancel one. Every request is
 * HMAC-signed over the exact bytes sent. Reachable from mp-queue only (the mp-agent-ctl network),
 * so only queued jobs call this.
 *
 * The start body carries the user's credential and the run's MCP token: it is built, signed and
 * sent here and never logged, kept or put in an exception message. A failure is reported as
 * {status, code} (status 0: the worker was not reached at all).
 *
 * Which worker: `ai.agent.url` (the production mp-agent) for every account, except a throwaway
 * (`e2e-...@example.com`, E2eUserCommand::THROWAWAY: the accounts of ./mp shots and the
 * smoke tests), whose runs always go to `ai.agent.e2e_url` - the worker in test mode that
 * `./mp ai-smoke up` starts, whose model API is the scripted mock. A throwaway's run therefore
 * never reaches Anthropic: with no test worker up it fails as agent_unreachable.
 */
class AgentClient
{
    /** The worker a run of this account goes to (see the class comment). */
    public static function urlFor(?string $email): string
    {
        return (string) config(self::throwaway($email) ? 'ai.agent.e2e_url' : 'ai.agent.url');
    }

    /**
     * The key file requests to that worker are signed with: the smoke worker has a key of its own
     * (compose secret mp_agent_smoke_hmac), so the test containers never hold the production
     * worker's key, and a request signed with theirs is refused by it.
     */
    public static function keyFileFor(?string $email): ?string
    {
        return self::throwaway($email) ? (string) config('ai.agent.e2e_hmac_file') : null;
    }

    private static function throwaway(?string $email): bool
    {
        return is_string($email) && preg_match(E2eUserCommand::THROWAWAY, $email) === 1;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: int, code: string|null, body: array<string, mixed>}
     */
    public function start(array $body, ?string $url = null, ?string $keyFile = null): array
    {
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->send('POST', '/runs', $json, $url, $keyFile);
    }

    /** @return array{status: int, code: string|null, body: array<string, mixed>} */
    public function cancel(int $runId, ?string $url = null, ?string $keyFile = null): array
    {
        return $this->send('DELETE', '/runs/'.$runId, '', $url, $keyFile);
    }

    /** @return array{status: int, code: string|null, body: array<string, mixed>} */
    private function send(string $method, string $path, string $json, ?string $url = null, ?string $keyFile = null): array
    {
        try {
            $headers = Hmac::sign($method, $path, $json, null, $keyFile) + ['Accept' => 'application/json'];
        } catch (\RuntimeException) {
            // no key for that worker (the smoke key is made by ./mp ai-smoke): it cannot be reached
            return ['status' => 0, 'code' => 'no_key', 'body' => []];
        }
        $request = Http::withHeaders($headers)
            ->connectTimeout((int) config('ai.agent.connect_timeout_s', 3))
            ->timeout((int) config('ai.agent.timeout_s', 10));
        if ($json !== '') {
            $request = $request->withBody($json, 'application/json');
        }
        try {
            $response = $request->send($method, rtrim($url ?? (string) config('ai.agent.url'), '/').$path);
        } catch (ConnectionException) {
            return ['status' => 0, 'code' => 'unreachable', 'body' => []];
        } finally {
            unset($json);
        }
        $data = $response->json();
        $data = is_array($data) ? $data : [];

        return [
            'status' => $response->status(),
            'code' => isset($data['error']) && is_string($data['error']) ? $data['error'] : null,
            'body' => array_intersect_key($data, array_flip(['accepted', 'run_id', 'timeout_s', 'max_turns', 'cancelled', 'error', 'scope', 'limit', 'field'])),
        ];
    }
}
