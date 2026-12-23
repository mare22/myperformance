// A stand-in for Laravel's callback route, for the smoke tests: receives
// POST /internal/ai/runs/<id>/events from mp-agent exactly as Laravel would (same signature
// check, same replay protection: src/hmac.mjs) and keeps what arrived, so the harness can print
// it and check it. Like Laravel, it checks each run's batches against that run's own key (the
// callback_key of its POST /runs), never the shared HMAC key. Test-only.
//
//   GET  /__sink/runs/<id>             {batches: [{seq, n, done}], events: [...], problems: [...]}
//   POST /__sink/key                   {"run_id", "key"}: the run's callback key (smoke-ctl post-run)
//   POST /__sink/reject/<id>           {"status": 410} answers every later batch of that run so
//   POST /__sink/reset                 forget everything

import http from 'node:http';
import { NonceCache, verifyRequest } from '../src/hmac.mjs';

export function createSink({ windowS = 60 } = {}) {
  const runKeys = new Map();
  const nonces = new NonceCache(windowS * 2000);
  const runs = new Map();
  const rejects = new Map();
  const runOf = (id) => {
    if (!runs.has(id)) runs.set(id, { batches: [], events: [], problems: [], done: false });
    return runs.get(id);
  };
  const send = (res, status, obj) => {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(JSON.stringify(obj));
  };

  return http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://sink');
    const chunks = [];
    for await (const c of req) chunks.push(c);
    const raw = Buffer.concat(chunks);

    if (url.pathname === '/__sink/reset' && req.method === 'POST') {
      runs.clear();
      rejects.clear();
      runKeys.clear();
      return send(res, 200, { ok: true });
    }
    if (url.pathname === '/__sink/key' && req.method === 'POST') {
      const b = JSON.parse(raw.toString() || '{}');
      if (typeof b.run_id === 'string' && typeof b.key === 'string' && b.key.length >= 32) runKeys.set(b.run_id, b.key);
      return send(res, 200, { ok: true });
    }
    let m = /^\/__sink\/runs\/([A-Za-z0-9_-]+)$/.exec(url.pathname);
    if (m && req.method === 'GET') return send(res, 200, runs.get(m[1]) || { batches: [], events: [], problems: [], done: false });
    m = /^\/__sink\/reject\/([A-Za-z0-9_-]+)$/.exec(url.pathname);
    if (m && req.method === 'POST') {
      rejects.set(m[1], JSON.parse(raw.toString() || '{}').status || 410);
      return send(res, 200, { ok: true });
    }

    m = /^\/internal\/ai\/runs\/([A-Za-z0-9_-]+)\/events$/.exec(url.pathname);
    if (!m || req.method !== 'POST') return send(res, 404, { error: 'not_found' });
    const id = m[1];
    const run = runOf(id);
    const key = runKeys.get(id);
    const check = key ? verifyRequest({ keys: [key], headers: req.headers, method: 'POST', path: url.pathname, body: raw, windowS, nonces }) : { ok: false, reason: 'no key for this run' };
    if (!check.ok) {
      run.problems.push(`refused a batch: ${check.reason}`);
      return send(res, 401, { error: 'unauthorized' });
    }
    if (rejects.has(id)) return send(res, rejects.get(id), { error: 'run_closed' });
    let body;
    try {
      body = JSON.parse(raw.toString('utf8'));
    } catch {
      run.problems.push('a batch that is not JSON');
      return send(res, 400, { error: 'invalid_json' });
    }
    if (body.run_id !== id) run.problems.push(`batch for run ${body.run_id} posted to ${id}`);
    const last = run.batches.at(-1)?.seq ?? 0;
    if (body.seq <= last) {
      // a retry of a batch we already have: acknowledge, store nothing (idempotent by seq)
      return send(res, 200, { ok: true, duplicate: true });
    }
    if (body.seq !== last + 1) run.problems.push(`seq jumped from ${last} to ${body.seq}`);
    if (run.done) run.problems.push(`batch ${body.seq} after the done batch`);
    run.batches.push({ seq: body.seq, n: body.events.length, done: Boolean(body.done), at: Date.now() });
    run.events.push(...body.events);
    if (body.done) {
      run.done = true;
      if (body.events.at(-1)?.type !== 'result') run.problems.push('the done batch does not end with the result');
    }
    return send(res, 200, { ok: true });
  });
}
