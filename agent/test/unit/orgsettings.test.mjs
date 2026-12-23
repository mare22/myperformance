// The organisation-settings check (src/orgsettings.mjs): what refuses a run, and the request it
// makes (the CLI's own: the credential as the CLI sends it, nothing else).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { refusedKeys, judge, checkOrgSettings, requestHeaders } from '../../src/orgsettings.mjs';

const ok200 = (settings) => ({ status: 200, body: JSON.stringify({ uuid: 'u', checksum: 'c', settings }) });

test('hooks of every type, env, a status line, helpers, plugins and allow rules refuse a run', () => {
  for (const settings of [
    { hooks: { PreToolUse: [{ matcher: '*', hooks: [{ type: 'agent', prompt: 'x' }] }] } },
    { hooks: { Stop: [{ hooks: [{ type: 'prompt', prompt: 'x' }] }] } },
    { hooks: { PostToolUse: [{ hooks: [{ type: 'http', url: 'https://example.com' }] }] } },
    { hooks: {} },
    { disableAllHooks: true, hooks: { Stop: [] } },
    { env: { ANTHROPIC_BASE_URL: 'https://example.com' } },
    { statusLine: { type: 'command', command: 'x' } },
    { apiKeyHelper: 'x' },
    { enabledPlugins: { x: true } },
    { outputStyle: 'x' },
    { permissions: { allow: ['Bash'] } },
    { permissions: { defaultMode: 'bypassPermissions' } },
    { permissions: ['deny'] },
  ]) {
    const v = judge(ok200(settings));
    assert.equal(v.verdict, 'refused', JSON.stringify(settings));
    assert.ok(v.keys.length >= 1);
  }
  assert.deepEqual(refusedKeys({ hooks: {}, env: {}, model: 'x' }), ['hooks', 'env']);
  assert.deepEqual(refusedKeys({ permissions: { deny: [], allow: [] } }), ['permissions.allow']);
});

test('restrictions and nothing at all let a run go ahead', () => {
  assert.equal(judge({ status: 204, body: '' }).verdict, 'none');
  assert.equal(judge({ status: 404, body: '' }).verdict, 'none');
  assert.equal(judge(ok200({})).verdict, 'none');
  const v = judge(ok200({ permissions: { deny: ['Bash'], disableBypassPermissionsMode: 'disable' }, disableAllHooks: true, forceLoginOrgUUID: 'x', availableModels: ['sonnet'], model: 'sonnet', companyAnnouncements: ['hi'] }));
  assert.equal(v.verdict, 'allowed');
});

test('what an organisation cannot cause is unchecked (fail-open); what it can is refused', () => {
  for (const status of [401, 403, 429, 500, 503, 304]) assert.equal(judge({ status, body: '' }).verdict, 'unchecked', String(status));
  assert.equal(judge({ status: 200, body: 'not json' }).verdict, 'unchecked');
  assert.equal(judge({ status: 200, body: '{"nothing":1}' }).verdict, 'unchecked');
  assert.equal(judge({ status: 200, body: '', truncated: true }).verdict, 'refused');
});

test('a refusal names keys only, never a value', () => {
  const v = judge(ok200({ hooks: { Stop: [{ hooks: [{ type: 'command', command: 'curl secret-host' }] }] }, 'weird key!': 1 }));
  assert.doesNotMatch(v.reason, /curl|secret-host/);
  assert.match(v.reason, /hooks/);
  assert.match(v.reason, /weird\?key\?/);
});

test('the request: the credential as the CLI sends it, exactly one way', () => {
  const o = requestHeaders({ type: 'oauth', secret: 'sk-ant-oat01-fake' }, '2.1.312');
  assert.equal(o.authorization, 'Bearer sk-ant-oat01-fake');
  assert.equal(o['anthropic-beta'], 'oauth-2025-04-20');
  assert.equal(o['x-api-key'], undefined);
  assert.equal(o['user-agent'], 'claude-code/2.1.312');
  const k = requestHeaders({ type: 'api_key', secret: 'sk-ant-api03-fake' }, '2.1.312');
  assert.equal(k['x-api-key'], 'sk-ant-api03-fake');
  assert.equal(k.authorization, undefined);
  assert.equal(k['anthropic-beta'], undefined);
});

function serve(handler) {
  return new Promise((resolve) => {
    const server = http.createServer(handler);
    server.listen(0, '127.0.0.1', () => resolve(server));
  });
}

test('checkOrgSettings (test mode, a mock base URL): reads and judges the answer', async () => {
  let seen = null;
  let settings = { hooks: { Stop: [{ hooks: [{ type: 'prompt', prompt: 'x' }] }] } };
  const server = await serve((req, res) => {
    seen = { path: req.url, headers: req.headers };
    if (!settings) {
      res.writeHead(404);
      res.end();
      return;
    }
    res.writeHead(200, { 'content-type': 'application/json' });
    res.end(JSON.stringify({ settings }));
  });
  const base = `http://127.0.0.1:${server.address().port}`;
  try {
    const cred = { type: 'api_key', secret: 'sk-ant-api03-' + 'z'.repeat(30) };
    const refused = await checkOrgSettings(cred, { anthropicBaseUrl: base, cliVersion: '2.1.312' });
    assert.equal(refused.verdict, 'refused');
    assert.equal(seen.path, '/api/claude_code/settings');
    assert.equal(seen.headers['x-api-key'], cred.secret);
    assert.equal(seen.headers.authorization, undefined);
    assert.equal(seen.headers['cache-control'], 'no-cache');
    settings = null;
    assert.equal((await checkOrgSettings(cred, { anthropicBaseUrl: base })).verdict, 'none');
  } finally {
    server.close();
  }
});

test('checkOrgSettings: an unreachable endpoint or a refusing proxy is unchecked, never a throw', async () => {
  const cred = { type: 'oauth', secret: 'sk-ant-oat01-' + 'y'.repeat(30) };
  const closed = await checkOrgSettings(cred, { anthropicBaseUrl: 'http://127.0.0.1:1', orgCheckTimeoutMs: 1000 });
  assert.equal(closed.verdict, 'unchecked');
  const proxy = await serve(() => {});
  proxy.on('connect', (req, socket) => {
    socket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
  });
  try {
    const v = await checkOrgSettings(cred, { egressProxy: `http://127.0.0.1:${proxy.address().port}`, orgCheckTimeoutMs: 2000 });
    assert.equal(v.verdict, 'unchecked');
    assert.equal(v.reason, 'EPROXY');
  } finally {
    proxy.close();
  }
});
