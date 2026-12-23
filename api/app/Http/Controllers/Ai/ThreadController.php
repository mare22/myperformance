<?php

namespace App\Http\Controllers\Ai;

use App\Domain\Ai\Chat;
use App\Http\Controllers\Controller;
use App\Models\ChatThread;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The coach chat's conversations. {thread} is a server id; another
 * user's is a 404 (the user scope).
 */
class ThreadController extends Controller
{
    /** GET /api/v1/ai/threads?archived=1 */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['threads' => Chat::threads($request->boolean('archived'))]);
    }

    /** POST /api/v1/ai/threads - {title?, message?, client_id?}: 201, 202 when a message was sent, 200 a resent one */
    public function store(Request $request): JsonResponse
    {
        $answer = Chat::create($request->user(), $request->all());
        $status = ($answer['replayed'] ?? false) ? 200 : (isset($answer['run']) ? 202 : 201);

        return response()->json($answer, $status);
    }

    /** GET /api/v1/ai/threads/{thread}?before=&limit= */
    public function show(Request $request, string $thread): JsonResponse
    {
        return response()->json(Chat::show(self::find($thread), $request->query()));
    }

    /** PATCH /api/v1/ai/threads/{thread} - {title?, archived?} */
    public function update(Request $request, string $thread): JsonResponse
    {
        return response()->json(['thread' => Chat::threadView(Chat::update(self::find($thread), $request->all()))]);
    }

    /** POST /api/v1/ai/threads/{thread}/messages - {text | answers, client_id?}: 202 with the run to follow */
    public function send(Request $request, string $thread): JsonResponse
    {
        $answer = Chat::send($request->user(), self::find($thread), $request->all());

        return response()->json($answer, ($answer['replayed'] ?? false) ? 200 : 202);
    }

    /** POST /api/v1/ai/threads/{thread}/regenerate - 202: the last answer is replaced by a new run */
    public function regenerate(Request $request, string $thread): JsonResponse
    {
        return response()->json(Chat::regenerate($request->user(), self::find($thread)), 202);
    }

    private static function find(string $id): ChatThread
    {
        /** @var ChatThread */
        return ChatThread::query()->whereKey((int) $id)->firstOrFail();
    }
}
