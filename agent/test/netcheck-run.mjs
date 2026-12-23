#!/usr/bin/env node
// ./mp ai-netcheck: what the AI worker can reach, checked from inside it (test/netcheck.mjs, piped
// in: the production image holds no test code). Also prints the last denials of the egress proxy.
//   ./mp ai-netcheck [--container <name>] [--json]

import { readFileSync } from 'node:fs';
import { container, docker, network, stack } from './stack.mjs';

const args = process.argv.slice(2);
const json = args.includes('--json');
const ci = args.indexOf('--container');
const target = ci >= 0 ? args[ci + 1] : container('agent');
const out = (...a) => {
  const r = docker(a);
  if (r.status !== 0) throw new Error(r.stderr || `docker ${a[0]} failed`);
  return r.stdout;
};

// What the worker must not reach, under every name it could try: the service's name, its
// container's, and the app's alias.
const names = [];
for (const [service, port] of [['postgres', 5432], ['redis', 6379], ['redis-sessions', 6379], ['app', 9000], ['scheduler', 9000]]) {
  for (const name of new Set([service, container(service), ...(service === 'app' ? ['mp-app'] : [])])) names.push([name, port]);
}

// ... and by address, not only by name
const ips = {};
for (const [service, net, port] of [['postgres', 'mp-data', 5432], ['redis', 'mp-data', 6379], ['app', 'mp', 9000], ['app', 'mp-data', 9000]]) {
  try {
    const ip = out('inspect', container(service), '--format', `{{(index .NetworkSettings.Networks "${network(net)}").IPAddress}}`).trim();
    if (ip) ips[`${container(service)} on ${network(net)}`] = `${ip}:${port}`;
  } catch { /* not running */ }
}

// This machine, as containers see it: the gateway address of every Docker network that has one
// (the worker's own three have none), and where the site is published.
const host = [['127.0.0.1', 22]];
try {
  const ids = out('network', 'ls', '-q').trim().split('\n').filter(Boolean);
  const gateways = out('network', 'inspect', ...ids, '--format', '{{range .IPAM.Config}}{{.Gateway}} {{end}}').split(/\s+/).filter((g) => /^\d+\.\d+\.\d+\.\d+$/.test(g));
  const sitePort = Number((out('port', container('nginx'), '80/tcp').trim().split('\n')[0] || '').split(':').pop());
  for (const g of new Set(gateways)) {
    host.push([g, 22]);
    if (sitePort) host.push([g, sitePort]);
  }
} catch { /* no gateways to try: the route check still stands */ }

const checks = { names, ips, host, queue: container('queue') };
const script = readFileSync(new URL('./netcheck.mjs', import.meta.url), 'utf8');
const r = docker(['exec', '-i', '-e', `NETCHECK=${JSON.stringify(checks)}`, target, 'node', '--input-type=module', '-'], { input: script });
if (r.error || (r.status !== 0 && r.status !== 1)) {
  process.stderr.write(`netcheck: could not run in ${target}: ${r.stderr || r.error}\n`);
  process.exit(2);
}
const rows = r.stdout.trim().split('\n').filter(Boolean).map((l) => JSON.parse(l));
if (json) {
  process.stdout.write(`${JSON.stringify(rows)}\n`);
} else {
  for (const row of rows) {
    if (row.summary) continue;
    process.stdout.write(`${row.ok ? 'ok  ' : 'FAIL'}  ${row.check.padEnd(64)} want ${String(row.want).padEnd(18)} got ${row.got}\n`);
  }
  const s = rows.find((x) => x.summary);
  process.stdout.write(`\n${s.checks} checks, ${s.failed} failed (inside ${target}, stack ${stack().name})\n`);
  const denials = docker(['logs', '--since', '2m', container('egress')]).stdout.split('\n').filter((l) => l.includes('"deny"')).slice(-12);
  process.stdout.write(`\negress proxy denials in the last 2 minutes (${denials.length}):\n${denials.join('\n')}\n`);
}
process.exit(rows.find((x) => x.summary)?.failed ? 1 : 0);
