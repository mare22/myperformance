import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addSecret, removeSecret, redact, redactDeep, containsSecret } from '../../src/redact.mjs';

test('known secrets are replaced wherever they occur', () => {
  const s = 'smoke-fake-oauth-0123456789abcdef';
  addSecret(s);
  assert.equal(redact(`a ${s} b ${s}`), 'a [REDACTED] b [REDACTED]');
  assert.ok(containsSecret(`x${s}x`));
  removeSecret(s);
  assert.ok(!containsSecret(`x${s}x`));
});

test('patterns catch secrets nobody registered', () => {
  assert.equal(redact('key sk-ant-api03-AbCdEf0123456789_-xyz end'), 'key [REDACTED] end');
  assert.equal(redact('tok mpr_' + 'A'.repeat(43)), 'tok [REDACTED]');
  assert.equal(redact('Authorization: Bearer abcdefghijklmnop'), 'Authorization: Bearer [REDACTED]');
  assert.equal(redact('{"x-api-key":"abcdefghijkl"}'), '{"x-api-key":"[REDACTED]"}');
});

test('ordinary numbers and words survive', () => {
  const text = 'Ove nedelje 42,5 km; "input_tokens": 1234567890, "max_tokens": 128000';
  assert.equal(redact(text), text);
});

test('deep redaction keeps the shape', () => {
  addSecret('deep-secret-value-0001');
  assert.deepEqual(redactDeep({ a: ['deep-secret-value-0001', 1, null], b: { c: 'ok' } }), { a: ['[REDACTED]', 1, null], b: { c: 'ok' } });
  removeSecret('deep-secret-value-0001');
});
