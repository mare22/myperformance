#!/usr/bin/env node
// mp-egress: the only way out of the AI worker's networks. An HTTP proxy that does exactly one
// thing: CONNECT tunnels (HTTPS) to an allowlist of host:port pairs. Everything else is refused
// and logged: plain-HTTP proxying (GET http://...), any other method, any host or port not on
// the list, IP literals, names that resolve to a private, loopback, link-local or otherwise
// non-public address (so DNS cannot point a tunnel back into the box), peers outside
// EGRESS_PEERS, and anything over the tunnel caps.
//
// It sees only TLS: no bytes are read or logged after the CONNECT line. One JSON line per
// decision on stdout (docker logs mp-egress): allow/deny, host, port, peer, reason, then a
// "close" line with byte counts and duration.
//
// Configuration (environment):
//   EGRESS_ALLOW   comma-separated host:port pairs, exact match, e.g. "api.anthropic.com:443"
//                  (the one host the CLI needs here: a setup-token is never refreshed, and updates,
//                  telemetry and connectors are off; ./mp ai-smoke discover shows what it asks for)
//   EGRESS_PEERS   comma-separated CIDRs allowed to use the proxy (default: anyone who can connect)
//   EGRESS_PORT    listen port (default 3128)
//   EGRESS_MAX_TUNNELS, EGRESS_IDLE_S, EGRESS_MAX_LIFETIME_S   caps (64, 600, 3600)
//
// Pure helpers are exported for the unit tests (agent/test/unit/egress.test.mjs).

import net from 'node:net';
import dns from 'node:dns/promises';
import { pathToFileURL } from 'node:url';

export function parseAllow(spec) {
  const out = new Set();
  for (const raw of String(spec || '').split(',')) {
    const item = raw.trim().toLowerCase();
    if (!item) continue;
    const m = /^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+):(\d{1,5})$/.exec(item);
    if (!m || Number(m[2]) < 1 || Number(m[2]) > 65535 || net.isIP(m[1])) throw new Error(`EGRESS_ALLOW: not a host:port pair: ${raw}`);
    out.add(`${m[1]}:${Number(m[2])}`);
  }
  return out;
}

// The authority of a CONNECT request line ("CONNECT host:port HTTP/1.1"). A DNS name only:
// no IP literals, no userinfo, no trailing dot, lower-cased.
export function parseConnectTarget(target) {
  const t = String(target || '');
  if (t.length > 260) return { error: 'target too long' };
  const m = /^([A-Za-z0-9.-]+):(\d{1,5})$/.exec(t);
  if (!m) return { error: 'not host:port' };
  const host = m[1].toLowerCase();
  const port = Number(m[2]);
  if (port < 1 || port > 65535) return { error: 'bad port' };
  if (net.isIP(host)) return { error: 'IP literal' };
  if (host.endsWith('.') || host.startsWith('.') || host.includes('..')) return { error: 'bad host' };
  return { host, port };
}

function ipv4ToInt(ip) {
  return ip.split('.').reduce((acc, o) => (acc << 8) + Number(o), 0) >>> 0;
}

export function cidrContains(cidr, ip) {
  const [base, bitsRaw] = cidr.split('/');
  const bits = Number(bitsRaw ?? 32);
  if (!net.isIPv4(base) || !net.isIPv4(ip) || !(bits >= 0 && bits <= 32)) return false;
  const mask = bits === 0 ? 0 : (0xffffffff << (32 - bits)) >>> 0;
  return (ipv4ToInt(base) & mask) === (ipv4ToInt(ip) & mask);
}

const NON_PUBLIC_V4 = [
  '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
  '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
  '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
];

// True only for a globally routable unicast address.
export function isPublicAddress(ip) {
  if (net.isIPv4(ip)) return !NON_PUBLIC_V4.some((c) => cidrContains(c, ip));
  if (net.isIPv6(ip)) {
    const a = ip.toLowerCase();
    if (a === '::' || a === '::1') return false;
    if (a.startsWith('::ffff:')) return isPublicAddress(a.slice(7));
    // only global unicast (2000::/3); fc00::/7, fe80::/10, ff00::/8, 64:ff9b::/96 etc. are refused
    const first = parseInt(a.split(':')[0] || '0', 16);
    return first >= 0x2000 && first <= 0x3fff && !a.startsWith('2001:db8') && !a.startsWith('2002:');
  }
  return false;
}

export function peerAllowed(peers, address) {
  if (!peers.length) return true;
  const ip = String(address || '').replace(/^::ffff:/, '');
  return peers.some((c) => cidrContains(c, ip));
}

function log(fields) {
  process.stdout.write(`${JSON.stringify({ ts: new Date().toISOString(), svc: 'mp-egress', ...fields })}\n`);
}

export function startProxy(opts = {}) {
  const allow = opts.allow ?? parseAllow(process.env.EGRESS_ALLOW);
  const peers = (opts.peers ?? String(process.env.EGRESS_PEERS || '').split(','))
    .map((s) => s.trim())
    .filter(Boolean);
  const port = Number(opts.port ?? process.env.EGRESS_PORT ?? 3128);
  const maxTunnels = Number(opts.maxTunnels ?? process.env.EGRESS_MAX_TUNNELS ?? 64);
  const idleMs = 1000 * Number(opts.idleS ?? process.env.EGRESS_IDLE_S ?? 600);
  const lifetimeMs = 1000 * Number(opts.maxLifetimeS ?? process.env.EGRESS_MAX_LIFETIME_S ?? 3600);
  const resolve = opts.resolve ?? ((host) => dns.lookup(host, { all: true, verbatim: true }));
  const connect = opts.connect ?? ((address, p) => net.connect({ host: address, port: p }));
  const peerOf = opts.peerOf ?? ((socket) => socket.remoteAddress); // tests pretend other peers
  let open = 0;

  const server = net.createServer((client) => {
    const peer = peerOf(client);
    const started = Date.now();
    let head = Buffer.alloc(0);
    let decided = false;

    const deny = (status, reason, extra = {}) => {
      decided = true;
      log({ event: 'deny', peer, reason, ...extra });
      const text = status === 403 ? 'Forbidden' : status === 405 ? 'Method Not Allowed' : status === 502 ? 'Bad Gateway' : status === 503 ? 'Service Unavailable' : 'Bad Request';
      client.end(`HTTP/1.1 ${status} ${text}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n`);
      setTimeout(() => client.destroy(), 1000).unref();
    };

    // loopback is the container's own health check (a bare TCP connect): answered, never logged
    const loopback = /^(127\.|::1$|::ffff:127\.)/.test(String(peer || ''));
    if (!loopback && !peerAllowed(peers, peer)) return deny(403, 'peer not allowed');
    if (open >= maxTunnels) return deny(503, 'too many tunnels');

    const headTimer = setTimeout(() => { if (!decided) deny(400, 'request head timeout'); }, 10_000);
    client.on('error', () => {});
    client.on('close', () => clearTimeout(headTimer));

    const onData = async (chunk) => {
      head = Buffer.concat([head, chunk]);
      if (head.length > 8192) {
        client.off('data', onData);
        clearTimeout(headTimer);
        return deny(400, 'request head too large');
      }
      const end = head.indexOf('\r\n\r\n');
      if (end < 0) return;
      client.off('data', onData);
      client.pause();
      clearTimeout(headTimer);
      const lines = head.subarray(0, end).toString('latin1').split('\r\n');
      const rest = head.subarray(end + 4);
      const [method, target, version] = lines[0].split(' ');
      if (!/^HTTP\/1\.[01]$/.test(version || '')) return deny(400, 'not HTTP/1.x');
      if (method !== 'CONNECT') {
        // plain-HTTP proxying is never allowed: name what was asked for (host only), not the URL
        let host = null;
        try { host = new URL(target).host; } catch { /* not a URL */ }
        return deny(405, 'method not allowed', { method: String(method).slice(0, 16), host });
      }
      if (loopback) return deny(403, 'loopback may not tunnel');
      const parsed = parseConnectTarget(target);
      if (parsed.error) return deny(400, parsed.error, { target: String(target).slice(0, 80) });
      const { host, port: p } = parsed;
      if (!allow.has(`${host}:${p}`)) return deny(403, 'not on the allowlist', { host, port: p });

      let addresses;
      try {
        addresses = await resolve(host);
      } catch (e) {
        return deny(502, 'dns failure', { host, port: p, code: e.code || null });
      }
      const list = addresses.map((a) => a.address);
      const bad = list.filter((a) => !isPublicAddress(a));
      if (!list.length || bad.length) return deny(403, 'resolves to a non-public address', { host, port: p, addresses: list });
      const ordered = [...addresses.filter((a) => a.family === 4), ...addresses.filter((a) => a.family !== 4)];
      const address = ordered[0].address;

      decided = true;
      open += 1;
      let up = 0;
      let down = 0;
      let closed = false;
      const upstream = connect(address, p);
      const finish = (why) => {
        if (closed) return;
        closed = true;
        open -= 1;
        clearTimeout(life);
        log({ event: 'close', peer, host, port: p, reason: why, bytes_up: up, bytes_down: down, ms: Date.now() - started });
        client.destroy();
        upstream.destroy();
      };
      const life = setTimeout(() => finish('max lifetime'), lifetimeMs);
      life.unref();
      upstream.setTimeout(idleMs, () => finish('idle'));
      client.setTimeout(idleMs, () => finish('idle'));
      upstream.once('connect', () => {
        log({ event: 'allow', peer, host, port: p, address });
        client.write('HTTP/1.1 200 Connection Established\r\n\r\n');
        if (rest.length) { up += rest.length; upstream.write(rest); }
        client.on('data', (d) => { up += d.length; });
        upstream.on('data', (d) => { down += d.length; });
        client.pipe(upstream);
        upstream.pipe(client);
        client.resume();
      });
      upstream.once('error', (e) => {
        if (!up && !down && !client.destroyed && client.writable && !closed) {
          log({ event: 'deny', peer, host, port: p, reason: 'upstream connect failed', code: e.code || null });
          client.end('HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n');
        }
        finish('upstream error');
      });
      upstream.once('close', () => finish('upstream closed'));
      client.once('close', () => finish('client closed'));
    };
    client.on('data', onData);
  });

  server.on('error', (e) => log({ event: 'error', reason: e.message }));
  server.listen(port, '0.0.0.0', () => {
    log({ event: 'listening', port, allow: [...allow], peers });
  });
  return server;
}

if (import.meta.url === pathToFileURL(process.argv[1] || '').href) {
  const server = startProxy();
  for (const sig of ['SIGTERM', 'SIGINT']) {
    process.on(sig, () => {
      server.close(() => process.exit(0));
      setTimeout(() => process.exit(0), 3000).unref();
    });
  }
}
