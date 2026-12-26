<?php

use App\Domain\Ai\Agent\Hmac;
use App\Domain\Ai\Agent\RunCallbackKey;
use App\Domain\Ai\Runs\RunControl;
use App\Domain\Ai\Runs\RunEvents;
use App\Domain\Ai\Runs\RunStarter;
use App\Domain\Ai\Runs\RunStream;
use App\Domain\Ai\RunTokens;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\ChatMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Ai\AiFixture as F;

/*
| A run's life on the Laravel side: handed to mp-agent once, its events accepted only when
| signed and from the agent network, idempotent by seq, refused once the run ended; cancelled,
| or ended by the sweep when the worker lost it; followed by the browser over SSE with resume.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    F::boot();
    $this->user = F::user();
    F::enable($this->user);
    $this->actingAs($this->user);
});
afterEach(function () {
    RunStream::$aborted = null;
    RunStream::$pause = null;
    F::cleanup();
});

function chatRun(): int
{
    return (int) test()->postJson('/api/v1/ai/threads', ['message' => 'kako mi ide nedelja?'])->assertStatus(202)->json('run.id');
}

/** A second run (another thread) of the same user. */
function chatRun2(): int
{
    return (int) test()->postJson('/api/v1/ai/threads', ['message' => 'a sledeća?'])->assertStatus(202)->json('run.id');
}

it('accepts events only when signed with the run\'s own key, fresh, never replayed, and from the agent network', function () {
    $run = chatRun();
    $other = chatRun2();
    $text = [['type' => 'text_delta', 'text' => 'a', 'message_id' => 'm']];
    $key = RunCallbackKey::for($run);

    // the key went to the worker with the run, and only there
    expect(F::starts()[0]['callback_key'])->toBe($key)
        ->and(strlen($key))->toBe(43)
        ->and($key)->not->toBe(RunCallbackKey::for($other));
    F::events($run, 1, $text, key: str_repeat('x', 40))->assertStatus(401);
    // the shared HMAC key (it signs Laravel's requests to the worker) cannot post a single event
    F::events($run, 1, $text, key: F::HMAC_KEY)->assertStatus(401);
    // nor another run's key, for this run
    F::events($run, 1, $text, key: RunCallbackKey::for($other))->assertStatus(401);
    F::events($run, 1, $text, server: ['REMOTE_ADDR' => '10.0.4.9'])->assertNotFound();
    // the peer nginx saw connect, never an address rewritten from X-Forwarded-For
    F::events($run, 1, $text, server: ['REMOTE_ADDR' => '127.0.0.1', 'MP_PEER_ADDR' => '10.0.4.4'])->assertNotFound();
    F::events($run, 1, $text, server: ['REMOTE_ADDR' => '10.0.4.9', 'MP_PEER_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'])->assertStatus(200);
    RunEvents::forget($run);
    AiJob::query()->whereKey($run)->update(['events_seq' => 0]);
    // a body changed after signing
    $path = "/internal/ai/runs/{$run}/events";
    $body = json_encode(['run_id' => (string) $run, 'seq' => 1, 'events' => $text]);
    $ts = (string) time();
    $sig = hash_hmac('sha256', implode("\n", ['v1', 'POST', $path, $ts, 'nonce-abcdefghijklmnop', hash('sha256', $body)]), $key);
    $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MP_TIMESTAMP' => $ts,
        'HTTP_X_MP_NONCE' => 'nonce-abcdefghijklmnop', 'HTTP_X_MP_SIGNATURE' => 'v1='.$sig], str_replace('"a"', '"b"', $body))->assertStatus(401);
    // the same request twice: the nonce is spent
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MP_TIMESTAMP' => $ts, 'HTTP_X_MP_NONCE' => 'nonce-qrstuvwxyz012345',
        'HTTP_X_MP_SIGNATURE' => 'v1='.hash_hmac('sha256', implode("\n", ['v1', 'POST', $path, $ts, 'nonce-qrstuvwxyz012345', hash('sha256', $body)]), $key)];
    $this->call('POST', $path, [], [], [], $headers, $body)->assertOk();
    $this->call('POST', $path, [], [], [], $headers, $body)->assertStatus(401);
    // a stale timestamp
    $old = (string) (time() - 300);
    $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MP_TIMESTAMP' => $old, 'HTTP_X_MP_NONCE' => 'nonce-old-0123456789ab',
        'HTTP_X_MP_SIGNATURE' => 'v1='.hash_hmac('sha256', implode("\n", ['v1', 'POST', $path, $old, 'nonce-old-0123456789ab', hash('sha256', $body)]), $key)], $body)->assertStatus(401);
    // no session or cookie gets a user anywhere near it, and an unknown run is a 404
    F::events(999999, 1, $text)->assertNotFound();
    F::events($run, 1, $text, ['run_id' => '12345'])->assertStatus(422);

    expect(count(RunEvents::all($run)))->toBe(1);
});

it('stores a redelivered batch once, and refuses batches once the run has ended', function () {
    $run = chatRun();
    $batch = [['type' => 'text_delta', 'text' => 'Zdravo ', 'message_id' => 'm'], ['type' => 'text_delta', 'text' => 'svete', 'message_id' => 'm']];

    F::events($run, 1, $batch)->assertOk()->assertJson(['stored' => 2, 'duplicate' => false]);
    F::events($run, 1, $batch)->assertOk()->assertJson(['duplicate' => true]);
    F::events($run, 2, [F::result()])->assertOk()->assertJson(['ended' => true]);
    F::events($run, 2, [F::result()])->assertOk()->assertJson(['duplicate' => true]);
    F::events($run, 3, [['type' => 'text_delta', 'text' => 'late', 'message_id' => 'm']])->assertStatus(410);

    $events = RunEvents::all($run);
    expect(array_column($events, 'type'))->toBe(['text_delta', 'text_delta', 'done'])
        ->and(ChatMessage::forUser($this->user)->where('ai_job_id', $run)->value('content'))->toEqual([['type' => 'text', 'text' => 'Zdravo svete']]);
    // the result and usage never reach the browser's stream; done carries the stored message
    expect($events[2]['message']['text'])->toBe('Zdravo svete')->and($events[2]['run']['status'])->toBe('succeeded');
});

it('follows a run over SSE, resumes after Last-Event-ID, and ends with done', function () {
    $run = chatRun();
    F::answer($run);

    $all = F::sse($this->get("/api/v1/ai/runs/{$run}/stream")->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8')->assertHeader('X-Accel-Buffering', 'no')->streamedContent());
    expect(array_column($all, 'event'))->toBe(['text_delta', 'tool_start', 'tool_end', 'text_delta', 'done'])
        ->and(array_column($all, 'id'))->toBe(['1-0', '1-1', '2-0', '2-1', '2-'.RunEvents::DONE_INDEX])
        ->and($all[4]['data']['message']['text'])->toContain('Nedelja je dobro složena.');

    $rest = F::sse($this->withHeaders(['Last-Event-ID' => '2-0'])->get("/api/v1/ai/runs/{$run}/stream")->assertOk()->streamedContent());
    expect(array_column($rest, 'id'))->toBe(['2-1', '2-'.RunEvents::DONE_INDEX]);
    $this->flushHeaders();
    $query = F::sse($this->get("/api/v1/ai/runs/{$run}/stream?last_event_id=1-1")->assertOk()->streamedContent());
    expect(array_column($query, 'id'))->toBe(['2-0', '2-1', '2-'.RunEvents::DONE_INDEX]);
    // garbage instead of an id is "from the start"
    expect(F::sse($this->withHeaders(['Last-Event-ID' => 'x;DROP'])->get("/api/v1/ai/runs/{$run}/stream")->streamedContent()))->toHaveCount(5);
});

it('closes a live stream after its lifetime with reconnect, and says done from the database when the stream is gone', function () {
    config(['ai.sse.lifetime_s' => 1]);
    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Radim…', 'message_id' => 'm']])->assertOk();

    $live = F::sse($this->get("/api/v1/ai/runs/{$run}/stream")->streamedContent());
    expect(array_column($live, 'event'))->toBe(['text_delta', 'reconnect']);

    F::events($run, 2, [F::result(['text' => 'Radim…'])])->assertOk();
    RunEvents::forget($run);
    $after = F::sse($this->withHeaders(['Last-Event-ID' => '1-0'])->get("/api/v1/ai/runs/{$run}/stream")->streamedContent());
    expect(array_column($after, 'event'))->toBe(['done'])->and($after[0]['data']['run']['status'])->toBe('succeeded');
});

it('gives a stream\'s place back the moment its browser goes away', function () {
    config(['ai.sse.lifetime_s' => 30, 'ai.sse.heartbeat_s' => 1]);
    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Radim…', 'message_id' => 'm']])->assertOk();
    $started = microtime(true);
    RunStream::$aborted = fn () => true; // the browser left (a reload, another thread, a network change)
    try {
        foreach ([1, 2, 3] as $i) {
            // each ends at its first write instead of following the run for 30 s
            $body = $this->get("/api/v1/ai/runs/{$run}/stream")->assertOk()->streamedContent();
            expect(F::sse($body))->toBe([]);
        }
    } finally {
        RunStream::$aborted = null;
    }
    expect(microtime(true) - $started)->toBeLessThan(5.0);
    // nothing is counted open any more: the next follower is served, not 429
    expect(RunStream::open($this->user->id))->toBe(0)->and(RunStream::open())->toBe(0);
    config(['ai.sse.lifetime_s' => 1]);
    expect(array_column(F::sse($this->get("/api/v1/ai/runs/{$run}/stream")->assertOk()->streamedContent()), 'event'))->toBe(['text_delta', 'reconnect'])
        ->and(RunStream::open($this->user->id))->toBe(0);
});

it('lets a tab that follows a run again have its old stream\'s place as soon as that one leaves, and no other tab', function () {
    config(['ai.sse.per_user' => 1, 'ai.sse.lifetime_s' => 1, 'ai.sse.handover_ms' => 3000]);
    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Radim…', 'message_id' => 'm']])->assertOk();
    $url = "/api/v1/ai/runs/{$run}/stream";
    // the tab's earlier stream still holds the user's one place (its browser reloaded a moment
    // ago); it is never read here, so it stays open like a worker that has not looked yet
    $old = $this->withHeaders(['X-MP-Stream-Tab' => 'tabAAAAAAAA'])->get($url)->assertOk();
    expect(RunStream::open($this->user->id))->toBe(1);

    // another tab is refused at once and ends nothing
    $t = microtime(true);
    $this->withHeaders(['X-MP-Stream-Tab' => 'tabBBBBBBBB'])->get($url)->assertStatus(429)->assertJsonPath('code', 'too_many_streams');
    expect(microtime(true) - $t)->toBeLessThan(0.5);

    // the same tab waits for that place: the old stream sees a newer request of its tab at its
    // next look, ends quietly and leaves, and only then is the new one counted and served
    $oldBody = null;
    $pauses = 0;
    RunStream::$pause = function () use ($old, &$oldBody, &$pauses): void {
        $pauses++;
        expect(RunStream::open($this->user->id))->toBe(1); // never two at once
        $oldBody ??= $old->streamedContent();
    };
    try {
        $new = $this->withHeaders(['X-MP-Stream-Tab' => 'tabAAAAAAAA'])->get($url)->assertOk();
    } finally {
        RunStream::$pause = null;
    }
    expect(F::sse((string) $oldBody))->toBe([])
        ->and($pauses)->toBe(1)
        ->and(RunStream::open($this->user->id))->toBe(1);
    expect(array_column(F::sse($new->streamedContent()), 'event'))->toBe(['text_delta', 'reconnect'])
        ->and(RunStream::open($this->user->id))->toBe(0)
        ->and(RunStream::open())->toBe(0);
});

it('never counts more open streams than the caps, however often one tab asks again', function () {
    // eight quick requests with the same tab id, none of them ever read (so none notices it was
    // replaced): two are open and the rest are refused
    config(['ai.sse.handover_ms' => 150]);
    expect(RunStream::$aborted)->toBeNull();
    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Radim…', 'message_id' => 'm']])->assertOk();
    $codes = [];
    $kept = [];
    foreach (range(1, 8) as $i) {
        $response = $this->withHeaders(['X-MP-Stream-Tab' => 'tabAAAAAAAA'])->get("/api/v1/ai/runs/{$run}/stream");
        $codes[] = $response->getStatusCode();
        $kept[] = $response;
        expect(RunStream::open($this->user->id))->toBeLessThanOrEqual(2)->and(RunStream::open())->toBeLessThanOrEqual(4);
    }
    expect($codes)->toBe([200, 200, 429, 429, 429, 429, 429, 429])
        ->and($kept[7]->json('code'))->toBe('too_many_streams')
        ->and(RunStream::open($this->user->id))->toBe(2);

    // the global cap holds the same way for another user's tab
    config(['ai.sse.global' => 3]);
    $other = F::user();
    F::enable($other);
    $this->actingAs($other);
    $theirs = chatRun();
    $this->withHeaders(['X-MP-Stream-Tab' => 'tabBBBBBBBB'])->get("/api/v1/ai/runs/{$theirs}/stream")->assertOk();
    foreach ([1, 2, 3] as $i) {
        $this->withHeaders(['X-MP-Stream-Tab' => 'tabBBBBBBBB'])->get("/api/v1/ai/runs/{$theirs}/stream")
            ->assertStatus(429)->assertJsonPath('code', 'streams_busy')->assertHeader('Retry-After', '5');
        expect(RunStream::open())->toBe(3);
    }
    expect(RunStream::open($other->id))->toBe(1)->and(RunStream::open($this->user->id))->toBe(2);
});

it('ends a stream within half a second once a newer request of its tab follows the run', function () {
    config(['ai.sse.lifetime_s' => 30, 'ai.sse.block_ms' => 5000, 'ai.sse.heartbeat_s' => 15]);
    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Radim…', 'message_id' => 'm']])->assertOk();
    $headers = ['X-MP-Stream-Tab' => 'tabAAAAAAAA', 'Last-Event-ID' => '1-0'];
    // following live with nothing new: it would wait 5 s at a time, but with a tab it looks every 0.5 s
    $old = $this->withHeaders($headers)->get("/api/v1/ai/runs/{$run}/stream")->assertOk();
    $this->withHeaders($headers)->get("/api/v1/ai/runs/{$run}/stream")->assertOk(); // the tab again (a place was free)
    expect(RunStream::open($this->user->id))->toBe(2);
    $t = microtime(true);
    expect(F::sse($old->streamedContent()))->toBe([])
        ->and(microtime(true) - $t)->toBeLessThan(RunStream::SUPERSEDE_CHECK_MS / 1000 + 0.6)
        ->and(RunStream::open($this->user->id))->toBe(1);
});

it('lets one user hold at most two streams at once', function () {
    config(['ai.sse.per_user' => 1, 'ai.sse.lifetime_s' => 1]);
    $run = chatRun();
    $held = $this->get("/api/v1/ai/runs/{$run}/stream")->assertOk(); // open until it is read

    $this->get("/api/v1/ai/runs/{$run}/stream")->assertStatus(429)->assertJsonPath('code', 'too_many_streams')->assertHeader('Retry-After', '5');
    $held->streamedContent(); // it ends (its lifetime) and leaves
    $this->get("/api/v1/ai/runs/{$run}/stream")->assertOk();
    expect(config('ai.sse.per_user'))->toBe(1);
    // the default: two per user, four in all (php-fpm has twelve workers)
    expect((require base_path('config/ai.php'))['sse'])->toMatchArray(['per_user' => 2, 'global' => 4]);
});

it('cancels a queued run at once, and asks the worker to stop a running one', function () {
    F::agent(429, ['error' => 'busy', 'scope' => 'global']);
    $queued = chatRun();
    expect(AiJob::forUser($this->user)->find($queued)->status->value)->toBe('queued');
    $this->deleteJson("/api/v1/ai/runs/{$queued}")->assertStatus(202)->assertJsonPath('run.status', 'cancelled');
    expect(F::cancels())->toBe([]);

    F::agent();
    $thread = $this->postJson('/api/v1/ai/threads', ['message' => 'drugo'])->json();
    $run = (int) $thread['run']['id'];
    $token = collect(F::starts())->last()['mcp']['token'];
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'Počinjem', 'message_id' => 'm']])->assertOk();

    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertStatus(202)->assertJsonPath('run.status', 'running')->assertJsonPath('run.cancel_requested', true);
    expect(F::cancels())->toBe(["/runs/{$run}"])
        ->and(RunTokens::resolve($token)[1])->toBe('revoked');

    F::events($run, 2, [F::result(['status' => 'cancelled', 'text' => 'Počinjem', 'total_cost_usd' => 0.002])])->assertOk();
    $job = AiJob::forUser($this->user)->find($run);
    expect($job->status->value)->toBe('cancelled')->and((float) $job->cost_usd)->toBe(0.002);
    $m = ChatMessage::forUser($this->user)->where('ai_job_id', $run)->first();
    expect($m->status->value)->toBe('cancelled')->and($m->content[0]['text'])->toBe('Počinjem');
});

it('puts a run back in the queue when the worker is busy, and fails it when the worker cannot be reached', function () {
    F::agent(429, ['error' => 'busy', 'scope' => 'user']);
    $run = chatRun();
    $job = AiJob::forUser($this->user)->find($run);
    expect($job->status->value)->toBe('queued')->and($job->started_at)->toBeNull()
        ->and(AiRunToken::forUser($this->user)->whereNull('revoked_at')->count())->toBe(0);

    F::$start = fn () => throw new ConnectionException('refused');
    (new StartAgentRunJob($run))->handle(app(RunStarter::class));
    $job->refresh();
    expect($job->status->value)->toBe('failed')->and($job->error_kind)->toBe('agent_unreachable')
        ->and(ChatMessage::forUser($this->user)->where('ai_job_id', $run)->value('status')->value)->toBe('error');
});

it('sends a throwaway account\'s runs to the test worker, never to the production one', function () {
    $e2e = 'http://mp-agent-e2e-test:8790';
    // the smoke worker has a key of its own: the test containers never hold the production key
    $smokeKey = str_repeat('smoke-key-', 5);
    $keyFile = tempnam(sys_get_temp_dir(), 'mp-smoke-key-');
    file_put_contents($keyFile, $smokeKey."\n");
    config(['ai.agent.e2e_url' => $e2e, 'ai.agent.e2e_hmac_file' => $keyFile]);
    Http::fake([$e2e.'/*' => Http::response(['accepted' => true], 202)]);
    $signedWith = fn (HttpRequest $r, string $key) => $r->header('X-MP-Signature')[0] === 'v1='.hash_hmac('sha256',
        Hmac::canonical($r->method(), (string) parse_url($r->url(), PHP_URL_PATH), $r->header('X-MP-Timestamp')[0], $r->header('X-MP-Nonce')[0], $r->body()), $key);
    $throwaway = F::user(['email' => 'e2e-shots-processing-1@example.com']);
    F::enable($throwaway);
    $this->actingAs($throwaway);

    $run = chatRun();
    F::events($run, 1, [['type' => 'text_delta', 'text' => 'a', 'message_id' => 'm']])->assertOk();
    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertStatus(202);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === $e2e.'/runs' && $signedWith($r, $smokeKey));
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === $e2e.'/runs/'.$run && $signedWith($r, $smokeKey));
    Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), $e2e) && $signedWith($r, F::HMAC_KEY));
    $toProduction = fn () => Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), F::AGENT.'/'))
        ->map(fn ($pair) => json_decode($pair[0]->body(), true))->values();
    expect($toProduction())->toHaveCount(0);

    // a real account's run still goes to the production worker, an address that merely looks alike too
    $this->actingAs($this->user);
    chatRun();
    $lookalike = F::user(['email' => 'e2e-x@example.com.evil.test']);
    F::enable($lookalike);
    $this->actingAs($lookalike);
    chatRun();
    expect($toProduction()->pluck('user_id')->all())->toBe([$this->user->id, $lookalike->id]);
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), F::AGENT.'/') && $signedWith($r, F::HMAC_KEY));
    @unlink($keyFile);
});

it('starts a run once, however often its queue job runs', function () {
    $run = chatRun();
    (new StartAgentRunJob($run))->handle(app(RunStarter::class));
    (new StartAgentRunJob($run))->handle(app(RunStarter::class));

    expect(F::starts())->toHaveCount(1)
        ->and(AiJob::forUser($this->user)->find($run)->attempts)->toBe(1);
});

it('ends what the worker lost: a run past its timeout, an unanswered cancel, a run never handed over', function () {
    $late = chatRun();
    AiJob::forUser($this->user)->whereKey($late)->update(['started_at' => now()->subMinutes(15)]);

    $sweep = RunControl::sweep();
    expect($sweep['timed_out'])->toBe(1)
        ->and(AiJob::forUser($this->user)->find($late))->status->value->toBe('failed')->error_kind->toBe('timeout')
        ->and(F::cancels())->toBe(["/runs/{$late}"]);

    $cancel = chatRun();
    AiJob::forUser($this->user)->whereKey($cancel)->update(['cancel_requested_at' => now()->subMinutes(2)]);
    $lost = $this->postJson('/api/v1/ai/settings/test')->json('run.id');
    AiJob::forUser($this->user)->whereKey($lost)->update(['dispatched_at' => null, 'started_at' => now()->subMinutes(3)]);
    $sweep = RunControl::sweep();

    expect($sweep)->toMatchArray(['cancelled' => 1, 'not_started' => 1])
        ->and(AiJob::forUser($this->user)->find($cancel)->status->value)->toBe('cancelled')
        ->and(AiJob::forUser($this->user)->find($lost)->error_kind)->toBe('not_started');
    $this->artisan('mp:ai-sweep')->assertSuccessful();
});

it('answers 404 to another user\'s run: its state, its stream and its cancel', function () {
    $run = chatRun();
    freshGuards();
    $other = F::user();
    F::enable($other);
    $this->actingAs($other);

    $this->getJson("/api/v1/ai/runs/{$run}")->assertNotFound();
    $this->get("/api/v1/ai/runs/{$run}/stream")->assertNotFound();
    $this->deleteJson("/api/v1/ai/runs/{$run}")->assertNotFound();
    expect(AiJob::forUser($this->user)->find($run)->status->value)->toBe('running')->and(F::cancels())->toBe([]);
});
