<?php

namespace App\Http\Controllers\Nutrition;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Photos\PhotoImages;
use App\Domain\Photos\PhotoWrites;
use App\Models\Photo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Photos of the food log: upload (multipart), the bytes to their
 * owner only, the kind (the dish or a label), delete. {photo} binds through the user scope: another
 * user's id is a 404. The bytes are never public: no storage link, no public URL, and each read
 * revalidates (private, max-age=0) so a browser shared by two accounts never shows one the
 * other's photo from its cache.
 */
class PhotoController extends NutritionController
{
    /** POST /api/v1/photos (multipart: file, kind) */
    public function store(Request $request): JsonResponse
    {
        $file = $request->file('file');

        return PhotoWrites::upload($this->ctx($request), $file instanceof UploadedFile ? $file : null, $request->only('kind'))->response();
    }

    /** GET /api/v1/photos/{photo}[?size=thumb] - the image itself */
    public function show(Request $request, Photo $photo): BinaryFileResponse
    {
        $edge = $request->query('size') === 'thumb' ? PhotoImages::THUMB : null;
        $file = PhotoImages::variant($photo, $edge);
        abort_unless(is_file($file['path']), 404);
        $ext = ['image/png' => 'png', 'image/webp' => 'webp'][$file['mime']] ?? 'jpg';
        $response = new BinaryFileResponse($file['path'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'inline; filename="photo-'.$photo->getKey().'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], false, null, false, false);
        $response->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
        $sha = (string) ($photo->sha256 ?: hash_file('sha256', $file['path']));
        $response->setEtag(substr($sha, 0, 32).($file['resized'] ? '-'.$edge : ''));
        $response->isNotModified($request);

        return $response;
    }

    /** PATCH /api/v1/photos/{photo} {kind} */
    public function update(Request $request, Photo $photo): JsonResponse
    {
        return PhotoWrites::update($this->ctx($request), $photo, Input::body($request))->response();
    }

    /** DELETE /api/v1/photos/{photo} */
    public function destroy(Request $request, Photo $photo): JsonResponse
    {
        return PhotoWrites::delete($this->ctx($request), $photo)->response();
    }
}
