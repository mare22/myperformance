<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\Agent\Hmac;
use App\Domain\Ai\Agent\RunCallbackKey;
use App\Domain\Ai\Runs\RunIntake;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * POST /internal/ai/runs/{run}/events: mp-agent's batches of a run's events.
 * Not a user route: no session, no cookie, no CSRF (routes/ai.php is loaded outside
 * the web and api groups). Three gates, each enough to refuse:
 *
 * 1. mp-nginx answers 404 to any peer outside the mp-agent network ($mp_mcp_peer), and a
 *    reverse proxy set up as docker/reverse-proxy/site.conf.example shows does too;
 * 2. here, the peer itself must be in ai.agent.callback_peers: MP_PEER_ADDR, the address that
 *    connected to mp-nginx ($realip_remote_addr, set for this location only), never REMOTE_ADDR,
 *    which nginx's realip module rewrites from X-Forwarded-For for what comes through the
 *    reverse proxy;
 * 3. the HMAC signature over method, path, timestamp, nonce and the body's hash, with a fresh
 *    timestamp and a nonce never seen before - made with this run's own key (RunCallbackKey,
 *    sent to mp-agent in the run's POST /runs), never the shared HMAC key.
 *
 * Every refusal of 2 and 3 is one plain 404 / 401 with the reason in the log only.
 */
class AgentEventsController extends Controller
{
    public const MAX_BODY = 4 * 1024 * 1024;

    public function store(Request $request, string $run): JsonResponse
    {
        // nginx sets MP_PEER_ADDR on this location (docker/nginx/default.conf); a header cannot
        $peer = (string) ($request->server('MP_PEER_ADDR') ?: $request->server('REMOTE_ADDR', ''));
        if (! IpUtils::checkIp($peer, (array) config('ai.agent.callback_peers', []))) {
            Log::warning('AI events refused: peer outside the agent network', ['peer' => $peer]);

            return response()->json(['error' => 'not_found'], 404);
        }
        $raw = (string) $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return response()->json(['error' => 'too_large'], 413);
        }
        $path = '/internal/ai/runs/'.$run.'/events';
        if (preg_match('/^[1-9][0-9]{0,18}$/', $run) !== 1) {
            return response()->json(['error' => 'not_found'], 404);
        }
        try {
            $why = $request->getPathInfo() !== $path ? 'path mismatch' : Hmac::verify('POST', $path, $raw,
                $request->header(Hmac::HEADER_TS), $request->header(Hmac::HEADER_NONCE), $request->header(Hmac::HEADER_SIG),
                [RunCallbackKey::for((int) $run)]);
        } catch (RuntimeException) {
            // no application key to derive the run's key from: nothing can be checked, so nothing
            // is accepted; the worker retries a 503 for a while and then stops the run
            Log::error('AI events refused: no key to check them with (APP_KEY)');

            return response()->json(['error' => 'not_configured'], 503);
        }
        if ($why !== null) {
            Log::warning('AI events refused: bad signature', ['run' => $run, 'reason' => $why, 'peer' => $peer]);

            return response()->json(['error' => 'unauthorized'], 401);
        }
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return response()->json(['error' => 'invalid_json'], 422);
        }
        [$status, $answer] = RunIntake::accept((int) $run, $body);

        return response()->json($answer, $status);
    }
}
