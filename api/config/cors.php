<?php

/*
| The SPA is served from the same origin as the API (mp-nginx), and Vite's dev server proxies
| /api, so browsers never need CORS here. It is locked to the app's own origin anyway, with
| credentials, so no other site can read an answer made with the user's cookies.
*/

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(
        ',',
        (string) env('CORS_ALLOWED_ORIGINS', (string) env('APP_URL', ''))
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
