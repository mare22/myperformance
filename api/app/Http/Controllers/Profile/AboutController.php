<?php

namespace App\Http\Controllers\Profile;

use App\Domain\Nutrition\Support\Input;
use App\Domain\Profile\About;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's "About me" text. Never takes a user id: the row is the caller's own.
 */
class AboutController extends Controller
{
    /** GET /api/v1/profile/about: {text, version, bytes, max_bytes} */
    public function show(Request $request): JsonResponse
    {
        return response()->json(About::show($this->user($request)));
    }

    /**
     * PUT /api/v1/profile/about {text, version}: the whole text, with the version GET sent.
     * 200 with the new state, 409 `stale` (with `current`) or 422.
     */
    public function update(Request $request): JsonResponse
    {
        $body = Input::body($request);
        if (! array_key_exists('text', $body)) {
            Input::fail('text', 'required');
        }
        // an empty text (it clears "About me") arrives as null: the request middleware trims strings
        // and turns empty ones into null
        $text = $body['text'] ?? '';
        if (! is_string($text)) {
            Input::fail('text', 'string');
        }
        if (! is_int($body['version'] ?? null) || $body['version'] < 0) {
            Input::fail('version', array_key_exists('version', $body) ? 'integer' : 'required');
        }

        return response()->json(About::put($this->user($request), $text, $body['version']));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
