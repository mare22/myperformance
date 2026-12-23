#!/usr/bin/env node
// mp-agent: the AI worker. Laravel (mp-queue, mp-app) starts and cancels runs here; each run is
// one confined Claude Code process (runner.mjs) whose events go back to Laravel (callback.mjs).
//
//   POST   /runs          start a run (signed; body: validate.mjs)              202 | 4xx | 429
//   DELETE /runs/{id}     cancel it (signed, empty body)                         202 | 404
//   GET    /healthz       liveness for Docker (loopback and control peers only)  200
//
// Only peers in MP_AGENT_CONTROL_PEERS (the mp-agent-ctl network) are answered at all (loopback:
// /healthz only); every run request must carry a valid HMAC signature with a fresh timestamp and
// nonce.

import http from 'node:http';
import { pathToFileURL } from 'node:url';
import { loadConfig } from './config.mjs';
import { NonceCache, verifyRequest } from './hmac.mjs';
import { validateRun, ValidationError } from './validate.mjs';
import { Run } from './runner.mjs';
import { CallbackSink } from './callback.mjs';
import { logger, setLogLevel } from './log.mjs';
import { addSecret, removeSecret } from './redact.mjs';
import { createHash } from 'node:crypto';

function ipv4ToInt(ip) {
  return ip.split('.').reduce((acc, o) => (acc << 8) + Number(o), 0) >>> 0;
}

export function inCidr(cidr, ip) {
  const [base, bitsRaw] = cidr.split('/');
  const bits = Number(bitsRaw ?? 32);
  if (!/^\d+\.\d+\.\d+\.\d+$/.test(base) || !/^\d+\.\d+\.\d+\.\d+$/.test(ip)) return false;
  const mask = bits === 0 ? 0 : (0xffffffff << (32 - bits)) >>> 0;
  return (ipv4ToInt(base) & mask) === (ipv4ToInt(ip) & mask);
}

function peerOf(req) {
  return String(req.socket.remoteAddress || '').replace(/^::ffff:/, '');
}

function send(res, status, body) {
  const data = JSON.stringify(body);
  res.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store', 'content-length': Buffer.byteLength(data) });
  res.end(data);
}

function readBody(req, limit) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let size = 0;
    req.on('data', (c) => {
      size += c.length;
      if (size > limit) {
        reject(Object.assign(new Error('too large'), { status: 413 }));
        req.resume();
        return;
      }
      chunks.push(c);
    });
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

export function createAgent(cfg, deps = {}) {
  const runs = new Map(); // run_id -> {run, sink, userKey}
  const nonces = new NonceCache(cfg.replayWindowS * 2 * 1000);
  const RunImpl = deps.Run || Run;
  const SinkImpl = deps.CallbackSink || CallbackSink;
  let draining = false;

  const userKeyOf = (run) => (run.userId ? `u:${run.userId}` : `c:${createHash('sha256').update(run.credential.secret).digest('hex').slice(0, 16)}`);
  const countFor = (key) => [...runs.values()].filter((r) => r.userKey === key).length;

  const loopback = (ip) => ip === '127.0.0.1' || ip === '::1';
  const controlPeer = (ip) => cfg.controlPeers.some((c) => inCidr(c, ip));

  function verify(req, method, path, body) {
    const result = verifyRequest({ keys: cfg.hmacKeys, headers: req.headers, method, path, body, windowS: cfg.replayWindowS, nonces });
    if (!result.ok) logger.warn('refused an unsigned or badly signed request', { method, path, reason: result.reason, peer: peerOf(req) });
    return result.ok;
  }

  async function startRun(req, res, body) {
    if (draining) return send(res, 503, { error: 'shutting_down' });
    let parsed;
    try {
      parsed = JSON.parse(body.toString('utf8'));
    } catch {
      return send(res, 400, { error: 'invalid_json' });
    }
    let run;
    try {
      run = validateRun(parsed, cfg);
    } catch (e) {
      if (e instanceof ValidationError) return send(res, 400, { error: 'invalid_request', field: e.field, message: e.message });
      throw e;
    }
    if (runs.has(run.runId)) return send(res, 409, { error: 'run_exists', run_id: run.runId });
    if (runs.size >= cfg.maxRuns) return send(res, 429, { error: 'busy', scope: 'global', running: runs.size, limit: cfg.maxRuns });
    const userKey = userKeyOf(run);
    if (countFor(userKey) >= cfg.maxRunsPerUser) return send(res, 429, { error: 'busy', scope: 'user', limit: cfg.maxRunsPerUser });

    addSecret(run.credential.secret);
    addSecret(run.mcp.token);
    addSecret(run.callbackKey);

    const path = `/internal/ai/runs/${encodeURIComponent(run.runId)}/events`;
    let instance;
    const sink = new SinkImpl({
      url: `${cfg.callbackUrl}${path}`,
      path,
      // the run's own key (POST /runs callback_key), never the shared one
      key: run.callbackKey,
      runId: run.runId,
      batchMs: cfg.batchMs,
      timeoutMs: cfg.callbackTimeoutMs,
      retryForMs: cfg.callbackRetryForMs,
      onRejected: (reason) => {
        if (instance && !instance.closedAt) {
          logger.warn('stopping a run Laravel no longer accepts', { run_id: run.runId, reason });
          instance.cancel();
        }
      },
    });
    instance = new RunImpl(run, cfg, (ev) => sink.push(ev));
    runs.set(run.runId, { run: instance, sink, userKey });
    send(res, 202, { accepted: true, run_id: run.runId, timeout_s: run.timeoutS, max_turns: run.maxTurns });

    (async () => {
      try {
        await instance.start();
      } catch (e) {
        logger.error('run crashed', { run_id: run.runId, error: e.message });
      }
      const delivery = await sink.close();
      if (!delivery.delivered) logger.error('the result of a run was not delivered', { run_id: run.runId });
    })().finally(() => {
      runs.delete(run.runId);
      removeSecret(run.credential.secret);
      removeSecret(run.mcp.token);
      removeSecret(run.callbackKey);
      // the request object held the secrets; drop every reference we keep
      run.credential.secret = null;
      run.mcp.token = null;
      run.callbackKey = null;
    });
  }

  const server = http.createServer(async (req, res) => {
    const peer = peerOf(req);
    const url = new URL(req.url, 'http://agent');
    // Docker's health check comes from inside the container (loopback) and may read /healthz;
    // runs are started and cancelled from the control network only - never from loopback, so
    // nothing running inside this container can start a run of its own.
    const health = req.method === 'GET' && url.pathname === '/healthz';
    if (!controlPeer(peer) && !(health && loopback(peer))) {
      logger.warn('refused a peer outside the control network', { peer, method: req.method });
      req.resume();
      return send(res, 403, { error: 'forbidden' });
    }
    try {
      if (health) {
        return send(res, 200, { ok: true, mode: cfg.mode, running: runs.size, max_runs: cfg.maxRuns, draining });
      }
      if (url.search) {
        req.resume();
        return send(res, 400, { error: 'no_query' });
      }
      if (req.method === 'POST' && url.pathname === '/runs') {
        const body = await readBody(req, cfg.maxBodyBytes);
        if (!verify(req, 'POST', url.pathname, body)) return send(res, 401, { error: 'unauthorized' });
        return await startRun(req, res, body);
      }
      const m = /^\/runs\/([A-Za-z0-9_-]{1,64})$/.exec(url.pathname);
      if (req.method === 'DELETE' && m) {
        const body = await readBody(req, 1024);
        if (!verify(req, 'DELETE', url.pathname, body)) return send(res, 401, { error: 'unauthorized' });
        const entry = runs.get(m[1]);
        if (!entry) return send(res, 404, { error: 'unknown_run' });
        const cancelled = entry.run.cancel();
        logger.info('cancel requested', { run_id: m[1], cancelled });
        return send(res, 202, { cancelled, run_id: m[1] });
      }
      req.resume();
      return send(res, 404, { error: 'not_found' });
    } catch (e) {
      if (e.status === 413) return send(res, 413, { error: 'too_large' });
      logger.error('request failed', { error: e.message });
      if (!res.headersSent) send(res, 500, { error: 'internal' });
      return undefined;
    }
  });
  server.headersTimeout = 10_000;
  server.requestTimeout = 30_000;
  server.keepAliveTimeout = 5_000;

  async function shutdown(graceMs = 20_000) {
    draining = true;
    server.close();
    for (const { run } of runs.values()) run.cancel();
    const deadline = Date.now() + graceMs;
    while (runs.size && Date.now() < deadline) await new Promise((r) => setTimeout(r, 100));
  }

  return { server, runs, shutdown };
}

if (import.meta.url === pathToFileURL(process.argv[1] || '').href) {
  let cfg;
  try {
    cfg = loadConfig();
  } catch (e) {
    process.stderr.write(`mp-agent: refusing to start: ${e.message}\n`);
    process.exit(78);
  }
  setLogLevel(cfg.logLevel);
  for (const k of cfg.hmacKeys) addSecret(k);
  const agent = createAgent(cfg);
  agent.server.listen(cfg.port, '0.0.0.0', () => {
    logger.info('listening', { port: cfg.port, mode: cfg.mode, max_runs: cfg.maxRuns, max_runs_per_user: cfg.maxRunsPerUser, control_peers: cfg.controlPeers, callback: cfg.callbackUrl, mcp_urls: cfg.mcpUrls, egress: cfg.egressProxy || null, test_base_url: cfg.anthropicBaseUrl || null });
  });
  let stopping = false;
  const stop = async (why) => {
    if (stopping) return;
    stopping = true;
    logger.info('shutting down', { reason: why, running: agent.runs.size });
    await agent.shutdown();
    process.exit(0);
  };
  for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => stop(sig));
  // a test-mode worker left up by `./mp ai-smoke up` goes away by itself (config.mjs: test only)
  if (cfg.testTtlS) setTimeout(() => stop('test ttl'), cfg.testTtlS * 1000).unref();
}
