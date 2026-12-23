<?php

/*
| The basemap under an activity's route: one PMTiles archive on this box (Protomaps basemap v4,
| © OpenStreetMap contributors, ODbL), never a third-party tile server, because a tile request
| is a coordinate and most routes start at home.
|
| `./mp basemap --bbox ...` cuts the area out of a Protomaps build into
| {basemap_root}/basemap.pmtiles; without one the app draws routes on a plain ground. The SPA
| reads it with HTTP Range requests (pmtiles + MapLibre) from GET /api/v1/tiles/basemap.pmtiles,
| for signed-in users only. Behind mp-nginx the controller answers with X-Accel-Redirect to an
| internal location (the FastCGI param MP_BASEMAP_ACCEL names it), so nginx serves the bytes
| and the range; without it (tests, `php artisan serve`) PHP serves the range itself.
*/

return [

    // Where the archives live (gitignored; mounted read-only into mp-nginx at /var/www/basemap).
    'basemap_root' => env('MP_BASEMAP_ROOT', storage_path('app/basemap')),

    // The archives the route serves, by name (the URL is /api/v1/tiles/{name}.pmtiles).
    'archives' => ['basemap'],

    // A tile archive is the same for every user and changes only when it is replaced (the ETag
    // then changes and pmtiles starts over), so the browser may keep ranges for a day - privately.
    'max_age' => (int) env('MP_BASEMAP_MAX_AGE', 86400),

];
