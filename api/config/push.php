<?php

/*
| Declarative Web Push, no service worker: the pushed JSON is the
| notification, rendered by the browser itself.
|
| The VAPID key pair is the app's identity to every push service. Its private key is a PEM in
| secrets/vapid-private.pem (made once by ./mp, mode 600, never printed), mounted read-only at
| /run/secrets/mp_vapid. A new key silently invalidates every subscription, so it is never
| regenerated casually.
*/

return [

    'vapid_key_file' => env('MP_VAPID_KEY_FILE', '/run/secrets/mp_vapid'),

    // Tests only: a PEM string that wins over the file.
    'vapid_private_pem' => null,

    // The JWT "sub": a mailto: or https: URL the push service can reach the operator at.
    'subject' => env('MP_VAPID_SUBJECT', env('APP_URL', 'http://localhost')),

    // Where taps land: absolute URLs on the public host.
    'public_url' => env('APP_URL', 'http://localhost'),

    // The server POSTs to whatever endpoint a browser hands over, so only the real push services
    // are accepted (no request to an internal address, ever). "*." matches any subdomain.
    'allowed_hosts' => [
        'web.push.apple.com', '*.push.apple.com',
        'fcm.googleapis.com', 'android.googleapis.com',
        'updates.push.services.mozilla.com', '*.push.services.mozilla.com',
        '*.notify.windows.com',
    ],

    // Apple refuses larger payloads; a title built from user text could grow.
    'max_payload_bytes' => 3800,

    // A morning reminder that arrives at noon is worse than none: it may be dropped.
    'morning_ttl_seconds' => 3 * 3600,

    // How late after the chosen minute the morning notification may still go out (a scheduler
    // or queue outage must not send it in the afternoon).
    'morning_window_minutes' => 120,

    'timeout_seconds' => 15,

    // Devices registered per user at most (each one is a request every morning).
    'max_devices' => 10,

];
