import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { canonical, signHeaders, signature, verifyRequest, NonceCache, loadKeys, sha256hex } from '../../src/hmac.mjs';

const KEY = 'k'.repeat(40);
const OLD = 'o'.repeat(40);
const lower = (h) => Object.fromEntries(Object.entries(h).map(([k, v]) => [k.toLowerCase(), v]));

function check(headers, { method = 'POST', path: p = '/runs', body = '{"a":1}', keys = [KEY], nonces = new NonceCache(120_000), now = Date.now() } = {}) {
  return verifyRequest({ keys, headers: lower(headers), method, path: p, body, windowS: 60, nonces, now });
}

test('canonical string is the documented six lines', () => {
  assert.equal(canonical('post', '/runs', 1700000000, 'abc', ''), `v1\nPOST\n/runs\n1700000000\nabc\n${sha256hex('')}`);
  assert.equal(sha256hex(''), 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
});

test('a signed request verifies', () => {
  assert.deepEqual(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}')), { ok: true });
});

test('body, method, path and key are all bound', () => {
  const h = signHeaders(KEY, 'POST', '/runs', '{"a":1}');
  assert.equal(check(h, { body: '{"a":2}' }).reason, 'signature mismatch');
  assert.equal(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}'), { method: 'DELETE' }).reason, 'signature mismatch');
  assert.equal(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}'), { path: '/runs/1' }).reason, 'signature mismatch');
  assert.equal(check(signHeaders('x'.repeat(40), 'POST', '/runs', '{"a":1}')).reason, 'signature mismatch');
});

test('a replayed nonce is refused, also within the window', () => {
  const nonces = new NonceCache(120_000);
  const h = signHeaders(KEY, 'POST', '/runs', '{"a":1}');
  assert.equal(check(h, { nonces }).ok, true);
  assert.equal(check(h, { nonces }).reason, 'nonce replayed');
});

test('timestamps outside the window are refused both ways', () => {
  const now = Date.now();
  assert.equal(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}', now - 61_000), { now }).reason, 'timestamp outside window');
  assert.equal(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}', now + 61_000), { now }).reason, 'timestamp outside window');
  assert.equal(check(signHeaders(KEY, 'POST', '/runs', '{"a":1}', now - 30_000), { now }).ok, true);
});

test('malformed headers are refused before any HMAC is computed', () => {
  const h = signHeaders(KEY, 'POST', '/runs', '{"a":1}');
  assert.equal(check({ ...h, 'X-MP-Signature': undefined }).reason, 'missing signature headers');
  assert.equal(check({ ...h, 'X-MP-Signature': 'sha256=00' }).reason, 'bad signature format');
  assert.equal(check({ ...h, 'X-MP-Nonce': 'short' }).reason, 'bad nonce');
  assert.equal(check({ ...h, 'X-MP-Timestamp': '12a' }).reason, 'bad timestamp');
});

test('a bad signature does not burn the nonce (an attacker cannot block a real request)', () => {
  const nonces = new NonceCache(120_000);
  const good = signHeaders(KEY, 'POST', '/runs', '{"a":1}');
  const forged = { ...good, 'X-MP-Signature': `v1=${'0'.repeat(64)}` };
  assert.equal(check(forged, { nonces }).reason, 'signature mismatch');
  assert.equal(check(good, { nonces }).ok, true);
});

test('rotation: any listed key verifies, the first signs', () => {
  const h = signHeaders(OLD, 'POST', '/runs', '{"a":1}');
  assert.equal(check(h, { keys: [KEY, OLD] }).ok, true);
  const ts = 1_700_000_000;
  assert.notEqual(signature(KEY, 'POST', '/runs', ts, 'n'.repeat(16), ''), signature(OLD, 'POST', '/runs', ts, 'n'.repeat(16), ''));
});

test('key file: one key per line, comments skipped, short keys refused', () => {
  const dir = mkdtempSync(path.join(tmpdir(), 'hmac-'));
  writeFileSync(path.join(dir, 'k'), `# current\n${KEY}\n${OLD}\n\n`);
  assert.deepEqual(loadKeys(path.join(dir, 'k')), [KEY, OLD]);
  writeFileSync(path.join(dir, 's'), 'short\n');
  assert.throws(() => loadKeys(path.join(dir, 's')), /shorter than 32/);
  writeFileSync(path.join(dir, 'e'), '\n');
  assert.throws(() => loadKeys(path.join(dir, 'e')), /no HMAC key/);
});

test('the nonce cache forgets expired nonces and fails closed when full', () => {
  const c = new NonceCache(1000, 2);
  assert.equal(c.add('a'.repeat(16), 0), true);
  assert.equal(c.add('b'.repeat(16), 0), true);
  assert.equal(c.add('c'.repeat(16), 10), false); // full
  assert.equal(c.add('c'.repeat(16), 2000), true); // a and b expired
  assert.equal(c.add('a'.repeat(16), 2000), true);
});
