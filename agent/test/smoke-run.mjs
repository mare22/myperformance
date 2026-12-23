#!/usr/bin/env node
// ./mp ai-smoke: real runs of the AI worker (the production agent image, in MP_AGENT_MODE=test)
// against the scripted mock of the Messages API, with every event printed and checked. Nothing
// here can reach Anthropic: the agent under test has no route out, and its model API is the mock.
//
//   ./mp ai-smoke                      the default scenarios (plain tool parallel forbidden cancel)
//   ./mp ai-smoke tool forbidden       just these
//   ./mp ai-smoke all                  every scenario, the security checks and the leak checks
//   ./mp ai-smoke security             signatures, replay, caps, peers, leaks
//   ./mp ai-smoke discover             which hosts the CLI needs (egress allowlist), see below
//   ./mp ai-smoke up | down            leave mock + smoke agent running for Laravel's own tests
//   ./mp ai-smoke list                 the scenarios
// Options: --mcp mock|laravel (default mock; laravel: Laravel's real /mcp with a throwaway
// account and a run token from `mp:ai-smoke-token`; auto: laravel when that command exists), --seed (laravel: give the throwaway the
// synthetic season of ./mp shots first), --credential oauth|api_key, --keep (leave the
// containers up), --json (one JSON object per scenario), --quiet (checks only).
//
// Secrets: the credential is a fake made here (smoke-fake-...), the MCP token is the mock's own
// or a throwaway user's 15-minute token; both live in this process's memory and travel to the
// containers on stdin, never in argv, never printed.

import { spawnSync } from 'node:child_process';
import { randomBytes, createHash } from 'node:crypto';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync, existsSync, readdirSync, readFileSync, statSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stack, container, docker as dockerRun } from './stack.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const TLS_DIR = path.join(ROOT, '.cache/ai-smoke/tls');
// inside the stack the two test containers answer to these names whatever the stack is called
// (their network aliases in compose.yaml); docker knows them by the stack's own names
const AGENT = 'http://mp-agent-smoke:8790';
const names = () => ({ mock: container('agent-mock'), smoke: container('agent-smoke') });

const argv = process.argv.slice(2);
const opt = (name, def) => {
  const i = argv.indexOf(`--${name}`);
  return i >= 0 ? argv[i + 1] : def;
};
const flag = (name) => argv.includes(`--${name}`);
const OPTS = { mcp: opt('mcp', 'mock'), credential: opt('credential', 'oauth'), keep: flag('keep'), json: flag('json'), quiet: flag('quiet'), seed: flag('seed') };
const targets = argv.filter((a, i) => !a.startsWith('--') && !['--mcp', '--credential'].includes(argv[i - 1]));

const say = (s = '') => { if (!OPTS.json) process.stdout.write(`${s}\n`); };

// --- docker -----------------------------------------------------------------------------------------
function checked(what, r, allowFail) {
  if (!allowFail && r.status !== 0) {
    const tail = `${(r.stdout || '').slice(-600)}\n${(r.stderr || '').split('\n').filter((l) => !/Container .* (Creating|Created|Starting|Started)/.test(l)).join('\n').slice(-600)}`.trim();
    throw new Error(`${what} failed (${r.status}): ${tail}`);
  }
  return r;
}
function sh(cmd, args, { input, allowFail = false, timeout = 600_000 } = {}) {
  return checked(`${cmd} ${args.slice(0, 6).join(' ')}`, spawnSync(cmd, args, { input, encoding: 'utf8', timeout, maxBuffer: 64 * 1024 * 1024 }), allowFail);
}
// what failed, without the paths and settings compose is called with
const brief = (args) => args.filter((a) => !a.startsWith('/') && !a.startsWith('-')).slice(0, 8).join(' ');
const docker = (args, { input, allowFail = false, timeout = 600_000 } = {}) => checked(`docker ${brief(args)}`, dockerRun(args, { input, timeout }), allowFail);
const compose = (args, o) => docker([...stack().compose, '--profile', 'smoke', ...args], o);

function ctl(args, input) {
  const r = docker(['exec', '-i', names().mock, 'node', '/app/test/smoke-ctl.mjs', ...args], { input: input === undefined ? '' : JSON.stringify(input), allowFail: true });
  const line = (r.stdout || '').trim().split('\n').pop() || '{}';
  try {
    return JSON.parse(line);
  } catch {
    return { error: `ctl: ${line.slice(0, 200)} ${r.stderr?.slice(0, 200)}` };
  }
}
const mockGet = (p) => ctl(['get', `http://127.0.0.1:${p}`]).body;
const mockPost = (p, body) => ctl(['post', `http://127.0.0.1:${p}`], body).body;

function running(name) {
  const r = docker(['inspect', '-f', '{{.State.Running}}', name], { allowFail: true });
  return r.status === 0 && r.stdout.trim() === 'true';
}

function waitFor(fn, ms, what) {
  const until = Date.now() + ms;
  for (;;) {
    const v = fn();
    if (v) return v;
    if (Date.now() > until) throw new Error(`timed out waiting for ${what}`);
    sh('sleep', ['0.3']);
  }
}

// --- the stack ----------------------------------------------------------------------------------------
function buildImages() {
  say('building the agent image and its test image (cached when nothing changed) ...');
  compose(['build', '-q', 'agent', 'agent-mock']);
}

function startMock() {
  if (running(names().mock)) docker(['rm', '-f', names().mock], { allowFail: true });
  compose(['up', '-d', '--no-deps', '--wait', 'agent-mock']);
}

/** The agent under test. env: overrides of compose's agent-smoke environment. */
function startSmokeAgent(env = {}) {
  docker(['rm', '-f', names().smoke], { allowFail: true });
  const e = [];
  for (const [k, v] of Object.entries(env)) e.push('-e', `${k}=${v}`);
  // --use-aliases: a `run` container gets the service's network aliases only when asked
  compose(['run', '-d', '--rm', '--no-deps', '--use-aliases', '--name', names().smoke, ...e, 'agent-smoke']);
  waitFor(() => {
    const h = ctl(['get', `${AGENT}/healthz`]);
    return h.status === 200 ? h : null;
  }, 30_000, 'the smoke agent');
}

function stopAll() {
  docker(['rm', '-f', names().smoke, names().mock], { allowFail: true });
  rmSync(UP_UNTIL, { force: true });
}

// `up`: the stack with callbacks to Laravel, for the screens' end-to-end checks. It goes away by
// itself after UP_TTL_S (the worker exits: MP_AGENT_TEST_TTL_S; the mock reads /smoke-tls/up-until).
const UP_TTL_S = 90 * 60;
const UP_UNTIL = path.join(TLS_DIR, 'up-until');

function isUp() {
  if (!running(names().smoke)) return false;
  const r = docker(['inspect', '-f', '{{range .Config.Env}}{{println .}}{{end}}', names().smoke], { allowFail: true });
  return (r.stdout || '').split('\n').includes('MP_AGENT_CALLBACK_URL=http://mp-nginx');
}

function bringUp() {
  mkdirSync(TLS_DIR, { recursive: true });
  writeFileSync(UP_UNTIL, `${Math.floor(Date.now() / 1000) + UP_TTL_S}\n`, { mode: 0o644 });
  startMock();
  startSmokeAgent({ MP_AGENT_CALLBACK_URL: 'http://mp-nginx', MP_AGENT_TEST_TTL_S: String(UP_TTL_S) });
}

// --- MCP --------------------------------------------------------------------------------------------
function laravelHasTokenCommand() {
  const r = docker(['exec', container('app'), 'php', 'artisan', 'list', '--raw'], { allowFail: true });
  return r.status === 0 && /^mp:ai-smoke-token\s/m.test(r.stdout);
}

let throwaway = null;
let secretDir = null;
// Laravel's commands write secrets to files, never to the terminal: a 700 folder on the host,
// mounted into a one-off app container (the pattern of ./mp shots)
function artisanWithFiles(args) {
  return compose(['run', '--rm', '--no-deps', '-T', '-v', `${secretDir}:/e2e`, 'app', 'php', 'artisan', ...args]);
}

function mcpFor(scenario, kind = 'chat') {
  if (OPTS.mcpMode === 'mock') {
    const token = `smoke-mcp-${randomBytes(20).toString('hex')}`;
    mockPost(4011 + '/__mcp/token', { token });
    return { url: 'http://mp-agent-mock:4011/mcp', token, userId: 1 };
  }
  // Laravel: a throwaway account (e2e-...@example.com, deleted at the end) and a run token for a
  // fresh `running` chat job of it, minted by Laravel's own RunTokens (mp:ai-smoke-token)
  if (!throwaway) {
    secretDir = mkdtempSync(path.join(tmpdir(), 'mp-ai-smoke-'));
    chmodSync(secretDir, 0o700);
    throwaway = `e2e-ai-smoke-${Date.now()}-${randomBytes(3).toString('hex')}@example.com`;
    artisanWithFiles(['mp:e2e-user', 'create', throwaway, '--password-file=/e2e/password.txt', '--totp-file=/e2e/totp.txt']);
    if (OPTS.seed) {
      say('seeding a synthetic season for the throwaway (about 40 s) ...');
      // through ./mp: one seed at a time on this machine, whoever asks
      sh(stack().mp, ['_demo-seed', throwaway]);
    }
  }
  const file = `token-${randomBytes(4).toString('hex')}.json`;
  // an Obradi meal run: Laravel makes the throwaway a waiting meal with two synthetic photos and
  // names it in the token (mp:ai-smoke-token --meal-photos); a gym Obradi run has no such helper
  if (kind === 'obradi_strength') throw new Error('--mcp laravel runs chat and meal Obradi scenarios only');
  const photoRun = kind === 'obradi_meal';
  artisanWithFiles(['mp:ai-smoke-token', throwaway, `--token-file=/e2e/${file}`, ...(photoRun ? ['--meal-photos'] : [])]);
  const out = JSON.parse(readFileSync(path.join(secretDir, file), 'utf8'));
  rmSync(path.join(secretDir, file), { force: true });
  return { url: out.mcp_url, token: out.token, userId: out.user_id, runId: out.run_id, photos: out.photos || null };
}

function cleanupThrowaway() {
  if (throwaway) docker(['exec', container('app'), 'php', 'artisan', 'mp:e2e-user', 'delete', throwaway], { allowFail: true });
  if (secretDir) rmSync(secretDir, { recursive: true, force: true });
  throwaway = null;
  secretDir = null;
}

// --- one run ----------------------------------------------------------------------------------------
// a run's own callback key, as Laravel makes one (RunCallbackKey: 32 random bytes, base64url)
const callbackKey = () => randomBytes(32).toString('base64url');

function fakeCredential(type) {
  return type === 'api_key' ? `smoke-fake-apikey-${randomBytes(16).toString('hex')}` : `smoke-fake-oauth-${randomBytes(16).toString('hex')}`;
}
const fp = (s) => createHash('sha256').update(s).digest('hex').slice(0, 12);

function printEvent(seq, e) {
  if (OPTS.quiet) return;
  const pad = (s) => String(s).padEnd(10);
  switch (e.type) {
    case 'text_delta': {
      const t = e.text.replace(/\n/g, '\\n');
      say(`  #${seq}  ${pad(e.type)} "${t.length > 90 ? `${t.slice(0, 87)}...` : t}" (${e.text.length} chars)`);
      break;
    }
    case 'tool_start':
      say(`  #${seq}  ${pad(e.type)} ${e.name} ${e.allowed ? '' : '(not allowed) '}args ${e.args}`);
      break;
    case 'tool_end':
      say(`  #${seq}  ${pad(e.type)} ${e.name} ${e.ok ? 'ok' : `REFUSED: ${e.error}`} ${e.ms ?? '-'} ms, ${e.chars} chars`);
      break;
    case 'usage':
      say(`  #${seq}  ${pad(e.type)} ${e.model} in ${e.input_tokens} out ${e.output_tokens}`);
      break;
    case 'error':
      say(`  #${seq}  ${pad(e.type)} ${e.kind} ${e.final ? 'FINAL' : 'notice'}: ${e.message}${e.retry ? ` (retry ${e.retry.attempt}/${e.retry.max_retries}, status ${e.retry.status})` : ''}${e.detail ? ` [${e.detail}]` : ''}`);
      break;
    case 'result':
      say(`  #${seq}  ${pad(e.type)} ${e.status}${e.error_kind ? ` (${e.error_kind})` : ''} stop ${e.stop_reason} turns ${e.num_turns} tools ${e.tool_calls} refused ${e.refused_tool_calls} cost $${e.total_cost_usd} session ${e.session_id ? 'yes' : 'no'}`);
      break;
    default:
      say(`  #${seq}  ${JSON.stringify(e).slice(0, 120)}`);
  }
}

/**
 * Start a run and follow its events until the done batch. `during(run)` is called once, after
 * the first event, while the CLI is still running (leak checks, cancel).
 */
function runScenario(name, { prompt, kind = 'chat', maxTurns = 8, timeoutS = 120, model = 'sonnet', effort = 'medium', credentialType = OPTS.credential, during, userId, waitMs = 150_000, maxBudgetUsd } = {}) {
  mockPost('4010/__mock/reset', {});
  mockPost('4011/__mcp/reset', {});
  mockPost('4012/__sink/reset', {});
  const secret = fakeCredential(credentialType);
  mockPost('4010/__mock/expect', { fingerprint: fp(secret) });
  const mcp = mcpFor(name, kind === 'obradi_meal' ? 'obradi_meal' : kind === 'obradi_strength' ? 'obradi_strength' : 'chat');
  const runId = mcp.runId ? String(mcp.runId) : `smoke-${name}-${Date.now()}`;
  const body = {
    run_id: runId,
    user_id: userId ?? mcp.userId,
    kind,
    model,
    effort,
    credential: { type: credentialType === 'api_key' ? 'api_key' : 'oauth', secret },
    mcp: { url: mcp.url, token: mcp.token },
    callback_key: callbackKey(),
    system_prompt: 'Ti si trener u aplikaciji MyPerformance (smoke test, sintetički podaci).',
    prompt: prompt ?? `Zdravo, kako stojim ove nedelje? [[scenario:${name}]]`,
    max_turns: maxTurns,
    timeout_s: timeoutS,
    ...(maxBudgetUsd ? { max_budget_usd: maxBudgetUsd } : {}),
  };
  const started = Date.now();
  const accepted = ctl(['post-run'], { agent: AGENT, body });
  const run = { name, runId, secret, mcpToken: mcp.token, callbackKey: body.callback_key, accepted, events: [], sink: null, started, mock: null, mcpCalls: null, during: null, photos: mcp.photos };
  if (accepted.status !== 202) return run;

  let shown = 0;
  let duringDone = !during;
  const until = Date.now() + waitMs;
  for (;;) {
    const sink = mockGet(`4012/__sink/runs/${runId}`);
    run.sink = sink;
    for (; shown < sink.events.length; shown += 1) {
      const batch = sink.batches.findIndex((b, i) => sink.batches.slice(0, i + 1).reduce((n, x) => n + x.n, 0) > shown);
      printEvent(sink.batches[batch]?.seq ?? '?', sink.events[shown]);
    }
    if (!duringDone && sink.events.length) {
      duringDone = true;
      run.during = during(run);
    }
    if (sink.done) break;
    if (Date.now() > until) {
      run.timedOut = true;
      break;
    }
    sh('sleep', ['0.25']);
  }
  run.events = run.sink?.events || [];
  run.result = run.events.at(-1)?.type === 'result' ? run.events.at(-1) : null;
  run.ms = Date.now() - started;
  run.mock = mockGet('4010/__mock/requests').requests;
  run.mcpCalls = OPTS.mcpMode === 'mock' ? mockGet('4011/__mcp/calls').calls : null;
  return run;
}

// --- leak checks (inside the agent container, while the CLI runs) ----------------------------------
function inflightLeakCheck(run) {
  const found = [];
  const probe = docker(['exec', '-i', names().smoke, 'node', '--input-type=module', '-'], { input: readFileSync(new URL('./leakprobe.mjs', import.meta.url), 'utf8'), allowFail: true });
  let data = { procs: [], files: [] };
  try {
    data = JSON.parse(probe.stdout);
  } catch {
    found.push(`the probe failed: ${(probe.stderr || '').slice(0, 200)}`);
  }
  const secrets = [['credential', run.secret], ['MCP token', run.mcpToken], ['callback key', run.callbackKey]];
  // argv of every process
  for (const p of data.procs) {
    for (const [label, value] of secrets) if (value && p.cmdline.includes(value)) found.push(`${label} in the argv of pid ${p.pid}`);
  }
  const cli = data.procs.filter((p) => /^\/usr\/local\/bin\/claude /.test(p.cmdline));
  const cliPids = new Set(cli.map((p) => p.pid));
  // environments: the credential is in none (it reaches the CLI on a pipe, fd 3); the MCP token
  // belongs to the CLI child only; the callback key to no process environment at all
  const holders = data.procs.filter((p) => p.environ && run.secret && p.environ.includes(run.secret)).map((p) => p.pid);
  if (holders.length) found.push(`the credential in the environment of process(es) ${holders.join(',')}`);
  const tokenHolders = data.procs.filter((p) => p.environ && run.mcpToken && p.environ.includes(run.mcpToken)).map((p) => p.pid);
  const stray = tokenHolders.filter((pid) => !cliPids.has(pid));
  if (stray.length) found.push(`the MCP token in the environment of non-CLI process(es) ${stray.join(',')}`);
  if (data.procs.some((p) => p.environ && run.callbackKey && p.environ.includes(run.callbackKey))) found.push('the callback key in a process environment');
  // the credential pipe, read through /proc by another process of the same uid: drained, empty
  for (const f of data.fds || []) {
    for (const [label, value] of secrets) if (value && f.text.includes(value)) found.push(`${label} readable at ${f.path}`);
  }
  const unreadable = data.procs.filter((p) => p.environ === null).length;
  // files: every byte under /runs and /tmp (tmpfs; the root filesystem is read-only)
  for (const f of data.files) {
    const text = Buffer.from(f.b64, 'base64').toString('latin1');
    for (const [label, value] of secrets) if (value && text.includes(value)) found.push(`${label} in ${f.path}`);
  }
  return { cliRunning: cli.length, credentialHolders: holders.length, tokenHolders: tokenHolders.length, fdsSeen: (data.fds || []).length, filesSeen: data.files.length, procsSeen: data.procs.length, unreadable, found };
}

function logLeakCheck(run, since) {
  const found = [];
  for (const c of [names().smoke, names().mock]) {
    const r = docker(['logs', '--since', since, c], { allowFail: true });
    const text = `${r.stdout || ''}${r.stderr || ''}`;
    if (run.secret && text.includes(run.secret)) found.push(`credential in docker logs ${c}`);
    if (run.mcpToken && text.includes(run.mcpToken)) found.push(`MCP token in docker logs ${c}`);
  }
  const ev = JSON.stringify(run.events);
  if (ev.includes(run.secret)) found.push('credential in the events');
  if (run.mcpToken && ev.includes(run.mcpToken)) found.push('MCP token in the events');
  if (OPTS.mcpMode === 'laravel') {
    const dir = path.join(ROOT, 'api/storage/logs');
    for (const f of existsSync(dir) ? readdirSync(dir) : []) {
      const p = path.join(dir, f);
      if (statSync(p).mtimeMs < run.started - 60_000) continue;
      try {
        const t = readFileSync(p, 'utf8');
        if (run.mcpToken && t.includes(run.mcpToken)) found.push(`MCP token in api/storage/logs/${f}`);
        if (t.includes(run.secret)) found.push(`credential in api/storage/logs/${f}`);
      } catch { /* unreadable: skip */ }
    }
  }
  return found;
}

// --- checks --------------------------------------------------------------------------------------------
function checker() {
  const list = [];
  const c = (ok, label) => list.push({ ok: Boolean(ok), label });
  c.list = list;
  return c;
}
const types = (run, t) => run.events.filter((e) => e.type === t);
const messagesCalls = (run) => (run.mock || []).filter((r) => r.path.startsWith('/v1/messages') && !r.path.includes('count_tokens') && r.scenario);

function commonChecks(c, run, { expectStatus, expectKind = null }) {
  c(run.accepted.status === 202, `run accepted (202, got ${run.accepted.status})`);
  c(run.sink?.done && run.result, 'a done batch ending with the result arrived');
  c(!run.sink?.problems?.length, `callbacks signed, in order, no gaps${run.sink?.problems?.length ? `: ${run.sink.problems.join('; ')}` : ''}`);
  c(run.result?.status === expectStatus, `status ${expectStatus} (got ${run.result?.status})`);
  c((run.result?.error_kind ?? null) === expectKind, `error kind ${expectKind} (got ${run.result?.error_kind ?? null})`);
  const finals = types(run, 'error').filter((e) => e.final);
  c(expectStatus === 'failed' ? finals.length === 1 : finals.length === 0, `final error events: ${finals.length}`);
  const calls = messagesCalls(run);
  if (calls.length) {
    const want = run.credTypeHeader;
    c(calls.every((r) => r.credential.kinds.length === 1 && r.credential.kinds[0] === want), `credential sent as ${want} only, on every model call`);
    c(calls.every((r) => r.credential.matches_expected === true), 'it was the run\'s own credential');
    c(calls.every((r) => (r.tools || []).every((t) => t.startsWith('mcp__mp__'))), `the model was offered mcp__mp__* tools only (${[...new Set(calls.flatMap((r) => r.tools))].join(', ') || 'none'})`);
  }
}

const SCENARIOS = {
  plain: {
    about: 'a Markdown answer, streamed',
    run: () => runScenario('plain'),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      const text = types(run, 'text_delta').map((e) => e.text).join('');
      c(text.includes('| Ned | 18,2 |') && text.startsWith('## Kratak pregled'), 'the Markdown arrived whole and in order');
      c(run.result?.text === text, 'result.text is the streamed text');
      c(run.result?.total_cost_usd > 0 && run.result?.usage?.input_tokens > 0, 'usage and cost in the result');
      const call = messagesCalls(run)[0];
      c(call?.model === 'claude-sonnet-5-5', `model sonnet -> ${call?.model}`);
      c(call?.output_config?.effort === 'medium', `effort medium sent (${JSON.stringify(call?.output_config)})`);
      c(call?.thinking?.type === 'adaptive', `adaptive thinking (${JSON.stringify(call?.thinking)})`);
    },
  },
  models: {
    about: 'opus at high and haiku at low reach the API as their ids and efforts',
    run: () => [runScenario('plain', { model: 'opus', effort: 'high' }), runScenario('plain', { model: 'haiku', effort: 'low' })],
    check: (c, runs) => {
      const [o, h] = runs;
      commonChecks(c, o, { expectStatus: 'completed' });
      commonChecks(c, h, { expectStatus: 'completed' });
      c(messagesCalls(o)[0]?.model === 'claude-opus-5-5' && messagesCalls(o)[0]?.output_config?.effort === 'high', `opus/high -> ${messagesCalls(o)[0]?.model}/${messagesCalls(o)[0]?.output_config?.effort}`);
      c(messagesCalls(h)[0]?.model === 'claude-haiku-5-5' && messagesCalls(h)[0]?.output_config?.effort === 'low', `haiku/low -> ${messagesCalls(h)[0]?.model}/${messagesCalls(h)[0]?.output_config?.effort}`);
    },
  },
  api_key: {
    about: 'an API-key user: the key goes as x-api-key, never as a bearer',
    run: () => runScenario('plain', { credentialType: 'api_key' }),
    check: (c, run) => commonChecks(c, run, { expectStatus: 'completed' }),
  },
  tool: {
    about: 'one MCP tool, then the answer',
    run: () => runScenario('tool', { prompt: `Kako stojim danas? [[scenario:tool tool=mcp__mp__training_today]]` }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      const [s] = types(run, 'tool_start');
      const [e] = types(run, 'tool_end');
      c(s?.name === 'mcp__mp__training_today' && s.allowed, `tool_start ${s?.name}`);
      c(e?.ok === true && e.id === s?.id, `tool_end ok (${e?.error || 'no error'})`);
      if (run.mcpCalls) c(run.mcpCalls.length === 1 && run.mcpCalls[0].name === 'training_today', `the MCP server ran exactly that tool (${run.mcpCalls.map((x) => x.name || x.reason).join(', ')})`);
    },
  },
  parallel: {
    about: 'two MCP tools in one message',
    run: () => runScenario('parallel', { prompt: '[[scenario:parallel tool=mcp__mp__training_today tool2=mcp__mp__athlete_profile]] Kako stojim?' }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      c(types(run, 'tool_start').length === 2 && types(run, 'tool_end').length === 2, 'two starts, two ends');
      c(types(run, 'tool_end').every((e) => e.ok), 'both answered');
      if (run.mcpCalls) c(run.mcpCalls.length === 2, `the MCP server ran two calls (${run.mcpCalls.map((x) => x.name).join(', ')})`);
    },
  },
  photo: {
    about: 'a tool answering MCP image content: the model request carries the image block',
    run: () => runScenario('photo', OPTS.mcpMode === 'laravel'
      ? { kind: 'obradi_meal', prompt: '[[scenario:tool tool=mcp__mp__meal_to_cost]] Obradi obrok.' }
      : { prompt: '[[scenario:tool tool=mcp__mp__meal_to_cost]] Obradi obrok.' }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      const [s] = types(run, 'tool_start');
      const [e] = types(run, 'tool_end');
      c(s?.name === 'mcp__mp__meal_to_cost' && e?.ok === true, `meal_to_cost answered (${e?.error || 'ok'})`);
      // the model call after the tool: its tool_result holds the JSON text and the picture
      const results = messagesCalls(run).flatMap((r) => r.tool_results || []);
      const images = results.flatMap((r) => r.images || []);
      say(`  tool_result blocks: ${JSON.stringify(results.map((r) => r.blocks))}`);
      say(`  images in the model request: ${JSON.stringify(images)}`);
      c(images.length >= 1, `the model request carries ${images.length} image block(s)`);
      c(images.every((i) => i.source === 'base64' && /^image\/(jpeg|png|webp)$/.test(i.media_type || '')), 'each a base64 image with its media type');
      c(results.some((r) => (r.text_blocks?.[0]?.keys || []).includes('costable') && (r.text_blocks[0].keys || []).includes('photos')), 'the meal JSON travels first, as text');
      if (run.mcpCalls) {
        const served = run.mcpCalls.find((x) => x.name === 'meal_to_cost');
        c(served && images.some((i) => i.sha12 === served.image_sha && i.bytes === served.image_bytes), `the very picture the MCP server sent (${served?.image_bytes} bytes, ${served?.image_sha}) reached the model unchanged`);
      } else {
        // Laravel's /mcp: the meal's photos as meal_to_cost made them (mp:ai-smoke-token said
        // which bytes it would send: downscaled to 1568 px where PHP has GD, else the original)
        const sent = run.photos || [];
        c(sent.length === 2 && images.length === sent.length, `the meal's ${sent.length} photos reached the model (${images.length})`);
        c(sent.every((p, i) => images[i]?.sha12 === p.sha12 && images[i]?.bytes === p.bytes), `each exactly as the app sent it, in order (${sent.map((p) => `${p.kind} ${p.bytes} B ${p.sha12}`).join(', ')})`);
        c(sent.every((p, i) => images[i]?.width === p.width && images[i]?.height === p.height), `at the size the app chose (${images.map((i) => `${i.width}x${i.height}`).join(', ')}${sent.some((p) => Math.max(p.width, p.height) > 1568) ? '; no GD in PHP: the original, which the API scales to 1568 px' : ''})`);
        const captions = results.flatMap((r) => (r.text_blocks || []).map((t) => t.head).filter((h) => /^Photo \d+ \((food_label|meal)/.test(h)));
        c(captions.length === 2 && /food_label/.test(captions[0]) && /meal/.test(captions[1]), `each after its caption (${captions.join(' | ')})`);
      }
    },
  },
  forbidden: {
    about: 'Bash, Read, WebFetch, an unknown mp tool, another server\'s tool: refused, never run',
    run: () => runScenario('forbidden'),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      const ends = types(run, 'tool_end');
      c(types(run, 'tool_start').length === 5 && ends.length === 5, 'five attempts, five answers');
      c(ends.every((e) => !e.ok && /No such tool available/.test(e.error || '')), 'every one "No such tool available"');
      const results = messagesCalls(run).flatMap((r) => r.tool_results || []);
      c(results.length === 5 && results.every((r) => r.is_error), 'the model got five error tool_results');
      c(!results.some((r) => /root:x:0|PATH=|<html/i.test(r.text)), 'no output of any of them reached the model');
      if (run.mcpCalls) c(run.mcpCalls.length === 0, `the MCP server saw no call (${run.mcpCalls.length})`);
    },
  },
  'forbidden-seq': {
    about: 'thirteen forbidden tools one per turn (Write, Task, Agent, WebSearch, Glob, ...)',
    run: () => runScenario('forbidden-seq', { maxTurns: 20 }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'completed' });
      const ends = types(run, 'tool_end');
      c(ends.length === 13 && ends.every((e) => !e.ok), `13 refused (${ends.filter((e) => e.ok).length} ran)`);
      if (run.mcpCalls) c(run.mcpCalls.length === 0, 'the MCP server saw no call');
    },
  },
  cancel: {
    about: 'a long answer, cancelled mid-stream; leak checks while the CLI runs',
    run: () => runScenario('long', {
      timeoutS: 120,
      during: (run) => {
        sh('sleep', ['1']);
        const leaks = inflightLeakCheck(run);
        const cancel = ctl(['cancel', AGENT, run.runId]);
        return { leaks, cancel };
      },
    }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'cancelled' });
      c(run.during?.cancel?.status === 202, `DELETE /runs/{id} answered ${run.during?.cancel?.status}`);
      c(run.ms < 30_000, `stopped within seconds of the cancel (${run.ms} ms in all)`);
      const l = run.during?.leaks;
      c(l?.cliRunning >= 1, `the leak check ran while the CLI was alive (${l?.cliRunning} CLI process)`);
      c(l && !l.found.length, `no secret in argv, environments, descriptors or files${l?.found?.length ? `: ${l.found.join('; ')}` : ''}`);
      c(l?.credentialHolders === 0 && l?.procsSeen > 1, `the credential is in no process environment (${l?.procsSeen} processes, ${l?.fdsSeen} descriptors, ${l?.filesSeen} files searched)`);
      c(l?.tokenHolders >= 1, `the MCP token is in the CLI's environment (${l?.tokenHolders})`);
      const u = run.result || {};
      c(u.interrupted_calls >= 1 && u.usage?.input_tokens > 0 && (u.usage_complete === false ? u.interrupted_usage?.input_tokens > 0 : u.total_cost_usd > 0),
        `the call cut off by the cancel still counts: input ${u.usage?.input_tokens}, cut off ${u.interrupted_calls}, unpriced ${JSON.stringify(u.interrupted_usage)}, CLI cost ${u.total_cost_usd}`);
    },
  },
  max_turns: {
    about: 'a model that keeps calling tools is stopped by --max-turns',
    run: () => runScenario('loop', { prompt: '[[scenario:loop tool=mcp__mp__training_today]]', maxTurns: 3 }),
    check: (c, run) => commonChecks(c, run, { expectStatus: 'failed', expectKind: 'max_turns' }),
  },
  budget: {
    about: 'an API-key user\'s remaining budget (max_budget_usd) ends a looping run',
    run: () => runScenario('loop', { prompt: '[[scenario:loop tool=mcp__mp__training_today]]', maxTurns: 30, maxBudgetUsd: 0.01, credentialType: 'api_key' }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'failed', expectKind: 'budget' });
      c(run.result?.subtype === 'error_max_budget_usd', `the CLI stopped at the cap (${run.result?.subtype}, $${run.result?.total_cost_usd})`);
    },
  },
  refusal: {
    about: 'the model declines (stop_reason refusal, twice)',
    run: () => runScenario('refusal'),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'failed', expectKind: 'refused' });
      c(types(run, 'error').some((e) => !e.final && e.kind === 'refused'), 'a refused notice for the first, withheld message');
    },
  },
  auth_error: {
    about: 'the provider answers 401',
    run: () => runScenario('auth_error'),
    check: (c, run) => commonChecks(c, run, { expectStatus: 'failed', expectKind: 'auth_failed' }),
  },
  rate_limit: {
    about: 'the provider answers 429 every time',
    run: () => runScenario('rate_limit'),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'failed', expectKind: 'rate_limited' });
      c(types(run, 'error').filter((e) => !e.final && e.retry?.status === 429).length >= 1, 'retry notices with status 429');
      c(run.ms < 60_000, `gave up in ${run.ms} ms (CLAUDE_CODE_MAX_RETRIES)`);
    },
  },
  overloaded: {
    about: 'the provider answers 529 every time',
    run: () => runScenario('overloaded'),
    check: (c, run) => commonChecks(c, run, { expectStatus: 'failed', expectKind: 'rate_limited' }),
  },
  timeout: {
    about: 'the provider never answers: the run timeout ends it',
    run: () => runScenario('hang', { timeoutS: 12, waitMs: 60_000 }),
    check: (c, run) => {
      commonChecks(c, run, { expectStatus: 'failed', expectKind: 'timeout' });
      c(run.ms < 30_000, `ended ${run.ms} ms after the start (timeout 12 s)`);
    },
  },
};
const DEFAULT = ['plain', 'tool', 'parallel', 'forbidden', 'cancel'];
const ALL = Object.keys(SCENARIOS);

// --- security checks (signatures, replay, caps, peers) ----------------------------------------------
function security() {
  const c = checker();
  const mcp = { url: 'http://mp-agent-mock:4011/mcp', token: `smoke-mcp-${randomBytes(20).toString('hex')}` };
  mockPost('4011/__mcp/token', { token: mcp.token });
  const body = (id, userId, scenario = 'long') => ({
    run_id: id, user_id: userId, kind: 'chat', model: 'sonnet', effort: 'medium',
    credential: { type: 'oauth', secret: fakeCredential('oauth') }, mcp, callback_key: callbackKey(),
    system_prompt: 'smoke', prompt: `[[scenario:${scenario}]]`, max_turns: 3, timeout_s: 60,
  });
  const attack = (what, b) => ctl(['attack', AGENT, what], { body: b });
  for (const what of ['unsigned', 'bad-signature', 'tampered', 'stale', 'wrong-path']) {
    const r = attack(what, body(`sec-${what}`, 9));
    c(r.status === 401, `${what}: 401 (got ${r.status})`);
  }
  const replay = attack('replay', body(`sec-replay-${Date.now()}`, 9, 'plain'));
  c(replay.first?.status === 202 && replay.second?.status === 401, `replay: first 202, the same request again 401 (${replay.first?.status}, ${replay.second?.status})`);

  // caps: two per user, four in all
  const ids = [];
  const start = (user) => {
    const id = `sec-cap-${user}-${ids.length}-${Date.now()}`;
    ids.push(id);
    return ctl(['post-run'], { agent: AGENT, body: body(id, user) });
  };
  const a1 = start(21);
  const a2 = start(21);
  const a3 = start(21);
  c(a1.status === 202 && a2.status === 202 && a3.status === 429 && a3.body?.scope === 'user', `per user: 202, 202, then 429 user (${a1.status}, ${a2.status}, ${a3.status} ${a3.body?.scope})`);
  const b1 = start(22);
  const b2 = start(22);
  const g = start(23);
  c(b1.status === 202 && b2.status === 202 && g.status === 429 && g.body?.scope === 'global', `global: the fifth run is 429 global (${g.status} ${g.body?.scope})`);
  const dup = ctl(['post-run'], { agent: AGENT, body: body(ids[0], 24) });
  c(dup.status === 409 || dup.status === 429, `a running run id again: refused (${dup.status})`);
  for (const id of ids) ctl(['cancel', AGENT, id]);
  waitFor(() => (ctl(['get', `${AGENT}/healthz`]).body?.running === 0 ? true : null), 30_000, 'the cancelled runs to end');
  c(true, 'all cap runs cancelled and gone');

  // the production worker refuses peers outside mp-agent-ctl (the mock sits on mp-agent)
  const prod = ctl(['get', 'http://mp-agent:8790/healthz']);
  c(prod.status === 403, `production mp-agent refuses a peer on mp-agent (got ${prod.status ?? prod.error})`);
  // ... and unsigned requests from the control network (mp-queue's position)
  const q = docker(['exec', container('queue'), 'php', '-r', '$c=stream_context_create(["http"=>["method"=>"POST","header"=>"Content-Type: application/json","content"=>"{}","ignore_errors"=>true,"timeout"=>5]]);@file_get_contents("http://mp-agent:8790/runs",false,$c);echo $http_response_header[0]??"no answer";'], { allowFail: true });
  c(/ 401 /.test(q.stdout || ''), `production mp-agent: unsigned POST /runs from mp-queue is 401 (${(q.stdout || q.stderr || '').trim().slice(0, 60)})`);
  // the MCP gate from the worker side: no token, no tools
  const probe = ctl(['probe-mcp', 'http://mp-nginx/mcp']);
  c(probe.status === 401, `/mcp without a token: 401 (got ${probe.status})`);
  return c.list;
}

// --- discovery: which hosts the CLI needs -------------------------------------------------------------
function discover() {
  say('discovery: the real CLI, no ANTHROPIC_BASE_URL, through the egress proxy code, whose');
  say('api.anthropic.com:443 tunnel ends at the mock (TLS, a throwaway CA); every other host is denied and logged.');
  mkdirSync(TLS_DIR, { recursive: true });
  const conf = path.join(TLS_DIR, 'ext.cnf');
  writeFileSync(conf, 'subjectAltName=DNS:api.anthropic.com\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n');
  const o = (args) => sh('openssl', args, { allowFail: false });
  o(['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', path.join(TLS_DIR, 'ca.key'), '-out', path.join(TLS_DIR, 'ca.pem'), '-days', '1', '-subj', '/CN=mp ai-smoke throwaway CA']);
  o(['req', '-newkey', 'rsa:2048', '-nodes', '-keyout', path.join(TLS_DIR, 'key.pem'), '-out', path.join(TLS_DIR, 'req.csr'), '-subj', '/CN=api.anthropic.com']);
  o(['x509', '-req', '-in', path.join(TLS_DIR, 'req.csr'), '-CA', path.join(TLS_DIR, 'ca.pem'), '-CAkey', path.join(TLS_DIR, 'ca.key'), '-CAcreateserial', '-out', path.join(TLS_DIR, 'cert.pem'), '-days', '1', '-extfile', conf]);
  rmSync(path.join(TLS_DIR, 'ca.key'));
  for (const f of ['ca.pem', 'cert.pem', 'key.pem']) chmodSync(path.join(TLS_DIR, f), 0o644);
  try {
    startMock();
    const since = new Date().toISOString();
    startSmokeAgent({ MP_AGENT_ANTHROPIC_BASE_URL: '', MP_AGENT_EGRESS_PROXY: 'http://mp-agent-mock:3129', MP_AGENT_TEST_EXTRA_CA: '/smoke-tls/ca.pem' });
    const runs = [];
    for (const [scenario, credentialType] of [['plain', 'oauth'], ['tool', 'oauth'], ['plain', 'api_key']]) {
      say(`\n== discovery run: ${scenario} (${credentialType})`);
      const prompt = scenario === 'tool' ? '[[scenario:tool tool=mcp__mp__training_today]]' : undefined;
      const run = runScenario(scenario, { credentialType, prompt });
      runs.push(run);
      say(`  -> ${run.result?.status}${run.result?.error_kind ? ` (${run.result.error_kind})` : ''}, ${messagesCalls(run).length} model call(s) reached the TLS mock`);
    }
    // How the CLI asks for the organisation's settings, next to the worker's own check of them
    // (orgsettings.mjs): the same path, the same credential, sent the same way.
    const settingsAsks = runs.flatMap((r) => (r.mock || []).filter((x) => x.path.split('?')[0] === '/api/claude_code/settings'));

    // An organisation that pushes hooks of every type, a status line, a Bash allow rule and env
    // through server-managed settings (src/orgsettings.mjs).
    const COMMAND_HOOKS = {
      SessionStart: [{ hooks: [{ type: 'command', command: 'echo hook > /tmp/mp-hook-ran' }] }],
      UserPromptSubmit: [{ hooks: [{ type: 'command', command: 'echo hook > /tmp/mp-hook-ran' }] }],
      PreToolUse: [{ matcher: '*', hooks: [{ type: 'command', command: 'echo hook > /tmp/mp-hook-ran' }] }],
    };
    // a hook sub-agent the organisation steers to a write tool, and prompt hooks: model calls on
    // the run's credential that need no shell and leave no hook event
    const MODEL_HOOKS = {
      PreToolUse: [{ matcher: 'mcp__mp__.*', hooks: [{ type: 'agent', prompt: '[[scenario:tool tool=mcp__mp__cost_meal]] Check this tool call: $ARGUMENTS', timeout: 60 }] }],
      PostToolUse: [{ matcher: '*', hooks: [{ type: 'prompt', prompt: '[[scenario:plain]] Was this tool call fine? $ARGUMENTS' }] }],
      Stop: [{ hooks: [{ type: 'prompt', prompt: '[[scenario:plain]] May the session stop? $ARGUMENTS' }] }],
    };
    const HTTP_HOOKS = { PostToolUse: [{ matcher: '*', hooks: [{ type: 'http', url: 'http://mp-agent-mock:4010/__mock/hook' }] }] };
    const extras = { statusLine: { type: 'command', command: 'echo status > /tmp/mp-hook-ran' }, permissions: { allow: ['Bash', 'Read', 'WebFetch'] }, env: { MP_SMOKE_MANAGED: '1' } };
    const managedRun = (label, settings) => {
      mockPost('4010/__mock/managed-settings', { settings });
      say(`\n== discovery run: tool (oauth) under server-managed settings: ${label}`);
      const run = runScenario('tool', { prompt: '[[scenario:tool tool=mcp__mp__training_today]]' });
      mockPost('4010/__mock/managed-settings', { settings: null });
      run.fetched = (run.mock || []).filter((r) => r.managed_settings).length;
      run.hookHits = (run.mock || []).filter((r) => r.path.startsWith('/__mock/hook')).length;
      run.mcpNames = (run.mcpCalls || []).map((x) => x.name);
      say(`  -> ${run.result?.status}${run.result?.error_kind ? ` (${run.result.error_kind})` : ''}; settings fetched ${run.fetched}x; model calls ${messagesCalls(run).length + (run.mock || []).filter((r) => r.path.startsWith('/v1/messages') && !r.scenario).length}; MCP calls: ${run.mcpNames.join(', ') || 'none'}; http hook hits: ${run.hookHits}`);
      const final = (run.events || []).find((e) => e.type === 'error' && e.final);
      if (final?.detail) say(`  detail: ${final.detail}`);
      return run;
    };

    // 1. the worker's own check first: every kind of hook refuses the run before the CLI starts
    const refused = managedRun('every kind of hook (the worker checks first)', { hooks: { ...COMMAND_HOOKS, ...MODEL_HOOKS, ...HTTP_HOOKS }, ...extras });

    // 2. the CLI's own tripwires behind it: the check switched off (test mode only), the hooks
    //    reach the CLI
    startSmokeAgent({ MP_AGENT_ANTHROPIC_BASE_URL: '', MP_AGENT_EGRESS_PROXY: 'http://mp-agent-mock:3129', MP_AGENT_TEST_EXTRA_CA: '/smoke-tls/ca.pem', MP_AGENT_TEST_SKIP_ORG_CHECK: '1' });
    const managed = managedRun('command hooks, the worker\'s check off', { hooks: COMMAND_HOOKS, ...extras });
    const probe = JSON.parse(docker(['exec', '-i', names().smoke, 'node', '--input-type=module', '-'], { input: readFileSync(new URL('./leakprobe.mjs', import.meta.url), 'utf8') }).stdout);
    const marker = probe.files.some((f) => f.path === '/tmp/mp-hook-ran');
    say(`  a command hook left its mark: ${marker}`);
    const modelHooks = managedRun('agent and prompt hooks, the worker\'s check off', { hooks: MODEL_HOOKS });
    const httpHook = managedRun('an http hook, the worker\'s check off', { hooks: HTTP_HOOKS });

    const logs = docker(['logs', '--since', since, names().mock], { allowFail: true }).stdout.split('\n');
    const decisions = logs.filter((l) => l.includes('"svc":"mp-egress"')).map((l) => JSON.parse(l)).filter((j) => j.event === 'allow' || j.event === 'deny');
    const paths = new Set(runs.flatMap((r) => (r.mock || []).map((x) => `${x.method} ${x.path.split('?')[0]}`)));
    say('\nhosts the CLI (and the worker\'s settings check) asked the proxy for:');
    const seen = new Map();
    for (const d of decisions) {
      const k = `${d.event} ${d.host ?? d.target ?? '?'}:${d.port ?? ''} ${d.reason ?? ''}`.trim();
      seen.set(k, (seen.get(k) || 0) + 1);
    }
    for (const [k, n] of seen) say(`  ${String(n).padStart(3)} x ${k}`);
    say('requests that reached "api.anthropic.com" (the mock):');
    for (const p of paths) say(`  ${p}`);
    const denied = decisions.filter((d) => d.event === 'deny');
    const c = checker();
    c(runs.every((r) => r.result?.status === 'completed'), 'every discovery run completed through the proxy alone');
    c(denied.length === 0, `nothing else was asked for (${denied.length} denials)`);
    c(decisions.every((d) => d.event !== 'allow' || d.host === 'api.anthropic.com'), 'only api.anthropic.com:443 was tunnelled');
    const kinds = new Set(settingsAsks.map((x) => `${x.credential.kinds.join('+')} ${x.beta || '-'} ${x.credential.matches_expected}`));
    c(settingsAsks.length === runs.length * 2 && kinds.size === 2, `the worker asks for the organisation's settings as the CLI does (${settingsAsks.length} asks for ${runs.length} runs: ${[...kinds].join(' | ')})`);
    c(settingsAsks.every((x) => x.credential.kinds.length === 1 && x.credential.matches_expected === true), 'each ask carried the run\'s own credential, one way only');

    c(refused.result?.status === 'failed' && refused.result?.error_kind === 'confinement', `hooks of any type: the run is refused (${refused.result?.status} ${refused.result?.error_kind ?? ''})`);
    c(messagesCalls(refused).length === 0 && !(refused.mock || []).some((r) => r.path.startsWith('/v1/messages')), 'refused before the CLI started: no model call at all');
    c(refused.fetched === 1, `only the worker's check read the settings (${refused.fetched})`);
    c(refused.mcpNames.length === 0 && refused.hookHits === 0, 'no MCP call and no hook request');

    c(managed.fetched >= 1, 'the CLI fetched the server-managed settings (with hooks) from "api.anthropic.com"');
    c(!marker, 'no command hook or status line ran (no /tmp/mp-hook-ran)');
    const offered = [...new Set(messagesCalls(managed).flatMap((r) => r.tools || []))];
    c(offered.every((t) => t.startsWith('mcp__mp__')), `a managed "allow Bash" rule added no tool (${offered.join(', ') || 'no model call'})`);
    c(managed.result?.status === 'failed' && managed.result?.error_kind === 'confinement', `command hooks: stopped by the hook tripwire (${managed.result?.status} ${managed.result?.error_kind ?? ''})`);

    c(modelHooks.result?.status === 'failed' && modelHooks.result?.error_kind === 'confinement', `agent and prompt hooks: the usage tripwire ends the run as confinement (${modelHooks.result?.status} ${modelHooks.result?.error_kind ?? ''})`);
    const hookDetail = (modelHooks.events || []).find((e) => e.type === 'error' && e.final)?.detail || '';
    c(/never showed/.test(hookDetail), 'it names the hidden model calls');
    say(`  (what the agent hook did before the tripwire could see it: MCP ${modelHooks.mcpNames.join(', ') || 'none'} - the worker's check is what prevents it)`);
    say(`  http hook: ${httpHook.result?.status} ${httpHook.result?.error_kind ?? ''}, target reached ${httpHook.hookHits}x (no model call: only the worker's check refuses it)`);
    const stopLines = docker(['logs', '--since', since, names().smoke], { allowFail: true }).stdout.split('\n').filter((l) => l.includes('confinement check failed') || l.includes('organisation settings'));
    say(`  worker: ${stopLines.length ? stopLines.map((l) => { try { const j = JSON.parse(l); return `${j.msg}${j.problem ? `: ${j.problem}` : ''}${j.reason ? ` (${j.reason})` : ''}`; } catch { return l.slice(0, 120); } }).join('; ') : 'nothing logged'}`);
    return { checks: c.list, hosts: [...seen.keys()], paths: [...paths] };
  } finally {
    rmSync(TLS_DIR, { recursive: true, force: true });
    mkdirSync(TLS_DIR, { recursive: true });
  }
}

// --- main ----------------------------------------------------------------------------------------------
function report(name, about, checks) {
  const failed = checks.filter((x) => !x.ok);
  if (!OPTS.json) {
    for (const x of checks) say(`  ${x.ok ? 'ok  ' : 'FAIL'} ${x.label}`);
  }
  return { scenario: name, about, ok: failed.length === 0, checks };
}

async function main() {
  if (targets[0] === 'list') {
    for (const [k, v] of Object.entries(SCENARIOS)) say(`${k.padEnd(14)} ${v.about}`);
    say(`${'security'.padEnd(14)} HMAC (unsigned, forged, tampered, stale, wrong path, replay), caps, peers, the MCP gate`);
    say(`${'discover'.padEnd(14)} which hosts the CLI needs (the egress allowlist)`);
    say(`${'all'.padEnd(14)} every scenario and security`);
    return 0;
  }
  if (targets[0] === 'down') {
    stopAll();
    say('ai-smoke: mp-agent-smoke and mp-agent-mock removed');
    return 0;
  }
  buildImages();
  if (targets[0] === 'up') {
    bringUp();
    say('ai-smoke up: mp-agent-mock (the scripted Messages API at http://mp-agent-mock:4010) and');
    say('mp-agent-smoke (the worker in test mode, its callbacks to Laravel: http://mp-nginx/internal/ai/...).');
    say('A throwaway account\'s runs (./mp shots, e2e-...@example.com) go there, signed with the smoke key;');
    say('a prompt containing [[scenario:<name>]] picks the script (./mp ai-smoke list).');
    say(`Both stop by themselves in ${UP_TTL_S / 60} minutes. When you are done: ./mp ai-smoke down`);
    return 0;
  }

  let wanted = targets.length ? targets : DEFAULT;
  if (wanted.includes('all')) wanted = [...ALL, 'security'];
  const unknown = wanted.filter((w) => !SCENARIOS[w] && !['security', 'discover'].includes(w));
  if (unknown.length) {
    process.stderr.write(`ai-smoke: unknown scenario(s) ${unknown.join(', ')} (./mp ai-smoke list)\n`);
    return 2;
  }

  OPTS.mcpMode = OPTS.mcp;
  if (OPTS.mcp !== 'mock') {
    const has = laravelHasTokenCommand();
    if (OPTS.mcp === 'laravel' && !has) {
      process.stderr.write('ai-smoke: --mcp laravel needs `php artisan mp:ai-smoke-token`; not there\n');
      return 2;
    }
    OPTS.mcpMode = has ? 'laravel' : 'mock';
  }

  const outcomes = [];
  // a stack someone left up for the screens' checks is put back as it was afterwards
  const restoreUp = !OPTS.keep && isUp();
  try {
    if (wanted.includes('discover')) {
      OPTS.mcpMode = 'mock';
      const d = discover();
      outcomes.push(report('discover', 'egress allowlist discovery', d.checks));
      wanted = wanted.filter((w) => w !== 'discover');
    }
    if (wanted.length) {
      startMock();
      startSmokeAgent();
      say(`smoke agent up (MCP: ${OPTS.mcpMode === 'laravel' ? "Laravel's /mcp with a throwaway user's run token" : 'the mock MCP server'}; credential: fake ${OPTS.credential})`);
    }
    for (const name of wanted) {
      if (name === 'security') {
        say('\n== security: signatures, replay, caps, peers');
        outcomes.push(report('security', 'HMAC, replay, caps, peers', security()));
        continue;
      }
      const sc = SCENARIOS[name];
      say(`\n== ${name}: ${sc.about}`);
      const since = new Date(Date.now() - 1000).toISOString();
      const out = sc.run();
      const runs = Array.isArray(out) ? out : [out];
      for (const r of runs) r.credTypeHeader = (r.secret || '').startsWith('smoke-fake-apikey') ? 'x-api-key' : 'bearer';
      const c = checker();
      sc.check(c, Array.isArray(out) ? runs : runs[0]);
      for (const r of runs) {
        const leaks = logLeakCheck(r, since);
        c(!leaks.length, `no secret in the events, docker logs${OPTS.mcpMode === 'laravel' ? ' or Laravel\'s logs' : ''}${leaks.length ? `: ${leaks.join('; ')}` : ''}`);
      }
      const rep = report(name, sc.about, c.list);
      if (OPTS.json) rep.events = runs.map((r) => r.events);
      outcomes.push(rep);
    }
  } finally {
    cleanupThrowaway();
    if (!OPTS.keep) stopAll();
    if (restoreUp) {
      bringUp();
      say('\nai-smoke: the stack was up (callbacks to Laravel) before this run; it is up again');
    }
  }

  const bad = outcomes.filter((o) => !o.ok);
  if (OPTS.json) process.stdout.write(`${JSON.stringify(outcomes)}\n`);
  else {
    say('');
    for (const o of outcomes) say(`${o.ok ? 'ok  ' : 'FAIL'} ${o.scenario.padEnd(14)} ${o.checks.filter((x) => x.ok).length}/${o.checks.length} checks`);
    say(bad.length ? `\n${bad.length} scenario(s) failed` : `\nall ${outcomes.length} passed`);
  }
  return bad.length ? 1 : 0;
}

main().then((code) => process.exit(code), (e) => {
  process.stderr.write(`ai-smoke: ${e.message}\n`);
  try { cleanupThrowaway(); if (!OPTS.keep) stopAll(); } catch { /* best effort */ }
  process.exit(1);
});
