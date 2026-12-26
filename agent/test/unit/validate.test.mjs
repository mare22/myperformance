import { test } from 'node:test';
import assert from 'node:assert/strict';
import { KINDS, KIND_LIMITS, validateRun, ValidationError } from '../../src/validate.mjs';

const cfg = { mcpUrls: ['http://mp-nginx/mcp'], maxTurns: 40, maxTimeoutS: 900 };
const base = () => ({
  run_id: '42',
  user_id: 7,
  kind: 'chat',
  model: 'sonnet',
  effort: 'medium',
  credential: { type: 'oauth', secret: 'sk-ant-oat01-' + 'a'.repeat(40) },
  mcp: { url: 'http://mp-nginx/mcp', token: 'mpr_' + 'b'.repeat(43) },
  callback_key: 'K'.repeat(43),
  system_prompt: 'Ti si trener.',
  prompt: 'Kako stojim?',
  max_turns: 12,
  timeout_s: 240,
});
const field = (fn) => {
  try {
    fn();
  } catch (e) {
    assert.ok(e instanceof ValidationError);
    return e.field;
  }
  assert.fail('expected a ValidationError');
};

test('a full request is accepted and normalised', () => {
  const r = validateRun(base(), cfg);
  assert.equal(r.runId, '42');
  assert.equal(r.kind, 'chat');
  assert.equal(r.maxTurns, 12);
  assert.equal(r.timeoutS, 240);
  assert.equal(r.credential.type, 'oauth');
  assert.equal(r.maxBudgetUsd, null);
});

test('numeric run ids and ai_jobs kinds are accepted', () => {
  const r = validateRun({ ...base(), run_id: 9001, kind: 'meal_parse' }, cfg);
  assert.equal(r.runId, '9001');
  assert.equal(r.kind, 'meal_parse');
  assert.equal(validateRun({ ...base(), kind: 'strength_parse' }, cfg).kind, 'strength_parse');
  assert.equal(validateRun({ ...base(), kind: 'plan_proposal' }, cfg).kind, 'chat');
  assert.equal(field(() => validateRun({ ...base(), kind: 'process_meal' }, cfg)), 'kind');
});

test('the kinds an API one version older sends mean the same runs, with the same limits', () => {
  for (const [old, now] of [['obradi_meal', 'meal_parse'], ['obradi_strength', 'strength_parse']]) {
    const asked = { max_turns: 100, timeout_s: 3000 };
    assert.deepEqual(validateRun({ ...base(), ...asked, kind: old }, cfg), validateRun({ ...base(), ...asked, kind: now }, cfg));
  }
});

test('every kind has limits of its own', () => {
  assert.deepEqual(Object.keys(KIND_LIMITS), KINDS);
  for (const kind of KINDS) assert.equal(validateRun({ ...base(), kind }, cfg).kind, kind);
});

test('limits are clamped by kind and by the worker', () => {
  const r = validateRun({ ...base(), kind: 'meal_parse', max_turns: 100, timeout_s: 3000 }, cfg);
  assert.equal(r.maxTurns, 15);
  assert.equal(r.timeoutS, 300);
  const c = validateRun({ ...base(), max_turns: 100, timeout_s: 3000 }, { ...cfg, maxTurns: 5, maxTimeoutS: 60 });
  assert.equal(c.maxTurns, 5);
  assert.equal(c.timeoutS, 60);
});

test('unknown fields are refused, at every level', () => {
  assert.equal(field(() => validateRun({ ...base(), base_url: 'http://evil' }, cfg)), 'base_url');
  assert.equal(field(() => validateRun({ ...base(), credential: { ...base().credential, extra: 1 } }, cfg)), 'credential.extra');
  assert.equal(field(() => validateRun({ ...base(), mcp: { ...base().mcp, headers: {} } }, cfg)), 'mcp.headers');
});

test('the MCP URL must be one the worker was configured with', () => {
  assert.equal(field(() => validateRun({ ...base(), mcp: { ...base().mcp, url: 'http://169.254.169.254/mcp' } }, cfg)), 'mcp.url');
  assert.equal(field(() => validateRun({ ...base(), mcp: { ...base().mcp, url: 'http://mp-nginx/mcp/../x' } }, cfg)), 'mcp.url');
});

test('credentials: one type, a sane secret, never the same as the MCP token', () => {
  assert.equal(field(() => validateRun({ ...base(), credential: { type: 'both', secret: 'x'.repeat(30) } }, cfg)), 'credential.type');
  assert.equal(field(() => validateRun({ ...base(), credential: { type: 'api_key', secret: 'has space' + 'x'.repeat(20) } }, cfg)), 'credential.secret');
  assert.equal(field(() => validateRun({ ...base(), credential: { type: 'api_key', secret: 'x\ny'.repeat(10) } }, cfg)), 'credential.secret');
  assert.equal(field(() => validateRun({ ...base(), credential: { type: 'api_key', secret: 'short' } }, cfg)), 'credential.secret');
  const same = 'z'.repeat(40);
  assert.equal(field(() => validateRun({ ...base(), credential: { type: 'api_key', secret: same }, mcp: { url: 'http://mp-nginx/mcp', token: same } }, cfg)), 'mcp.token');
});

test('models: the aliases or a claude-* id; efforts: the five levels', () => {
  for (const m of ['sonnet', 'opus', 'haiku', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-haiku-5-5']) {
    assert.equal(validateRun({ ...base(), model: m }, cfg).model, m);
  }
  for (const m of ['gpt-5', '--model', 'claude', 'claude-x y', 'sonnet;rm']) {
    assert.equal(field(() => validateRun({ ...base(), model: m }, cfg)), 'model');
  }
  assert.equal(field(() => validateRun({ ...base(), effort: 'ultracode' }, cfg)), 'effort');
});

test('run ids are short and safe in a path', () => {
  for (const id of ['../x', 'a/b', '', 'x'.repeat(65), 'a b']) {
    assert.equal(field(() => validateRun({ ...base(), run_id: id }, cfg)), 'run_id');
  }
});

test('budget is optional and bounded', () => {
  assert.equal(validateRun({ ...base(), max_budget_usd: 0.5 }, cfg).maxBudgetUsd, 0.5);
  assert.equal(field(() => validateRun({ ...base(), max_budget_usd: -1 }, cfg)), 'max_budget_usd');
});

test('the run\'s callback key: required, url-safe, never another secret', () => {
  assert.equal(validateRun(base(), cfg).callbackKey, 'K'.repeat(43));
  assert.equal(field(() => validateRun({ ...base(), callback_key: undefined }, cfg)), 'callback_key');
  assert.equal(field(() => validateRun({ ...base(), callback_key: 'short' }, cfg)), 'callback_key');
  assert.equal(field(() => validateRun({ ...base(), callback_key: 'a b'.repeat(20) }, cfg)), 'callback_key');
  const b = base();
  assert.equal(field(() => validateRun({ ...b, callback_key: 'mpr_' + 'b'.repeat(43) }, cfg)), 'callback_key');
});
