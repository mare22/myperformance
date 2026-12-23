#!/usr/bin/env node
// The test container mp-agent-mock (compose profile "smoke"): everything a smoke run talks to
// besides the agent itself, in one process. Test-only; never part of a production container.
//
//   :4010  the scripted Messages API (mock-anthropic.mjs) - the smoke agent's ANTHROPIC_BASE_URL
//   :4011  a mock MCP server (mock-mcp.mjs) - for runs that do not use Laravel's /mcp
//   :4012  the callback sink (callback-sink.mjs) - Laravel's events route, for the smoke agent
//   :4443  the same mock API over TLS, presenting a certificate for api.anthropic.com signed by
//          a throwaway CA (only when /smoke-tls/cert.pem exists: the discovery run)
//   :3129  a discovery proxy: the real egress proxy code (agent/egress/proxy.mjs) with its
//          allowlist, whose api.anthropic.com tunnels end at :4443 instead of the internet, so
//          the real CLI runs without ANTHROPIC_BASE_URL and every other host it tries is logged
//          as a denial

import https from 'node:https';
import net from 'node:net';
import { existsSync, readFileSync } from 'node:fs';
import { createMockAnthropic, handleMock } from './mock-anthropic.mjs';
import { createMockMcp } from './mock-mcp.mjs';
import { createSink } from './callback-sink.mjs';
import { startProxy, parseAllow } from '../egress/proxy.mjs';

const say = (o) => process.stdout.write(`${JSON.stringify({ ts: new Date().toISOString(), svc: 'mp-agent-mock', ...o })}\n`);

createMockAnthropic().listen(4010, '0.0.0.0', () => say({ listening: 'mock-anthropic', port: 4010 }));
createMockMcp().listen(4011, '0.0.0.0', () => say({ listening: 'mock-mcp', port: 4011 }));
createSink().listen(4012, '0.0.0.0', () => say({ listening: 'callback-sink', port: 4012 }));

const tlsDir = process.env.SMOKE_TLS_DIR || '/smoke-tls';
if (existsSync(`${tlsDir}/cert.pem`)) {
  https
    .createServer({ cert: readFileSync(`${tlsDir}/cert.pem`), key: readFileSync(`${tlsDir}/key.pem`) }, handleMock)
    .listen(4443, '0.0.0.0', () => say({ listening: 'mock-anthropic-tls', port: 4443 }));
  startProxy({
    port: 3129,
    allow: parseAllow(process.env.EGRESS_ALLOW || 'api.anthropic.com:443'),
    peers: [],
    // a public-looking answer for the allowlisted name; the tunnel itself ends at the TLS mock
    resolve: async () => [{ address: '192.0.32.10', family: 4 }],
    connect: () => net.connect({ host: '127.0.0.1', port: 4443 }),
  });
}

// `./mp ai-smoke up` leaves this container for the screens' checks with a deadline in
// /smoke-tls/up-until (unix seconds): past it, the stack goes away by itself
setInterval(() => {
  try {
    const until = Number(readFileSync(`${tlsDir}/up-until`, 'utf8').trim());
    if (until && Date.now() / 1000 > until) {
      say({ stopping: 'up-until passed' });
      process.exit(0);
    }
  } catch { /* no deadline: a scenario run, removed by the harness */ }
}, 30_000).unref();

for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => process.exit(0));
