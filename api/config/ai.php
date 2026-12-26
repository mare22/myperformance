<?php

/*
| The AI: the MCP server its runs use, the worker (mp-agent) that runs them, and the
| browser's API. Nothing here is a secret: the HMAC keys live in secrets/ (compose secrets
| mp_agent_hmac, mp_agent_smoke_hmac), a run's callback key is derived from APP_KEY
| (RunCallbackKey), a user's credential sits in ai_settings.secret (encrypted).
*/

return [

    // The MCP server's budgets (App\Http\Middleware\AuthenticateMcpRun, App\Domain\Ai\Tools\McpTool).
    'mcp' => [
        'requests_per_minute' => (int) env('MP_AI_MCP_REQUESTS_PER_MINUTE', 120),
        'calls_per_minute' => (int) env('MP_AI_MCP_CALLS_PER_MINUTE', 40),
        'calls_per_run' => (int) env('MP_AI_MCP_CALLS_PER_RUN', 150),
        'max_result_bytes' => (int) env('MP_AI_MCP_MAX_RESULT_BYTES', 64_000),
        // pictures a tool hands the model as MCP image content (meal_to_cost: the meal's photos),
        // apart from the JSON cap above: one image at most (the Messages API takes 5 MB base64
        // per image) and all of one answer together
        'max_image_bytes' => (int) env('MP_AI_MCP_MAX_IMAGE_BYTES', 3_500_000),
        'max_images_bytes' => (int) env('MP_AI_MCP_MAX_IMAGES_BYTES', 8_000_000),
        // what a run's agent is told to call: mp-nginx on the mp-agent network (MP_AGENT_MCP_URLS)
        'url' => env('MP_AI_MCP_URL', 'http://mp-nginx/mcp'),
    ],

    // mp-agent, the worker that runs one confined Claude Code process per run (agent/).
    'agent' => [
        // reached from mp-queue only (network mp-agent-ctl): every call to it is a queued job
        'url' => env('MP_AI_AGENT_URL', 'http://mp-agent:8790'),
        // a throwaway account's runs (e2e-...@example.com: ./mp shots, the smoke tests) go here
        // and never to `url`: the worker in test mode `./mp ai-smoke up` starts, whose model API
        // is the scripted mock (App\Domain\Ai\Agent\AgentClient::urlFor). Not up: such a run
        // fails as agent_unreachable - it never reaches Anthropic.
        'e2e_url' => env('MP_AI_E2E_AGENT_URL', 'http://mp-agent-smoke:8790'),
        // one key per line, the first signs, any verifies: Laravel's requests
        // to mp-agent. A run's events come signed with that run's own key (RunCallbackKey).
        'hmac_file' => env('MP_AI_HMAC_FILE', '/run/secrets/mp_agent_hmac'),
        // ... and to the smoke worker (e2e_url), which has a key of its own (./mp ai-smoke makes it)
        'e2e_hmac_file' => env('MP_AI_E2E_HMAC_FILE', '/run/secrets/mp_agent_smoke_hmac'),
        // tests set the keys here instead of a file
        'hmac_keys' => null,
        // a signed request older or newer than this many seconds is refused
        'replay_window_s' => 60,
        // who may POST /internal/ai/...: the mp-agent network (pinned in compose.yaml); mp-nginx
        // gates the path on the same subnet first ($mp_mcp_peer)
        'callback_peers' => array_values(array_filter(array_map('trim', explode(',', (string) env('MP_AI_CALLBACK_PEERS', '10.0.250.0/24'))))),
        'connect_timeout_s' => 3,
        'timeout_s' => 10,
    ],

    // Per kind of run: turns and seconds (mp-agent clamps them to its own limits too).
    'runs' => [
        // a whole training plan is one long tool call: minutes of writing with a larger model
        'chat' => ['max_turns' => 30, 'timeout_s' => 600],
        'meal_parse' => ['max_turns' => 15, 'timeout_s' => 180],
        'strength_parse' => ['max_turns' => 15, 'timeout_s' => 180],
        'test' => ['max_turns' => 2, 'timeout_s' => 60],
        // a run that has not finished this long after its timeout is failed by mp:ai-sweep
        'grace_s' => 90,
        // a queued run nobody started within this long is failed (the worker was unreachable)
        'queued_max_s' => 900,
        // a run whose cancel was asked for and that has not ended after this long is closed here
        'cancel_grace_s' => 30,
    ],

    // An API key with a monthly budget: each run that starts reserves at most this many dollars of
    // what is left (minus what the user's other running runs reserved) and is capped at it
    // (--max-budget-usd), so two runs at once cannot spend the remainder twice. A run that ends
    // without a result (lost, swept) counts its reservation as its cost (Access, RunFinisher).
    'budget' => [
        'max_run_usd' => (float) env('MP_AI_MAX_RUN_USD', 5.0),
    ],

    // Dollars per million tokens, used only to price a model call cut off mid-answer (a Stop, a
    // timeout): the CLI prices the calls that finished, never the one it was in. Anthropic's list
    // prices (cache write = 5-minute writes); a model missing here leaves that cost unknown.
    'prices' => [
        'claude-opus-5-5' => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0],
        'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write' => 2.5],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write' => 0.125],
    ],

    // Per user, counted when a run is asked for (a refusal is a 429 with Retry-After).
    'limits' => [
        'chat_runs_per_hour' => (int) env('MP_AI_CHAT_RUNS_PER_HOUR', 30),
        // MP_AI_OBRADI_RUNS_PER_HOUR is this key's old name: an install's api/.env may still set it
        'processing_runs_per_hour' => (int) env('MP_AI_PROCESSING_RUNS_PER_HOUR', env('MP_AI_OBRADI_RUNS_PER_HOUR', 120)),
        'test_runs_per_hour' => 6,
        // processing: at most this many items waiting at once (one runs at a time per user)
        'processing_queue' => 40,
    ],

    // The prompt a chat run is given: the last turns verbatim and a short summary of the rest.
    'chat' => [
        'recent_messages' => 12,
        'message_chars' => 8000,
        'summary_chars' => 6000,
        'max_text_chars' => 8000,
    ],

    // A run's events in Redis (one stream per run) and the browser's SSE.
    'events' => [
        // tests set their own prefix; the environment keeps them apart from the live keys anyway
        'prefix' => 'ai:'.env('APP_ENV', 'production').':run:',
        'ttl_s' => 7200,
        'ttl_done_s' => 1800,
        'max_len' => 20000,
    ],

    'sse' => [
        // a stream is closed after this long; the client reconnects with Last-Event-ID
        'lifetime_s' => 55,
        'block_ms' => 5000,
        // also how a browser that left is noticed (the write fails and its place is given back)
        'heartbeat_s' => 5,
        // php-fpm has 12 workers (docker/php/fpm.conf): at most this many stream requests are
        // open at once, counted per request (RunStream) - a tab's id never adds one
        'per_user' => 2,
        'global' => 4,
        // a tab following a run again waits this long at most for its old stream's place
        'handover_ms' => 1500,
        // the open streams' sorted sets and the tabs' keys (tests set their own)
        'prefix' => 'ai:'.env('APP_ENV', 'production').':sse:',
    ],
];
