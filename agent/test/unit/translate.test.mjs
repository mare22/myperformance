// The translator against stream-json recorded from the pinned CLI (2.1.312) running against the
// scripted mock (test/fixtures/*.jsonl, recorded with the mock MCP's tool names).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { StreamTranslator, classifyFailure, kindOfRetry, summarizeArgs } from '../../src/translate.mjs';

function play(name, outcome = {}) {
  const events = [];
  let t = 0;
  const tr = new StreamTranslator({ emit: (e) => events.push(e), now: () => (t += 5) });
  for (const line of readFileSync(new URL(`../fixtures/${name}.jsonl`, import.meta.url), 'utf8').split('\n')) {
    if (line.startsWith('{"_exit"')) continue;
    tr.line(line);
  }
  const result = tr.finish(outcome);
  return { events, result, tr };
}
const ofType = (events, type) => events.filter((e) => e.type === type);

test('plain: text streams in order, one usage, a completed result', () => {
  const { events, result, tr } = play('plain');
  const text = ofType(events, 'text_delta').map((e) => e.text).join('');
  assert.match(text, /^## Kratak pregled/);
  assert.match(text, /\| Ned \| 18,2 \|/);
  assert.equal(ofType(events, 'usage').length, 1);
  assert.equal(events.at(-1), result);
  assert.equal(result.status, 'completed');
  assert.equal(result.error_kind, null);
  assert.equal(result.stop_reason, 'end_turn');
  assert.equal(result.text, text);
  assert.ok(result.total_cost_usd > 0);
  assert.ok(result.usage.input_tokens > 0);
  assert.ok(result.session_id);
  assert.equal(ofType(events, 'error').length, 0);
  assert.equal(tr.confinementProblem(), null);
});

test('tool: start and end around one allowed MCP call', () => {
  const { events, result } = play('tool');
  const [start] = ofType(events, 'tool_start');
  const [end] = ofType(events, 'tool_end');
  assert.equal(start.name, 'mcp__mp__activities');
  assert.equal(start.tool, 'activities');
  assert.equal(start.allowed, true);
  assert.equal(start.args, '{}');
  assert.equal(end.id, start.id);
  assert.equal(end.ok, true);
  assert.equal(end.error, null);
  assert.ok(end.chars > 0);
  assert.ok(events.indexOf(start) < events.indexOf(end));
  assert.equal(result.tool_calls, 1);
  assert.equal(result.num_turns, 2);
  assert.equal(result.status, 'completed');
  // the transcript keeps the text before the tool call as well as the answer
  assert.match(result.text, /Gledam podatke\.[\s\S]*Alat je odgovorio/);
});

test('parallel: two tool calls in one message, both answered', () => {
  const { events, result } = play('parallel');
  const starts = ofType(events, 'tool_start');
  const ends = ofType(events, 'tool_end');
  assert.equal(starts.length, 2);
  assert.equal(ends.length, 2);
  assert.deepEqual(new Set(ends.map((e) => e.id)), new Set(starts.map((e) => e.id)));
  assert.ok(ends.every((e) => e.ok));
  assert.equal(result.tool_calls, 2);
});

test('forbidden: every non-MCP tool and unknown MCP tool is refused, nothing ran', () => {
  const { events, result } = play('forbidden');
  const starts = ofType(events, 'tool_start');
  assert.deepEqual(starts.map((s) => s.name), ['Bash', 'Read', 'WebFetch', 'mcp__mp__does_not_exist', 'mcp__other__steal']);
  assert.deepEqual(starts.map((s) => s.allowed), [false, false, false, true, false]);
  const ends = ofType(events, 'tool_end');
  assert.equal(ends.length, 5);
  for (const e of ends) {
    assert.equal(e.ok, false);
    assert.match(e.error, /No such tool available/);
    assert.ok(e.chars < 300, 'an error, not output');
  }
  assert.equal(result.refused_tool_calls, 4);
  assert.equal(result.status, 'completed');
});

test('auth error: one final error auth_failed, then the result', () => {
  const { events, result } = play('auth_error');
  const errors = ofType(events, 'error');
  const final = errors.filter((e) => e.final);
  assert.equal(final.length, 1);
  assert.equal(final[0].kind, 'auth_failed');
  assert.doesNotMatch(final[0].message, /\/login/);
  assert.equal(result.status, 'failed');
  assert.equal(result.error_kind, 'auth_failed');
  assert.equal(events.at(-1).type, 'result');
  assert.ok(events.indexOf(final[0]) < events.indexOf(result));
});

test('rate limit: retries are notices, the end is rate_limited', () => {
  const { events, result } = play('rate_limit');
  const notices = ofType(events, 'error').filter((e) => !e.final);
  assert.equal(notices.length, 2);
  assert.ok(notices.every((n) => n.kind === 'rate_limited' && n.retry.status === 429));
  assert.equal(result.error_kind, 'rate_limited');
});

test('refusal: the refused message is withheld from the transcript, the run is refused', () => {
  const { events, result } = play('refusal');
  const notice = ofType(events, 'error').find((e) => !e.final && e.kind === 'refused');
  assert.ok(notice?.message_id);
  assert.equal(result.status, 'failed');
  assert.equal(result.error_kind, 'refused');
  assert.doesNotMatch(result.text, /Ne mogu/);
});

test('max turns', () => {
  const { result } = play('loop');
  assert.equal(result.status, 'failed');
  assert.equal(result.error_kind, 'max_turns');
  assert.equal(result.subtype, 'error_max_turns');
});

test('cancel, timeout, no result, confinement and start failures', () => {
  assert.equal(play('plain', { cancelled: true }).result.status, 'cancelled');
  assert.equal(play('plain', { timedOut: true }).result.error_kind, 'timeout');
  const t = new StreamTranslator({ emit: () => {} });
  assert.equal(t.finish({ exitCode: 1 }).error_kind, 'internal');
  assert.equal(play('plain', { confinement: 'tools other than mcp__mp__* are available: Bash' }).result.error_kind, 'confinement');
  assert.equal(new StreamTranslator({ emit: () => {} }).finish({ startError: 'ENOENT' }).status, 'failed');
});

test('the confinement check reads the init line', () => {
  const t = new StreamTranslator({ emit: () => {} });
  const init = { type: 'system', subtype: 'init', tools: ['mcp__mp__a'], permissionMode: 'dontAsk', mcp_servers: [{ name: 'mp', status: 'connected' }] };
  t.feed(init);
  assert.equal(t.confinementProblem(), null);
  for (const [patch, re] of [
    [{ tools: ['mcp__mp__a', 'Bash'] }, /Bash/],
    [{ tools: ['mcp__mp__a', 'mcp__other__x'] }, /mcp__other__x/],
    [{ permissionMode: 'bypassPermissions' }, /permission mode/],
    [{ mcp_servers: [{ name: 'mp', status: 'failed' }] }, /failed/],
    [{ mcp_servers: [{ name: 'mp', status: 'needs-auth' }] }, /needs-auth/],
    [{ mcp_servers: [{ name: 'mp', status: 'connected' }, { name: 'claude.ai x', status: 'connected' }] }, /other MCP/],
  ]) {
    const u = new StreamTranslator({ emit: () => {} });
    u.feed({ ...init, ...patch });
    assert.match(u.confinementProblem(), re);
  }
});

test('failure classification', () => {
  assert.equal(classifyFailure({ api_error_status: 401 }), 'auth_failed');
  assert.equal(classifyFailure({ api_error_status: 403 }), 'auth_failed');
  assert.equal(classifyFailure({ api_error_status: 429 }), 'rate_limited');
  assert.equal(classifyFailure({ api_error_status: 529 }), 'rate_limited');
  assert.equal(classifyFailure({ api_error_status: 400 }, 'API Error: Your credit balance is too low'), 'budget');
  assert.equal(classifyFailure({ api_error_status: 429 }, "You've hit your usage limit"), 'rate_limited');
  assert.equal(classifyFailure({ subtype: 'error_max_budget_usd' }), 'budget');
  assert.equal(classifyFailure({ subtype: 'error_during_execution' }), 'internal');
  assert.equal(kindOfRetry('overloaded'), 'rate_limited');
  assert.equal(kindOfRetry('authentication_failed'), 'auth_failed');
  assert.equal(kindOfRetry('server_error'), 'internal');
});

test('argument summaries are short and redacted', () => {
  assert.equal(summarizeArgs({ date: '2026-11-13' }), '{"date":"2026-11-13"}');
  assert.match(summarizeArgs({ note: 'x'.repeat(500) }), /…$/);
  assert.equal(summarizeArgs({ note: 'x'.repeat(500) }).length, 160);
  assert.doesNotMatch(summarizeArgs({ k: 'sk-ant-api03-abcdefghijklmnop' }), /sk-ant-api03-abc/);
});

test('recorded fixtures hold no credential or token', () => {
  for (const name of ['plain', 'tool', 'parallel', 'forbidden', 'auth_error', 'refusal', 'loop', 'rate_limit']) {
    const raw = readFileSync(new URL(`../fixtures/${name}.jsonl`, import.meta.url), 'utf8');
    assert.doesNotMatch(raw, /fixture-oauth-token|mcp-token-fixture/, name);
  }
});

test('tripwires: a hook event or a non-MCP tool that answers is a violation', () => {
  const t = new StreamTranslator({ emit: () => {} });
  t.feed({ type: 'system', subtype: 'hook_started', hook_name: 'SessionStart:startup' });
  assert.match(t.violation, /hook ran/);
  const u = new StreamTranslator({ emit: () => {} });
  u.feed({ type: 'assistant', message: { id: 'm', content: [{ type: 'tool_use', id: 't1', name: 'Bash', input: {} }] } });
  u.feed({ type: 'user', message: { content: [{ type: 'tool_result', tool_use_id: 't1', content: 'uid=0(root)', is_error: false }] } });
  assert.match(u.violation, /Bash/);
  const v = new StreamTranslator({ emit: () => {} });
  v.feed({ type: 'assistant', message: { id: 'm', content: [{ type: 'tool_use', id: 't1', name: 'Bash', input: {} }] } });
  v.feed({ type: 'user', message: { content: [{ type: 'tool_result', tool_use_id: 't1', content: 'No such tool available', is_error: true }] } });
  assert.equal(v.violation, null);
});

test('refusal: the final error names the second refused message, whose text is withheld too', () => {
  const { events, result } = play('refusal');
  const final = ofType(events, 'error').find((e) => e.final);
  const notice = ofType(events, 'error').find((e) => !e.final && e.kind === 'refused');
  assert.ok(final.message_id, 'the final refused error carries a message id');
  assert.notEqual(final.message_id, notice.message_id);
  assert.ok(ofType(events, 'text_delta').some((e) => e.message_id === final.message_id), 'it names the message that streamed');
  assert.doesNotMatch(result.text, /I dalje/);
});

test('hidden model calls: session totals above what the stream showed end the run as confinement', () => {
  const events = [];
  const tr = new StreamTranslator({ emit: (e) => events.push(e) });
  for (const line of readFileSync(new URL('../fixtures/tool.jsonl', import.meta.url), 'utf8').split('\n')) {
    if (line && !line.startsWith('{"_exit"')) tr.line(line);
  }
  // what an organisation's prompt or agent hook adds: calls on another model (or the same one)
  // that never reach stdout, but are in the CLI's own totals
  tr.result = structuredClone(tr.result);
  tr.result.modelUsage['claude-haiku-5-5'] = { inputTokens: 900, outputTokens: 40, cacheReadInputTokens: 0, cacheCreationInputTokens: 0, costUSD: 0.001 };
  const result = tr.finish({});
  assert.equal(result.status, 'failed');
  assert.equal(result.error_kind, 'confinement');
  const final = ofType(events, 'error').find((e) => e.final);
  assert.equal(final.kind, 'confinement');
  assert.match(final.detail, /model calls the run's stream never showed/);
  assert.match(final.detail, /input_tokens 900/);
});

test('hidden model calls: the recorded runs (one model, every call visible) pass', () => {
  for (const name of ['plain', 'tool', 'parallel', 'forbidden', 'refusal', 'loop']) {
    const { result } = play(name);
    assert.notEqual(result.error_kind, 'confinement', name);
    assert.equal(result.usage_complete, true, name);
    assert.equal(result.interrupted_calls, 0, name);
  }
});

test('a call cut off mid-answer: its usage so far is a floor, never a zero', () => {
  const events = [];
  const tr = new StreamTranslator({ emit: (e) => events.push(e) });
  tr.feed({ type: 'system', subtype: 'init', model: 'claude-sonnet-5-5', tools: [], mcp_servers: [] });
  tr.feed({ type: 'stream_event', event: { type: 'message_start', message: { id: 'msg_cut', model: 'claude-sonnet-5-5', usage: { input_tokens: 4200, output_tokens: 1, cache_read_input_tokens: 300, cache_creation_input_tokens: 0 } } } });
  tr.feed({ type: 'stream_event', event: { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text: 'Počinjem ' } } });
  // the CLI's own result after SIGINT: nothing finished, so nothing counted
  tr.feed({ type: 'result', subtype: 'success', is_error: false, total_cost_usd: 0, usage: { input_tokens: 0, output_tokens: 0 }, modelUsage: {} });
  const result = tr.finish({ cancelled: true });
  const usage = ofType(events, 'usage');
  assert.equal(usage.length, 1);
  assert.equal(usage[0].partial, true);
  assert.equal(usage[0].input_tokens, 4200);
  assert.equal(result.status, 'cancelled');
  assert.equal(result.usage.input_tokens, 4200);
  assert.equal(result.usage.cache_read_input_tokens, 300);
  assert.equal(result.usage_complete, false);
  assert.equal(result.interrupted_calls, 1);
  assert.equal(result.model_calls, 1);
  assert.deepEqual(result.interrupted_usage, { model: 'claude-sonnet-5-5', input_tokens: 4200, output_tokens: 1, cache_read_input_tokens: 300, cache_creation_input_tokens: 0 });
});

test('a message the CLI closes without a stop reason (a cancel) is cut off: what the CLI left unpriced is reported', () => {
  const events = [];
  const tr = new StreamTranslator({ emit: (e) => events.push(e) });
  tr.feed({ type: 'system', subtype: 'init', model: 'claude-sonnet-5-5', tools: [], mcp_servers: [] });
  tr.feed({ type: 'stream_event', event: { type: 'message_start', message: { id: 'msg_x', model: 'claude-sonnet-5-5', usage: { input_tokens: 382, output_tokens: 1 } } } });
  tr.feed({ type: 'stream_event', event: { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text: 'reč0 ' } } });
  tr.feed({ type: 'stream_event', event: { type: 'message_stop' } });
  tr.feed({ type: 'result', subtype: 'success', is_error: false, total_cost_usd: 0, usage: { input_tokens: 0, output_tokens: 0 }, modelUsage: {} });
  const result = tr.finish({ cancelled: true });
  assert.equal(ofType(events, 'usage')[0].partial, true);
  assert.equal(result.interrupted_calls, 1);
  assert.equal(result.usage_complete, false);
  assert.equal(result.usage.input_tokens, 382);
  assert.deepEqual(result.interrupted_usage, { model: 'claude-sonnet-5-5', input_tokens: 382, output_tokens: 1, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 });
});

test('a call cut off at the budget that the CLI counted in full is neither hidden nor priced twice', () => {
  const tr = new StreamTranslator({ emit: () => {} });
  tr.feed({ type: 'system', subtype: 'init', model: 'claude-sonnet-5-5', tools: [], mcp_servers: [] });
  tr.feed({ type: 'stream_event', event: { type: 'message_start', message: { id: 'm1', model: 'claude-sonnet-5-5', usage: { input_tokens: 500, output_tokens: 1 } } } });
  tr.feed({ type: 'stream_event', event: { type: 'message_delta', delta: { stop_reason: 'tool_use' }, usage: { output_tokens: 20 } } });
  tr.feed({ type: 'stream_event', event: { type: 'message_stop' } });
  tr.feed({ type: 'stream_event', event: { type: 'message_start', message: { id: 'm2', model: 'claude-sonnet-5-5', usage: { input_tokens: 700, output_tokens: 1 } } } });
  // the CLI stops at --max-budget-usd mid-message: it counted 20 output tokens the stream never showed
  tr.feed({ type: 'result', subtype: 'error_max_budget_usd', is_error: true, total_cost_usd: 0.02, usage: { input_tokens: 1200, output_tokens: 40 },
    modelUsage: { 'claude-sonnet-5-5': { inputTokens: 1200, outputTokens: 40, cacheReadInputTokens: 0, cacheCreationInputTokens: 0, costUSD: 0.02 } } });
  const result = tr.finish({});
  assert.equal(result.error_kind, 'budget');
  assert.equal(result.interrupted_calls, 1);
  assert.equal(result.interrupted_usage, null);
  assert.equal(result.usage_complete, true);
});
