import { test } from 'node:test';
import assert from 'node:assert/strict';
import { CallbackSink } from '../../src/callback.mjs';
import { verifyRequest, NonceCache } from '../../src/hmac.mjs';

const KEY = 'c'.repeat(40);

function fakeLaravel(answers = []) {
  const got = [];
  const nonces = new NonceCache(120_000);
  const fetchImpl = async (url, opts) => {
    const headers = Object.fromEntries(Object.entries(opts.headers).map(([k, v]) => [k.toLowerCase(), v]));
    const check = verifyRequest({ keys: [KEY], headers, method: 'POST', path: new URL(url).pathname, body: opts.body, windowS: 60, nonces });
    const status = answers.length ? answers.shift() : 200;
    if (status === 'throw') throw Object.assign(new Error('fetch failed'), { cause: { code: 'ECONNREFUSED' } });
    got.push({ ...JSON.parse(opts.body), signed: check.ok, status });
    return { status, arrayBuffer: async () => new ArrayBuffer(0) };
  };
  return { got, fetchImpl };
}

function sink(fetchImpl, over = {}) {
  return new CallbackSink({
    url: 'http://mp-nginx/internal/ai/runs/7/events', path: '/internal/ai/runs/7/events', key: KEY, runId: '7',
    batchMs: 20, timeoutMs: 1000, retryForMs: 3000, fetchImpl, ...over,
  });
}

test('events are batched, text is coalesced, seq counts up, the last batch is done', async () => {
  const l = fakeLaravel();
  const s = sink(l.fetchImpl);
  s.push({ type: 'text_delta', text: 'Ć', message_id: 'm1' });
  s.push({ type: 'text_delta', text: 'ao', message_id: 'm1' });
  s.push({ type: 'tool_start', id: 't1', name: 'mcp__mp__a' });
  await new Promise((r) => setTimeout(r, 60));
  s.push({ type: 'text_delta', text: '!', message_id: 'm2' });
  s.push({ type: 'result', status: 'completed' });
  assert.deepEqual(await s.close(), { delivered: true });
  assert.equal(l.got.length, 2);
  assert.deepEqual(l.got.map((b) => b.seq), [1, 2]);
  assert.ok(l.got.every((b) => b.signed && b.run_id === '7'));
  assert.deepEqual(l.got[0].events[0], { type: 'text_delta', text: 'Ćao', message_id: 'm1' });
  assert.equal(l.got[0].done, false);
  assert.equal(l.got[1].done, true);
  assert.equal(l.got[1].events.at(-1).type, 'result');
});

test('a failing batch is retried with the same seq; events arriving meanwhile wait their turn', async () => {
  const l = fakeLaravel([503, 'throw', 200, 200]);
  const s = sink(l.fetchImpl);
  s.push({ type: 'text_delta', text: 'a', message_id: 'm' });
  await new Promise((r) => setTimeout(r, 40));
  s.push({ type: 'result', status: 'completed' });
  await s.close();
  const seqs = l.got.map((b) => b.seq);
  assert.deepEqual(seqs, [1, 1, 2]);
  assert.deepEqual(l.got[0].events, l.got[1].events);
});

test('410 from Laravel stops the run and drops the rest', async () => {
  const l = fakeLaravel([410]);
  let rejected = null;
  const s = sink(l.fetchImpl, { onRejected: (why) => { rejected = why; } });
  s.push({ type: 'text_delta', text: 'a', message_id: 'm' });
  s.push({ type: 'result', status: 'completed' });
  assert.deepEqual(await s.close(), { delivered: false });
  assert.match(rejected, /410/);
  s.push({ type: 'text_delta', text: 'ignored', message_id: 'm' });
  assert.equal(s.queue.length, 0);
});

test('a dead endpoint is given up on after the retry window', async () => {
  const l = fakeLaravel(Array(100).fill('throw'));
  let rejected = null;
  const s = sink(l.fetchImpl, { retryForMs: 300, onRejected: (why) => { rejected = why; } });
  s.push({ type: 'result', status: 'completed' });
  assert.deepEqual(await s.close(), { delivered: false });
  assert.equal(rejected, 'callback unreachable');
});

test('secrets registered with the redactor never leave in a batch', async () => {
  const { addSecret, removeSecret } = await import('../../src/redact.mjs');
  const secret = 'smoke-fake-secret-in-event-0001';
  addSecret(secret);
  const l = fakeLaravel();
  const s = sink(l.fetchImpl);
  s.push({ type: 'tool_start', args: `{"x":"${secret}"}` });
  s.push({ type: 'result', status: 'completed' });
  await s.close();
  assert.ok(!JSON.stringify(l.got).includes(secret));
  removeSecret(secret);
});

test('the batch carrying the result is done even when it leaves before close()', async () => {
  const l = fakeLaravel();
  const s = sink(l.fetchImpl, { batchMs: 10 });
  s.push({ type: 'text_delta', text: 'a', message_id: 'm' });
  s.push({ type: 'result', status: 'completed' });
  await new Promise((r) => setTimeout(r, 80)); // the timer sends it before close()
  assert.deepEqual(await s.close(), { delivered: true });
  assert.equal(l.got.length, 1);
  assert.equal(l.got[0].done, true);
});
