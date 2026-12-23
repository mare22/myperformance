#!/usr/bin/env node
// Small commands the host-side smoke runner (smoke-run.mjs) executes inside mp-agent-mock with
// `docker exec -i`, because only containers reach the internal networks. Secrets arrive on
// stdin, never in argv; output is JSON on stdout. Test-only.
//
//   post-run              stdin {agent, body}            tell the sink the run's callback key, then
//                                                        sign and POST /runs, print {status, body}
//   cancel <agent> <id>                                  signed DELETE /runs/<id>
//   get <url>                                            GET JSON
//   post <url>            stdin JSON                     POST JSON (control endpoints)
//   attack <agent> <what> stdin {body}                   requests that must be refused:
//        unsigned | bad-signature | stale | replay | wrong-path | query
//   probe-mcp <url>                                      POST /mcp without a token (expects 401)


import { signHeaders, loadKeys, signature } from '../src/hmac.mjs';

const keyFile = process.env.MP_AGENT_HMAC_FILE || '/run/secrets/mp_agent_hmac';
const out = (o) => process.stdout.write(`${JSON.stringify(o)}\n`);

async function stdinJson() {
  const chunks = [];
  for await (const c of process.stdin) chunks.push(c);
  const raw = Buffer.concat(chunks).toString('utf8').trim();
  return raw ? JSON.parse(raw) : {};
}

async function call(url, opts = {}) {
  const res = await fetch(url, { ...opts, signal: AbortSignal.timeout(opts.timeout || 15_000) });
  const text = await res.text();
  let body;
  try {
    body = JSON.parse(text);
  } catch {
    body = text.slice(0, 300);
  }
  return { status: res.status, body };
}

const [cmd, ...args] = process.argv.slice(2);
const key = () => loadKeys(keyFile)[0];

try {
  if (cmd === 'post-run') {
    const { agent, body } = await stdinJson();
    if (body?.callback_key && body?.run_id) {
      await call('http://127.0.0.1:4012/__sink/key', { method: 'POST', body: JSON.stringify({ run_id: String(body.run_id), key: body.callback_key }), headers: { 'content-type': 'application/json' } });
    }
    const raw = JSON.stringify(body);
    out(await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { 'content-type': 'application/json', ...signHeaders(key(), 'POST', '/runs', raw) } }));
  } else if (cmd === 'cancel') {
    const [agent, id] = args;
    const path = `/runs/${id}`;
    out(await call(`${agent}${path}`, { method: 'DELETE', headers: signHeaders(key(), 'DELETE', path, '') }));
  } else if (cmd === 'get') {
    out(await call(args[0]));
  } else if (cmd === 'post') {
    const body = await stdinJson();
    out(await call(args[0], { method: 'POST', body: JSON.stringify(body), headers: { 'content-type': 'application/json' } }));
  } else if (cmd === 'attack') {
    const [agent, what] = args;
    const { body } = await stdinJson();
    const raw = JSON.stringify(body);
    const json = { 'content-type': 'application/json' };
    let r;
    if (what === 'unsigned') {
      r = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: json });
    } else if (what === 'bad-signature') {
      const h = signHeaders(key(), 'POST', '/runs', raw);
      h['X-MP-Signature'] = `v1=${'0'.repeat(64)}`;
      r = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { ...json, ...h } });
    } else if (what === 'tampered') {
      const h = signHeaders(key(), 'POST', '/runs', raw);
      r = await call(`${agent}/runs`, { method: 'POST', body: raw.replace('"max_turns":', '"max_turns": '), headers: { ...json, ...h } });
    } else if (what === 'stale') {
      const h = signHeaders(key(), 'POST', '/runs', raw, Date.now() - 10 * 60 * 1000);
      r = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { ...json, ...h } });
    } else if (what === 'wrong-path') {
      // a valid signature for DELETE /runs/x replayed as POST /runs
      const ts = Math.floor(Date.now() / 1000);
      const nonce = `n${Date.now()}abcdefabcdef`;
      const sig = signature(key(), 'DELETE', '/runs/x', ts, nonce, raw);
      r = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { ...json, 'X-MP-Timestamp': String(ts), 'X-MP-Nonce': nonce, 'X-MP-Signature': `v1=${sig}` } });
    } else if (what === 'replay') {
      const h = signHeaders(key(), 'POST', '/runs', raw);
      const first = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { ...json, ...h } });
      const second = await call(`${agent}/runs`, { method: 'POST', body: raw, headers: { ...json, ...h } });
      r = { first, second, status: second.status };
    } else {
      throw new Error(`unknown attack ${what}`);
    }
    out(r);
  } else if (cmd === 'probe-mcp') {
    out(await call(args[0], { method: 'POST', body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream' } }));
  } else {
    throw new Error(`unknown command ${cmd}`);
  }
} catch (e) {
  out({ error: e.message, cause: e.cause?.code || null });
  process.exitCode = 1;
}

