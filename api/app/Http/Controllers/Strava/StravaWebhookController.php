<?php

namespace App\Http\Controllers\Strava;

use App\Domain\Strava\Webhook;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Strava's webhook callback (public: Strava signs nothing and sends no session). The GET is the
 * subscription's validation; the POST an event, stored once and processed on the queue
 * (App\Domain\Strava\Webhook). Both answer at once: Strava wants a 200 within two seconds.
 */
class StravaWebhookController extends Controller
{
    /** GET /api/v1/strava/webhook?hub.mode=subscribe&hub.verify_token=...&hub.challenge=... */
    public function verify(Request $request): JsonResponse
    {
        $challenge = Webhook::verify($request);
        if ($challenge === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        return response()->json(['hub.challenge' => $challenge]);
    }

    /**
     * POST /api/v1/strava/webhook: 200 for a well-formed event (stored, a duplicate, another
     * subscription's, or dropped past the athlete's backlog); 404 while not configured or before
     * STRAVA_WEBHOOK_SUBSCRIPTION_ID is set.
     */
    public function receive(Request $request): JsonResponse
    {
        return match (Webhook::receive($request)) {
            'invalid' => response()->json(['code' => 'invalid'], 422),
            'not_configured', 'not_subscribed' => response()->json(['code' => 'not_configured'], 404),
            default => response()->json(['ok' => true]),
        };
    }
}
