<?php

/*
| The app's own Strava integration.
|
| Credentials are never in api/.env: they live in secrets/strava.env (KEY=VALUE lines, mode 600),
| mounted read-only into the PHP containers at /run/secrets/mp_strava and read when needed
| (App\Domain\Strava\StravaConfig). Missing or empty = "not_configured", and the feature says so.
| `./mp strava` asks for the first two and writes them; the webhook's two are added by hand.
|
|   STRAVA_CLIENT_ID=...                 the Strava API application's client id
|   STRAVA_CLIENT_SECRET=...             its secret
|   STRAVA_VERIFY_TOKEN=...              any long random string; Strava echoes it on webhook setup
|   STRAVA_WEBHOOK_SUBSCRIPTION_ID=...   optional: events from another subscription are ignored
|
| Tests set the `credentials` array instead (it wins over the file); production leaves it null.
*/

return [

    'env_file' => env('MP_STRAVA_ENV_FILE', '/run/secrets/mp_strava'),

    // Tests only: ['client_id' => ..., 'client_secret' => ..., 'verify_token' => ..., 'subscription_id' => ...]
    'credentials' => null,

    'api_base' => 'https://www.strava.com/api/v3',
    'oauth_base' => 'https://www.strava.com/oauth',

    // read: the profile; activity:read_all: private activities too (a run marked "only me" is
    // still training). Nothing that writes to Strava, ever.
    'scopes' => ['read', 'activity:read_all'],

    // The SPA route Strava sends the browser back to (registered as the application's
    // "Authorization Callback Domain": the public host).
    'redirect_path' => '/settings/strava/callback',

    // A connect started more than this long ago is refused at the callback.
    'state_ttl_seconds' => 600,

    // Refresh this long before the access token expires (it lives six hours).
    'refresh_skew_seconds' => 300,

    // Requests stop this many short of either reported ceiling (a concurrent request or an
    // off-by-one in Strava's accounting must not get the application blocked).
    'short_safety' => 2,
    'daily_safety' => 5,

    // One run's share of the application's budget (every user shares it), and how much of the
    // backfill one run takes on, newest first; the scheduler continues it every 15 minutes.
    'max_requests_per_run' => 80,
    'details_per_run' => 25,
    'streams_per_run' => 25,

    // Summaries are listed again this far back from the newest known activity, so an edit or a
    // deletion in the recent past is seen.
    'relist_overlap_days' => 10,

    // A connected account with no pending backfill is polled at most this often (the webhook
    // brings new activities sooner); webhook events are kept this many days once processed.
    'poll_minutes' => 60,
    'event_retention_days' => 30,

    // Sports that never carry streams worth fetching.
    'no_stream_sports' => ['Workout'],

    // The stream set the derive needs: pace, GAP, zones, decoupling,
    // descent, the route.
    'stream_keys' => 'time,distance,heartrate,altitude,velocity_smooth,grade_smooth,cadence,watts,moving,temp,latlng',

    'timeout_seconds' => 30,

];
