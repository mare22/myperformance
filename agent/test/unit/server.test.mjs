import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createAgent, inCidr } from '../../src/server.mjs';
import { signHeaders } from '../../src/hmac.mjs';

const KEY = 's'.repeat(40);
const cfg = {
  mode: 'test', hmacKeys: [KEY], replayWindowS: 60, controlPeers: ['10.0.252.0/24', '127.0.0.1/32'], callbackUrl: 'http://sink',
  mcpUrls: ['http://mp-nginx/mcp'], maxRuns: 3, maxRunsPerUser: 2, maxTimeoutS: 900, maxTurns: 40,
  maxBodyBytes: 64 * 1024, batchMs: 20, callbackTimeoutMs: 1000, callbackRetryForMs: 1000,
};

// Runs that stay open until released; a sink that keeps the events.
class FakeRun {
  static all = [];
  constructor(run, c, emit) {
    this.run = run;
    this.emit = emit;
    this.cancelled = false;
    this.done = new Promise((r) => { this.release = r; });
    FakeRun.all.push(this);
  }
  async start() {
    await this.done;
    this.closedAt = Date.now();
    this.emit({ type: 'result', status: this.cancelled ? 'cancelled' : 'completed' });
  }
  cancel() {
    this.cancelled = true;
    this.release();
    return true;
  }
}
class FakeSink {
  static all = [];
  constructor(o) { this.o = o; this.events = []; FakeSink.all.push(this); }
  push(e) { this.events.push(e); }
  async close() { return { delivered: true }; }
}

const body = (over = {}) => ({
  run_id: 'r1', user_id: 1, kind: 'chat', model: 'sonnet', effort: 'medium',
  credential: { type: 'oauth', secret: 'smoke-fake-oauth-' + 'a'.repeat(32) },
  mcp: { url: 'http://mp-nginx/mcp', token: 'mpr_' + 'b'.repeat(43) },
  callback_key: 'c'.repeat(43),
  system_prompt: 's', prompt: 'p', max_turns: 5, timeout_s: 60, ...over,
});

async function withAgent(fn) {
  FakeRun.all = [];
  FakeSink.all = [];
  const agent = createAgent(cfg, { Run: FakeRun, CallbackSink: FakeSink });
  await new Promise((r) => agent.server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${agent.server.address().port}`;
  const post = async (b, { sign = true, headers = {} } = {}) => {
    const raw = typeof b === 'string' ? b : JSON.stringify(b);
    const h = sign ? signHeaders(KEY, 'POST', '/runs', raw) : {};
    const res = await fetch(`${base}/runs`, { method: 'POST', body: raw, headers: { 'content-type': 'application/json', ...h, ...headers } });
    return { status: res.status, body: await res.json() };
  };
  const del = async (id, key = KEY) => {
    const res = await fetch(`${base}/runs/${id}`, { method: 'DELETE', headers: signHeaders(key, 'DELETE', `/runs/${id}`, '') });
    return { status: res.status, body: await res.json() };
  };
  try {
    await fn({ base, post, del, agent });
  } finally {
    for (const r of FakeRun.all) r.release();
    await new Promise((r) => setTimeout(r, 20));
    agent.server.close();
  }
}

test('a signed run is accepted with its clamped limits; health answers', async () => {
  await withAgent(async ({ base, post }) => {
    const r = await post(body());
    assert.equal(r.status, 202);
    assert.deepEqual(r.body, { accepted: true, run_id: 'r1', timeout_s: 60, max_turns: 5 });
    assert.equal(FakeSink.all[0].o.path, '/internal/ai/runs/r1/events');
    assert.equal(FakeSink.all[0].o.url, 'http://sink/internal/ai/runs/r1/events');
    // the run's events are signed with the run's own key, never the shared one
    assert.equal(FakeSink.all[0].o.key, 'c'.repeat(43));
    assert.notEqual(FakeSink.all[0].o.key, KEY);
    const h = await (await fetch(`${base}/healthz`)).json();
    assert.equal(h.running, 1);
  });
});

test('unsigned, forged and replayed requests are 401 and start nothing', async () => {
  await withAgent(async ({ post }) => {
    assert.equal((await post(body(), { sign: false })).status, 401);
    const raw = JSON.stringify(body());
    const h = signHeaders(KEY, 'POST', '/runs', raw);
    assert.equal((await post(raw, { sign: false, headers: { ...h, 'X-MP-Signature': `v1=${'f'.repeat(64)}` } })).status, 401);
    assert.equal((await post(raw, { sign: false, headers: h })).status, 202);
    assert.equal((await post(raw, { sign: false, headers: h })).status, 401, 'same nonce again');
    assert.equal(FakeRun.all.length, 1);
  });
});

test('bad bodies are 400 naming the field, never echoing a value', async () => {
  await withAgent(async ({ post }) => {
    const r = await post(body({ credential: { type: 'oauth', secret: 'bad secret with spaces 123' } }));
    assert.equal(r.status, 400);
    assert.equal(r.body.field, 'credential.secret');
    assert.ok(!JSON.stringify(r.body).includes('bad secret'));
    assert.equal((await post('{not json')).status, 400);
  });
});

test('caps: two runs per user, three in all, one run per id', async () => {
  await withAgent(async ({ post }) => {
    assert.equal((await post(body({ run_id: 'a', user_id: 1 }))).status, 202);
    assert.equal((await post(body({ run_id: 'a', user_id: 1 }))).status, 409);
    assert.equal((await post(body({ run_id: 'b', user_id: 1 }))).status, 202);
    const third = await post(body({ run_id: 'c', user_id: 1 }));
    assert.equal(third.status, 429);
    assert.equal(third.body.scope, 'user');
    assert.equal((await post(body({ run_id: 'd', user_id: 2 }))).status, 202);
    const full = await post(body({ run_id: 'e', user_id: 3 }));
    assert.equal(full.status, 429);
    assert.equal(full.body.scope, 'global');
  });
});

test('without user_id the cap follows the credential', async () => {
  await withAgent(async ({ post }) => {
    const b = (id) => { const x = body({ run_id: id }); delete x.user_id; return x; };
    assert.equal((await post(b('a'))).status, 202);
    assert.equal((await post(b('b'))).status, 202);
    assert.equal((await post(b('c'))).status, 429);
  });
});

test('cancel: signed DELETE stops the run; unknown ids are 404; a wrong key is 401', async () => {
  await withAgent(async ({ post, del }) => {
    await post(body({ run_id: 'x' }));
    assert.equal((await del('x', 'w'.repeat(40))).status, 401);
    const r = await del('x');
    assert.equal(r.status, 202);
    assert.equal(r.body.cancelled, true);
    await new Promise((res) => setTimeout(res, 30));
    assert.equal(FakeSink.all[0].events.at(-1).status, 'cancelled');
    assert.equal((await del('nope')).status, 404);
  });
});

test('query strings and other paths are refused', async () => {
  await withAgent(async ({ base }) => {
    assert.equal((await fetch(`${base}/runs?x=1`, { method: 'POST', body: '{}' })).status, 400);
    assert.equal((await fetch(`${base}/other`)).status, 404);
  });
});

test('CIDR matching for the control network', () => {
  assert.ok(inCidr('10.0.252.0/24', '10.0.252.17'));
  assert.ok(!inCidr('10.0.252.0/24', '10.0.250.17'));
  assert.ok(!inCidr('10.0.252.0/24', 'fe80::1'));
  assert.ok(inCidr('0.0.0.0/0', '1.2.3.4'));
});

test('loopback may read /healthz but never start or cancel a run', async () => {
  const strict = createAgent({ ...cfg, controlPeers: ['10.0.252.0/24'] }, { Run: FakeRun, CallbackSink: FakeSink });
  await new Promise((r) => strict.server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${strict.server.address().port}`;
  try {
    assert.equal((await fetch(`${base}/healthz`)).status, 200);
    const raw = JSON.stringify(body());
    const res = await fetch(`${base}/runs`, { method: 'POST', body: raw, headers: { 'content-type': 'application/json', ...signHeaders(KEY, 'POST', '/runs', raw) } });
    assert.equal(res.status, 403);
  } finally {
    strict.server.close();
  }
});
