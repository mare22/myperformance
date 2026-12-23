// HMAC-SHA256 signing between Laravel and mp-agent, both directions.
//
// Three headers on every signed request:
//   X-MP-Timestamp  unix seconds when it was signed
//   X-MP-Nonce      16-64 characters [A-Za-z0-9_-], never reused
//   X-MP-Signature  "v1=" + lower-case hex HMAC-SHA256(key, canonical)
// where canonical is these six lines joined by "\n" (no trailing newline):
//   v1
//   <METHOD>                      upper case: POST, DELETE
//   <path>                        the request line's path, no query string: /runs, /runs/42,
//                                 /internal/ai/runs/42/events
//   <timestamp>                   the header's value
//   <nonce>                       the header's value
//   <sha256 hex of the raw body>  of the empty string for a request without a body
// Method and path are signed so a captured request cannot be replayed against another endpoint,
// the body hash so it cannot be altered, timestamp + nonce so it cannot be replayed at all
// (the receiver keeps every nonce it accepted for twice the allowed clock skew).
//
// The key file holds one key per line (at least 32 characters each). The first line signs; any
// line verifies, so a key is rotated without downtime: put the new key on the first line, restart
// both sides (the queue and the worker, while no run is going: a restart cancels it), then remove
// the old one and restart again. Write the file in place (cat >, not mv): it is a bind mount and
// must keep its inode.

import { createHash, createHmac, randomBytes, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';

export const HEADER_TS = 'x-mp-timestamp';
export const HEADER_NONCE = 'x-mp-nonce';
export const HEADER_SIG = 'x-mp-signature';
const NONCE_RE = /^[A-Za-z0-9_-]{16,64}$/;

export function sha256hex(body) {
  return createHash('sha256').update(body ?? '').digest('hex');
}

export function canonical(method, path, ts, nonce, body) {
  return ['v1', String(method).toUpperCase(), path, String(ts), nonce, sha256hex(body)].join('\n');
}

export function signature(key, method, path, ts, nonce, body) {
  return createHmac('sha256', key).update(canonical(method, path, ts, nonce, body)).digest('hex');
}

/** Headers for a request to send. `now` in ms (tests pass their own clock). */
export function signHeaders(key, method, path, body, now = Date.now()) {
  const ts = Math.floor(now / 1000);
  const nonce = randomBytes(16).toString('hex');
  return {
    'X-MP-Timestamp': String(ts),
    'X-MP-Nonce': nonce,
    'X-MP-Signature': `v1=${signature(key, method, path, ts, nonce, body)}`,
  };
}

export function loadKeys(file) {
  const raw = readFileSync(file, 'utf8');
  const keys = raw
    .split(/\r?\n/)
    .map((l) => l.trim())
    .filter((l) => l && !l.startsWith('#'));
  if (!keys.length) throw new Error(`no HMAC key in ${file}`);
  for (const k of keys) {
    if (k.length < 32) throw new Error(`an HMAC key in ${file} is shorter than 32 characters`);
  }
  return keys;
}

/** Remembers accepted nonces until they can no longer pass the timestamp check. */
export class NonceCache {
  constructor(ttlMs, max = 200_000) {
    this.ttlMs = ttlMs;
    this.max = max;
    this.seen = new Map();
  }

  sweep(now) {
    for (const [nonce, exp] of this.seen) {
      if (exp > now) break; // insertion order = expiry order (same ttl)
      this.seen.delete(nonce);
    }
  }

  /** false if the nonce was already used (a replay); remembers it otherwise. */
  add(nonce, now = Date.now()) {
    this.sweep(now);
    if (this.seen.has(nonce)) return false;
    if (this.seen.size >= this.max) return false; // refuse rather than forget: fail closed
    this.seen.set(nonce, now + this.ttlMs);
    return true;
  }
}

/**
 * Verify a signed request. Returns { ok: true } or { ok: false, reason } (the reason is for the
 * log, never for the caller). The nonce is remembered only after the signature is valid, so an
 * unsigned flood cannot fill the cache.
 */
export function verifyRequest({ keys, headers, method, path, body, windowS, nonces, now = Date.now() }) {
  const ts = headers[HEADER_TS];
  const nonce = headers[HEADER_NONCE];
  const sig = headers[HEADER_SIG];
  if (!ts || !nonce || !sig) return { ok: false, reason: 'missing signature headers' };
  if (!/^\d{9,11}$/.test(ts)) return { ok: false, reason: 'bad timestamp' };
  if (Math.abs(Math.floor(now / 1000) - Number(ts)) > windowS) return { ok: false, reason: 'timestamp outside window' };
  if (!NONCE_RE.test(nonce)) return { ok: false, reason: 'bad nonce' };
  const m = /^v1=([0-9a-f]{64})$/.exec(sig);
  if (!m) return { ok: false, reason: 'bad signature format' };
  const given = Buffer.from(m[1], 'hex');
  let match = false;
  for (const key of keys) {
    const want = Buffer.from(signature(key, method, path, ts, nonce, body), 'hex');
    if (want.length === given.length && timingSafeEqual(want, given)) match = true;
  }
  if (!match) return { ok: false, reason: 'signature mismatch' };
  if (!nonces.add(nonce, now)) return { ok: false, reason: 'nonce replayed' };
  return { ok: true };
}
