<?php

use App\Http\Controllers\Ai\AgentEventsController;
use App\Http\Middleware\AuthenticateMcpRun;
use App\Mcp\CoachServer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;
use Laravel\Mcp\Server\Transport\HttpTransport;

/*
| The MCP server for the AI agent. laravel/mcp loads this file by
| itself, outside the web and api groups: no session, no cookie, no CSRF - a request is
| authenticated by the run's bearer token alone (AuthenticateMcpRun) and runs as that token's user.
| mp-nginx answers /mcp with 404 unless the peer is the mp-agent network ($mp_mcp_peer), and a
| reverse proxy in front should too; neither is the boundary, the token is.
|
| Registered by hand rather than with Mcp::web() so every route has a name (RequirePasswordChange and
| SecurityHardeningTest allow routes by name). GET (a server-to-client stream) and DELETE (a session)
| are 405: the server is stateless and answers every message in its own response.
*/

Route::middleware([ValidateOrigin::class, AuthenticateMcpRun::class])->group(function () {
    Route::post('/mcp', function (Request $request) {
        $transport = new HttpTransport($request);
        $server = app()->make(CoachServer::class, ['transport' => $transport]);
        $server->start();

        return $transport->run();
    })->middleware([ReorderJsonAccept::class, ValidateMcpHeaders::class])->name('mcp.messages');

    Route::get('/mcp', fn () => response('', 405)->header('Allow', 'POST'))->name('mcp.stream');
    Route::delete('/mcp', fn () => response('', 405)->header('Allow', 'POST'))->name('mcp.session');
});

/*
| mp-agent's events for a run: HMAC-signed, from the mp-agent network only
| (mp-nginx gates /internal/ai/ on its subnet; AgentEventsController checks the peer and the
| signature again). No session, cookie or CSRF, like /mcp. The user API is routes/ai-api.php.
*/
Route::post('/internal/ai/runs/{run}/events', [AgentEventsController::class, 'store'])
    ->where('run', '[0-9]{1,18}')->name('internal.ai.runs.events');
