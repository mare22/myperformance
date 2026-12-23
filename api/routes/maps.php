<?php

use App\Http\Controllers\Maps\BasemapController;
use Illuminate\Support\Facades\Route;

/*
| The basemap (included from routes/api.php, under /api/v1): one PMTiles archive read with Range
| requests, signed-in users only (config/maps.php). The archive is the same for everyone; no
| user data in it. mp-nginx answers this path with X-Accel-Redirect after Laravel's auth check,
| and the reverse proxy gives it its own rate-limit zone (a map pan is 20+ ranges at once).
*/

Route::middleware('auth:sanctum')
    ->get('/tiles/{archive}.pmtiles', BasemapController::class)
    ->where('archive', '[a-z0-9][a-z0-9-]{0,62}')
    ->name('api.v1.tiles.show');
