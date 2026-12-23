// One JSON line per event on stdout (docker logs mp-agent). Never a credential, a token, a prompt
// or the model's text: callers log ids, counts, kinds and timings, and every string still goes
// through redact() on the way out.

import { redactDeep } from './redact.mjs';

const LEVELS = { debug: 10, info: 20, warn: 30, error: 40 };
let threshold = LEVELS[process.env.MP_AGENT_LOG_LEVEL || 'info'] ?? LEVELS.info;

export function setLogLevel(level) {
  threshold = LEVELS[level] ?? threshold;
}

export function log(level, msg, fields = {}) {
  if ((LEVELS[level] ?? 0) < threshold) return;
  const line = redactDeep({ ts: new Date().toISOString(), level, svc: 'mp-agent', msg, ...fields });
  process.stdout.write(`${JSON.stringify(line)}\n`);
}

export const logger = {
  debug: (msg, f) => log('debug', msg, f),
  info: (msg, f) => log('info', msg, f),
  warn: (msg, f) => log('warn', msg, f),
  error: (msg, f) => log('error', msg, f),
};
