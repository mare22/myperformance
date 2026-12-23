import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync, chmodSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { buildArgs, buildEnv, Run, DISALLOWED_TOOLS } from '../../src/runner.mjs';

const SECRET = 'smoke-fake-oauth-' + 'f'.repeat(32);
const TOKEN = 'mpr_' + 'T'.repeat(43);
const run = (over = {}) => ({
  runId: '1', userId: 1, kind: 'chat', model: 'sonnet', effort: 'medium', maxTurns: 10, timeoutS: 30, maxBudgetUsd: null,
  credential: { type: 'oauth', secret: SECRET }, mcp: { url: 'http://mp-nginx/mcp', token: TOKEN },
  systemPrompt: 'Ti si trener.', prompt: 'Zdravo', ...over,
});
const files = { home: '/runs/x/home', tmp: '/runs/x/tmp', work: '/runs/x/work', systemPrompt: '/runs/x/system-prompt.txt' };
// skipOrgCheck: these runs use a fake CLI; the organisation check has its own tests (orgsettings)
const cfg = { cliMaxRetries: 3, egressProxy: 'http://mp-egress:3128', noProxy: 'mp-nginx', anthropicBaseUrl: '', extraCa: '', skipOrgCheck: true };
const flag = (args, name) => args[args.indexOf(name) + 1];

test('argv: confined, and holds no secret', () => {
  const args = buildArgs(run(), files);
  const joined = args.join(' ');
  assert.ok(!joined.includes(SECRET));
  assert.ok(!joined.includes(TOKEN));
  assert.equal(flag(args, '--tools'), '');
  assert.equal(flag(args, '--allowedTools'), 'mcp__mp');
  assert.equal(flag(args, '--permission-mode'), 'dontAsk');
  assert.equal(flag(args, '--permission-prompts'), 'none');
  assert.equal(flag(args, '--setting-sources'), '');
  assert.equal(flag(args, '--output-format'), 'stream-json');
  assert.equal(flag(args, '--model'), 'sonnet');
  assert.equal(flag(args, '--effort'), 'medium');
  assert.equal(flag(args, '--max-turns'), '10');
  for (const f of ['--strict-mcp-config', '--restricted', '--disable-slash-commands', '--no-session-persistence', '-p', '--verbose', '--include-partial-messages', '--include-hook-events']) {
    assert.ok(args.includes(f), f);
  }
  const disallowed = flag(args, '--disallowedTools').split(',');
  for (const t of ['Bash', 'Read', 'Write', 'Edit', 'Glob', 'Grep', 'WebFetch', 'WebSearch', 'Task', 'Agent', 'NotebookEdit', 'TodoWrite']) {
    assert.ok(disallowed.includes(t), t);
  }
  assert.deepEqual(disallowed, DISALLOWED_TOOLS);
  const mcp = JSON.parse(flag(args, '--mcp-config'));
  assert.deepEqual(Object.keys(mcp.mcpServers), ['mp']);
  assert.equal(mcp.mcpServers.mp.type, 'http');
  assert.equal(mcp.mcpServers.mp.headers.Authorization, 'Bearer ${MP_MCP_TOKEN}');
  assert.equal(flag(args, '--system-prompt-file'), files.systemPrompt);
  assert.ok(!args.includes('--max-budget-usd'));
  assert.equal(flag(buildArgs(run({ maxBudgetUsd: 0.5 }), files), '--max-budget-usd'), '0.50');
});

test('env: built from nothing, the credential only by descriptor', () => {
  process.env.MP_AGENT_SHOULD_NOT_LEAK = 'x';
  const env = buildEnv(run(), files, cfg);
  assert.equal(env.MP_AGENT_SHOULD_NOT_LEAK, undefined);
  // the secret itself is in no variable (/proc/<pid>/environ): it arrives on fd 3
  assert.ok(!Object.values(env).some((v) => String(v).includes(SECRET)));
  assert.equal(env.CLAUDE_CODE_OAUTH_TOKEN, undefined);
  assert.equal(env.CLAUDE_CODE_OAUTH_TOKEN_FILE_DESCRIPTOR, '3');
  assert.equal(env.CLAUDE_CODE_API_KEY_FILE_DESCRIPTOR, undefined);
  assert.equal(env.ANTHROPIC_API_KEY, undefined);
  assert.equal(env.DISABLE_AUTO_COMPACT, '1');
  assert.equal(env.MP_MCP_TOKEN, TOKEN);
  assert.equal(env.HOME, files.home);
  assert.equal(env.TMPDIR, files.tmp);
  assert.equal(env.HTTPS_PROXY, 'http://mp-egress:3128');
  assert.equal(env.NO_PROXY, 'mp-nginx');
  assert.equal(env.ANTHROPIC_BASE_URL, undefined);
  assert.equal(env.DISABLE_TELEMETRY, '1');
  assert.equal(env.CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC, '1');
  assert.equal(env.ENABLE_CLAUDEAI_MCP_SERVERS, 'false');
  assert.equal(env.CLAUDE_CODE_DISABLE_CLAUDE_MDS, '1');
  assert.equal(env.CLAUDE_CODE_EFFORT_LEVEL, undefined, 'would override --effort');
  const api = buildEnv(run({ credential: { type: 'api_key', secret: SECRET } }), files, cfg);
  assert.equal(api.CLAUDE_CODE_API_KEY_FILE_DESCRIPTOR, '3');
  assert.equal(api.CLAUDE_CODE_OAUTH_TOKEN_FILE_DESCRIPTOR, undefined);
  assert.equal(api.ANTHROPIC_API_KEY, undefined);
  assert.equal(api.CLAUDE_CODE_OAUTH_TOKEN, undefined);
  assert.ok(!Object.values(api).some((v) => String(v).includes(SECRET)));
  const testMode = buildEnv(run(), files, { ...cfg, anthropicBaseUrl: 'http://mp-agent-mock:4010', egressProxy: '' });
  assert.equal(testMode.ANTHROPIC_BASE_URL, 'http://mp-agent-mock:4010');
  assert.equal(testMode.HTTPS_PROXY, undefined);
  delete process.env.MP_AGENT_SHOULD_NOT_LEAK;
});

// A fake CLI: a shell script that prints recorded stream-json, so Run is tested end to end
// (spawn, stdin, line parsing, timeout, cancel, cleanup) without the real binary.
function fakeCli(dir, script) {
  const bin = path.join(dir, 'claude');
  writeFileSync(bin, `#!/bin/sh\n${script}\n`);
  chmodSync(bin, 0o755);
  return bin;
}

function runWith(script, over = {}) {
  const dir = mkdtempSync(path.join(tmpdir(), 'runner-'));
  const runsRoot = path.join(dir, 'runs');
  const events = [];
  const r = new Run(run(over), { ...cfg, claudeBin: fakeCli(dir, script), runsRoot }, (e) => events.push(e));
  return { r, events, runsRoot };
}

const INIT = '{"type":"system","subtype":"init","session_id":"s1","tools":["mcp__mp__a"],"permissionMode":"dontAsk","mcp_servers":[{"name":"mp","status":"connected"}],"model":"claude-sonnet-5-5"}';
const RESULT = '{"type":"result","subtype":"success","is_error":false,"stop_reason":"end_turn","session_id":"s1","num_turns":1,"total_cost_usd":0.001,"usage":{"input_tokens":5,"output_tokens":2}}';

test('a run: credential on fd 3, prompt on stdin, events out, run directory removed', async () => {
  const { r, events, runsRoot } = runWith(`read -r cred <&3; [ "$cred" = "${SECRET}" ] || exit 4
[ -z "$(env | grep -F "${SECRET}")" ] || exit 5
cat > "$TMPDIR/prompt"; [ "$(cat "$TMPDIR/prompt")" = "Zdravo" ] || exit 3
echo '${INIT}'
echo '{"type":"stream_event","event":{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Ćao"}}}'
echo '${RESULT}'`);
  const result = await r.start();
  assert.equal(result.status, 'completed');
  assert.deepEqual(events.map((e) => e.type), ['text_delta', 'result']);
  assert.deepEqual(readdirSync(runsRoot), []);
});

test('the confinement check stops a run whose CLI offers other tools', async () => {
  const bad = INIT.replace('["mcp__mp__a"]', '["mcp__mp__a","Bash"]');
  const { r } = runWith(`echo '${bad}'; sleep 20; echo '${RESULT}'`);
  const started = Date.now();
  const result = await r.start();
  assert.equal(result.status, 'failed');
  assert.equal(result.error_kind, 'confinement');
  assert.ok(Date.now() - started < 8000);
});

test('timeout and cancel stop the process group', async () => {
  const slow = `echo '${INIT}'; trap '' INT; sleep 30`;
  const t = runWith(slow, { timeoutS: 1 });
  const tr = await t.r.start();
  assert.equal(tr.error_kind, 'timeout');

  const c = runWith(`echo '${INIT}'; sleep 30`);
  const p = c.r.start();
  await new Promise((res) => setTimeout(res, 300));
  assert.equal(c.r.cancel(), true);
  const cr = await p;
  assert.equal(cr.status, 'cancelled');
  assert.equal(c.r.cancel(), false);
});

test('a CLI that dies without a result is an internal failure', async () => {
  const { r } = runWith(`echo '${INIT}'; exit 2`);
  const result = await r.start();
  assert.equal(result.error_kind, 'internal');
});
