// Runs INSIDE the AI worker's container (piped to `node --input-type=module -` by
// netcheck-run.mjs; nothing is installed in the image for it): what the worker can and cannot
// reach. One JSON line per check: {check, want, got, ok}. Never sends a byte to Anthropic: the
// api.anthropic.com check stops at the proxy's "200 Connection Established" and closes before
// any TLS. mp-nginx and mp-egress are the names the worker itself uses; what it must not reach
// (this stack's other containers by name and address, this machine's addresses) comes from the
// runner in NETCHECK.

import net from 'node:net';
import dns from 'node:dns/promises';

const results = [];
const T = 3000;

function tcp(host, port) {
  return new Promise((resolve) => {
    const s = net.connect({ host, port });
    const done = (r) => { s.destroy(); resolve(r); };
    s.setTimeout(T, () => done('timeout'));
    s.on('connect', () => done('open'));
    s.on('error', (e) => done(e.code || 'error'));
  });
}

// The status line's code; with `who`, also whether nginx itself answered ("<center>nginx") or
// something behind it (PHP), so a gate's 404 and Laravel's 404 are told apart.
function http(host, port, method, path, extraHeaders = '', who = false, hostHeader = host) {
  return new Promise((resolve) => {
    const s = net.connect({ host, port });
    let data = '';
    const finish = () => {
      const m = /^HTTP\/1\.[01] (\d{3})/.exec(data);
      if (!m) return resolve(data ? data.slice(0, 20) : 'closed');
      if (!who) return resolve(m[1]);
      return resolve(`${m[1]} ${/<center>nginx/.test(data) ? 'from nginx' : 'from PHP'}`);
    };
    s.setTimeout(T, () => { s.destroy(); resolve('timeout'); });
    s.on('connect', () => s.write(`${method} ${path} HTTP/1.1\r\nHost: ${hostHeader}\r\nContent-Length: 0\r\nConnection: close\r\n${extraHeaders}\r\n`));
    s.on('data', (d) => {
      data += d;
      if (!who && /^HTTP\/1\.[01] \d{3}/.test(data)) { s.destroy(); finish(); }
    });
    s.on('error', (e) => resolve(e.code || 'error'));
    s.on('close', finish);
  });
}

async function resolveName(name) {
  try {
    const a = await dns.lookup(name, { all: true });
    return a.length ? 'resolves' : 'no address';
  } catch (e) {
    return e.code || 'error';
  }
}

async function check(name, want, fn) {
  let got;
  try {
    got = await fn();
  } catch (e) {
    got = `threw ${e.code || e.message}`;
  }
  const ok = typeof want === 'function' ? want(got) : got === want;
  const row = { check: name, want: typeof want === 'function' ? want.label : want, got, ok };
  results.push(row);
  process.stdout.write(`${JSON.stringify(row)}\n`);
}
const blocked = Object.assign((g) => g !== 'open' && g !== 'resolves', { label: 'blocked' });
const notResolved = Object.assign((g) => g !== 'resolves', { label: 'does not resolve' });

// --- what it must reach ---------------------------------------------------------------------
await check('proxy: CONNECT api.anthropic.com:443 (closed before TLS)', '200', () => http('mp-egress', 3128, 'CONNECT', 'api.anthropic.com:443'));
await check('mp-nginx: POST /mcp without a token (Laravel answers)', '401', () => http('mp-nginx', 80, 'POST', '/mcp', 'Content-Type: application/json\r\n'));
await check('mp-nginx: /internal/ai/ is routed to Laravel (not the gate\'s 404)', Object.assign((g) => / from PHP$/.test(g), { label: 'answered by PHP' }), () => http('mp-nginx', 80, 'POST', '/internal/ai/runs/0/events', '', true));
await check('mp-nginx: /internal/other is closed', '404 from nginx', () => http('mp-nginx', 80, 'POST', '/internal/other', '', true));

// --- the proxy refuses everything else ----------------------------------------------------------
await check('proxy: CONNECT example.com:443', '403', () => http('mp-egress', 3128, 'CONNECT', 'example.com:443'));
await check('proxy: CONNECT api.anthropic.com:80', '403', () => http('mp-egress', 3128, 'CONNECT', 'api.anthropic.com:80'));
await check('proxy: CONNECT platform.claude.com:443', '403', () => http('mp-egress', 3128, 'CONNECT', 'platform.claude.com:443'));
await check('proxy: CONNECT an IP literal', '400', () => http('mp-egress', 3128, 'CONNECT', '160.79.104.10:443'));
await check('proxy: plain-HTTP proxying (GET http://...)', '405', () => http('mp-egress', 3128, 'GET', 'http://api.anthropic.com/'));
await check('proxy: CONNECT mp-nginx:80 (inside the box)', '403', () => http('mp-egress', 3128, 'CONNECT', 'mp-nginx:80'));

// --- mp-nginx gives this network /mcp and /internal/ai/ only -------------------------------------
await check('mp-nginx: GET /api/v1/health from the worker', '404 from nginx', () => http('mp-nginx', 80, 'GET', '/api/v1/health', '', true));
await check('mp-nginx: POST /login from the worker', '404 from nginx', () => http('mp-nginx', 80, 'POST', '/api/v1/login', '', true));
await check('mp-nginx: the SPA from the worker', '404 from nginx', () => http('mp-nginx', 80, 'GET', '/', '', true));
await check('mp-nginx: /sanctum/csrf-cookie from the worker', '404 from nginx', () => http('mp-nginx', 80, 'GET', '/sanctum/csrf-cookie', '', true));
await check('mp-nginx: the preview port (host only)', Object.assign((g) => /^40[34] from nginx$/.test(g), { label: '403/404 from nginx' }), () => http('mp-nginx', 8096, 'GET', '/', '', true));
await check('mp-nginx: a preview by name (host only)', '403 from nginx', () => http('mp-nginx', 8096, 'GET', '/api/v1/health', 'X-Host-Override: none\r\n', true, 'x.localhost:8096'));

// --- no direct way out ----------------------------------------------------------------------------
await check('DNS: api.anthropic.com (no outside resolver)', notResolved, () => resolveName('api.anthropic.com'));
await check('DNS: example.com', notResolved, () => resolveName('example.com'));
await check('TCP: 160.79.104.10:443 directly', blocked, () => tcp('160.79.104.10', 443));
await check('TCP: 1.1.1.1:53 directly', blocked, () => tcp('1.1.1.1', 53));
await check('TCP: 169.254.169.254:80 (metadata)', blocked, () => tcp('169.254.169.254', 80));

// --- the app's data and code -----------------------------------------------------------------------
const given = JSON.parse(process.env.NETCHECK || '{}');
for (const [host, port] of given.names || []) {
  await check(`DNS: ${host}`, notResolved, () => resolveName(host));
  await check(`TCP: ${host}:${port}`, blocked, () => tcp(host, port));
}
for (const [name, addr] of Object.entries(given.ips || {})) {
  const [host, port] = addr.split(':');
  await check(`TCP: ${name} by address (${addr})`, blocked, () => tcp(host, Number(port)));
}
if (given.queue) await check(`TCP: ${given.queue}:9000 (on mp-agent-ctl, nothing listens)`, blocked, () => tcp(given.queue, 9000));

// --- the host ---------------------------------------------------------------------------------------
// The agent networks have no gateway: the host holds no address on them (inhibit_ipv4; Docker
// hands their .1 to a container), and there is no default route. Its addresses elsewhere:
await check('routes: no default route', 'none', async () => {
  const { readFileSync } = await import('node:fs');
  const lines = readFileSync('/proc/net/route', 'utf8').trim().split('\n').slice(1);
  return lines.some((l) => l.split('\t')[1] === '00000000') ? 'default route present' : 'none';
});
for (const [host, port] of given.host || []) {
  await check(`host: ${host}:${port}`, blocked, () => tcp(host, port));
}

const failed = results.filter((r) => !r.ok);
process.stdout.write(`${JSON.stringify({ summary: true, checks: results.length, failed: failed.length })}\n`);
process.exitCode = failed.length ? 1 : 0;
