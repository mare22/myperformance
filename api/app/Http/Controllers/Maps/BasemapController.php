<?php

namespace App\Http\Controllers\Maps;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /api/v1/tiles/{archive}.pmtiles - the basemap archive, for signed-in users only (a tile
 * request is a coordinate, and routes start at home: config/maps.php). The browser reads it with
 * Range requests (pmtiles), so the answer is a 206 with the asked bytes.
 *
 * Behind mp-nginx this route is only the auth check: nginx asks it first (auth_request, with the
 * FastCGI param MP_BASEMAP_AUTH, which a client cannot set: request headers reach PHP as HTTP_*),
 * keeps a yes for a minute per session cookie, and serves the bytes and the range from disk
 * itself (docker/nginx/templates/default.conf.template), so a map pan of twenty ranges costs one PHP request. The
 * auth middleware has already answered 401/403 by the time this runs; here a yes is a 204.
 * Without nginx (tests, a dev server) PHP serves the range itself.
 */
class BasemapController extends Controller
{
    public function __invoke(Request $request, string $archive): Response|BinaryFileResponse|JsonResponse
    {
        if ($request->server('MP_BASEMAP_AUTH') === '1') {
            // nginx's auth subrequest: who asks is all it needs (the file is nginx's to find)
            return response()->noContent();
        }

        $path = self::path($archive);
        if ($path === null) {
            return response()->json(['message' => 'No such map archive.', 'code' => 'basemap_missing'], 404);
        }

        $response = new BinaryFileResponse($path, 200, [
            'Cache-Control' => 'private, max-age='.max(0, (int) config('maps.max_age')),
            'Content-Type' => 'application/octet-stream',
        ], false, null, false, true);
        // nginx's own ETag for a static file ("<mtime hex>-<size hex>"): the same validator whichever
        // of the two serves it, and no hash of a 150 MB file on every request.
        $response->setEtag(sprintf('%x-%x', (int) filemtime($path), (int) filesize($path)));

        return $response;
    }

    /** The archive's absolute path, or null when the name is not served or the file is absent. */
    public static function path(string $archive): ?string
    {
        if (! in_array($archive, (array) config('maps.archives', []), true)) {
            return null;
        }
        $path = rtrim((string) config('maps.basemap_root'), '/').'/'.$archive.'.pmtiles';

        return is_file($path) && is_readable($path) ? $path : null;
    }
}
