// Keeps secrets out of everything mp-agent writes: logs, events, error messages.
//
// Two layers: the exact values the worker knows are secret (every active run's credential and
// MCP token, the HMAC keys), and patterns for anything that looks like one (Anthropic keys and
// OAuth tokens, run tokens, bearer headers), in case a secret arrives by a path nobody expected,
// such as the model echoing one back.

const PATTERNS = [
  /sk-ant-[A-Za-z0-9_-]{8,}/g, // Anthropic API keys (sk-ant-api..) and OAuth tokens (sk-ant-oat..)
  /mpr_[A-Za-z0-9_-]{20,}/g, // MCP run tokens (App\Domain\Ai\RunTokens)
  /(Bearer\s+)[A-Za-z0-9._~+/=-]{12,}/gi,
  /("?(?:authorization|x-api-key|api[_-]?key|secret|token|password)"?\s*[:=]\s*"?)[^"\s,}]{8,}/gi,
];

const known = new Set();

export function addSecret(value) {
  if (typeof value === 'string' && value.length >= 8) known.add(value);
}

export function removeSecret(value) {
  known.delete(value);
}

export function redact(input) {
  if (input === null || input === undefined) return input;
  let s = typeof input === 'string' ? input : String(input);
  for (const v of known) {
    if (s.includes(v)) s = s.split(v).join('[REDACTED]');
  }
  for (const re of PATTERNS) {
    s = s.replace(re, (match, prefix) => (typeof prefix === 'string' && prefix && match.startsWith(prefix) ? `${prefix}[REDACTED]` : '[REDACTED]'));
  }
  return s;
}

/** A deep copy of a JSON-able value with every string redacted. */
export function redactDeep(value) {
  if (typeof value === 'string') return redact(value);
  if (Array.isArray(value)) return value.map(redactDeep);
  if (value && typeof value === 'object') {
    const out = {};
    for (const [k, v] of Object.entries(value)) out[k] = redactDeep(v);
    return out;
  }
  return value;
}

/** True if any known secret occurs in the string (used by the tests and the self-check). */
export function containsSecret(s) {
  const text = String(s ?? '');
  for (const v of known) if (text.includes(v)) return true;
  return false;
}
