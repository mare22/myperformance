import { test } from 'node:test';
import assert from 'node:assert/strict';
import net from 'node:net';
import { parseAllow, parseConnectTarget, isPublicAddress, peerAllowed, startProxy } from '../../egress/proxy.mjs';

test('allowlist: exact host:port pairs only', () => {
  assert.deepEqual([...parseAllow('api.anthropic.com:443, Example.ORG:8443')], ['api.anthropic.com:443', 'example.org:8443']);
  for (const bad of ['api.anthropic.com', '*.anthropic.com:443', '1.2.3.4:443', 'host:99999', 'localhost:443']) {
    assert.throws(() => parseAllow(bad), /not a host:port/);
  }
  assert.equal(parseAllow('').size, 0);
});

test('CONNECT targets: names only, no IP literals or tricks', () => {
  assert.deepEqual(parseConnectTarget('API.anthropic.com:443'), { host: 'api.anthropic.com', port: 443 });
  assert.equal(parseConnectTarget('1.1.1.1:443').error, 'IP literal');
  assert.equal(parseConnectTarget('[::1]:443').error, 'not host:port');
  assert.equal(parseConnectTarget('user@api.anthropic.com:443').error, 'not host:port');
  assert.equal(parseConnectTarget('api.anthropic.com.:443').error, 'bad host');
  assert.equal(parseConnectTarget('api.anthropic.com:0').error, 'bad port');
  assert.equal(parseConnectTarget('api.anthropic.com').error, 'not host:port');
});

test('only globally routable addresses count as public', () => {
  for (const ip of ['160.79.104.10', '1.1.1.1', '2607:6bc0::10']) assert.ok(isPublicAddress(ip), ip);
  for (const ip of ['10.0.5.1', '127.0.0.1', '172.17.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1', '224.0.0.1']) {
    assert.ok(!isPublicAddress(ip), ip);
  }
});

test('peers: CIDR list, empty means anyone', () => {
  assert.ok(peerAllowed(['10.0.251.0/24'], '10.0.251.7'));
  assert.ok(peerAllowed(['10.0.251.0/24'], '::ffff:10.0.251.7'));
  assert.ok(!peerAllowed(['10.0.251.0/24'], '10.0.250.7'));
  assert.ok(peerAllowed([], '8.8.8.8'));
});

async function withProxy(opts, fn) {
  const upstream = net.createServer((s) => s.on('data', (d) => s.write(`echo:${d}`)));
  await new Promise((r) => upstream.listen(0, '127.0.0.1', r));
  const port = upstream.address().port;
  const server = startProxy({
    port: 0,
    peers: [],
    allow: parseAllow('api.anthropic.com:443'),
    resolve: async (h) => (h === 'api.anthropic.com' ? [{ address: '160.79.104.10', family: 4 }] : [{ address: '10.0.0.1', family: 4 }]),
    connect: () => net.connect({ host: '127.0.0.1', port }),
    ...opts,
  });
  await new Promise((r) => server.once('listening', r));
  try {
    await fn(server.address().port);
  } finally {
    server.close();
    upstream.close();
  }
}

// Every test client connects over loopback, which the proxy lets in only for its health check
// and never lets tunnel; the decision tests below pretend a peer on the mp-agent-egress network.
function ask(port, head) {
  return new Promise((resolve) => {
    const s = net.connect(port, '127.0.0.1', () => s.write(head));
    let data = '';
    s.on('data', (d) => {
      data += d;
      if (data.includes('\r\n\r\n')) {
        if (data.startsWith('HTTP/1.1 200')) {
          s.write('ping');
          s.once('data', (d2) => { resolve({ head: data, echo: String(d2) }); s.destroy(); });
        } else {
          resolve({ head: data });
          s.destroy();
        }
      }
    });
    s.on('error', () => resolve({ head: data || 'error' }));
  });
}

test('loopback (the health check) can connect but never tunnel', async () => {
  await withProxy({}, async (port) => {
    const r = await ask(port, 'CONNECT api.anthropic.com:443 HTTP/1.1\r\nHost: api.anthropic.com:443\r\n\r\n');
    assert.match(r.head, /^HTTP\/1\.1 403/);
  });
});

test('decisions for a peer on the mp-agent-egress network', async () => {
  const peerOf = () => '10.0.251.9';
  await withProxy({ peerOf }, async (port) => {
    const ok = await ask(port, 'CONNECT api.anthropic.com:443 HTTP/1.1\r\nHost: api.anthropic.com:443\r\n\r\n');
    assert.match(ok.head, /^HTTP\/1\.1 200/);
    assert.equal(ok.echo, 'echo:ping');
    assert.match((await ask(port, 'CONNECT example.com:443 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 403/);
    assert.match((await ask(port, 'CONNECT api.anthropic.com:80 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 403/);
    assert.match((await ask(port, 'GET http://api.anthropic.com/ HTTP/1.1\r\nHost: api.anthropic.com\r\n\r\n')).head, /^HTTP\/1\.1 405/);
    assert.match((await ask(port, 'CONNECT 160.79.104.10:443 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 400/);
    assert.match((await ask(port, 'CONNECT api.anthropic.com:443 HTTP/2.0\r\n\r\n')).head, /^HTTP\/1\.1 400/);
  });
  // DNS that points the allowed name inside the box is refused
  await withProxy({ peerOf, resolve: async () => [{ address: '10.0.250.5', family: 4 }] }, async (port) => {
    assert.match((await ask(port, 'CONNECT api.anthropic.com:443 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 403/);
  });
  // ... also when only one of several answers is private
  await withProxy({ peerOf, resolve: async () => [{ address: '160.79.104.10', family: 4 }, { address: '127.0.0.1', family: 4 }] }, async (port) => {
    assert.match((await ask(port, 'CONNECT api.anthropic.com:443 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 403/);
  });
  // a peer outside EGRESS_PEERS is refused before it says anything
  await withProxy({ peerOf, peers: ['10.0.252.0/24'] }, async (port) => {
    assert.match((await ask(port, 'CONNECT api.anthropic.com:443 HTTP/1.1\r\n\r\n')).head, /^HTTP\/1\.1 403/);
  });
});
