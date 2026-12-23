<?php

/*
| Garmin as an activity source, through each user's own Personal API key.
| No server credentials: the key is the user's, stored encrypted on their source_connections row.
*/

return [
    // false: Garmin is not offered anywhere.
    'enabled' => (bool) env('MP_GARMIN_ENABLED', true),

    'api_base' => 'https://personal.connectapi.garmin.com',
    'token_path' => '/personalapitoken-service/personal-api/personal-api-key/token',
    // where a user creates the key the settings screen asks for
    'key_page' => 'https://connect.garmin.com/app/settings/personalApiToken',
    // the validities Garmin offers for a key, in days
    'key_valid_days' => [30, 90, 180, 365],
    'timeout_seconds' => 30,

    // Tokens: a JWT that lives 24 h. Reuse it until less than an hour is left (Garmin's own client
    // does the same), exchange the key at most once an hour per connection and a few times an hour
    // for the whole app; when Garmin says stop, pause the connection, longer each time.
    'token_refresh_window_seconds' => 3600,
    'token_min_interval_seconds' => 3600,
    'app_exchanges_per_hour' => 10,
    'pause_backoff_seconds' => [3600, 21600, 86400, 259200],

    // One sync run's share: Garmin publishes no rate limits, so stay small and come back often.
    'max_requests_per_run' => 40,
    'details_per_run' => 10,
    'files_per_run' => 10,
    'list_page_size' => 50,
    'relist_overlap_days' => 10,
    'poll_minutes' => 30,
];
