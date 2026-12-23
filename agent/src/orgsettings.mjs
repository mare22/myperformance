// The credential's organisation settings, read before a run starts.
//
// The CLI fetches GET api.anthropic.com/api/claude_code/settings at every start, and an
// organisation (Claude for Teams / Enterprise) can deliver settings there that apply without any
// approval in -p mode: hooks of every type (command, prompt, agent, http), env, a status line,
// an apiKeyHelper, plugins. A command hook has no shell to run in here and is caught by the hook
// tripwire, but a "prompt" or "agent" hook needs no shell and emits no hook event: it makes
// model calls of its own on the run's credential, and an agent hook is offered the run's MCP
// tools. Nothing the worker passes turns the fetch off, so the worker makes the same request
// first, with the same credential, and refuses the run (error kind `confinement`) when the
// answer holds anything outside ALLOWED_KEYS. The CLI's own answer may still differ (the
// organisation changed it in between): the usage tripwire in translate.mjs catches what such a
// hook did, after the fact.
//
// The request mirrors the CLI 2.1.312's own (its remote-settings fetch): the same URL, the
// credential as the CLI sends it (OAuth: Authorization Bearer + anthropic-beta oauth-2025-04-20;
// API key: x-api-key), Cache-Control/Pragma no-cache, no If-None-Match (a run starts with no
// cache). 204 and 404 mean "no settings" (the CLI's reading too). In production it goes through
// mp-egress (CONNECT, then TLS with the system roots); in test mode with a mock base URL it goes
// straight to the mock (http).
//
// Fail-open on what an organisation cannot cause (no answer, a timeout, 401/403, 429, 5xx): the
// CLI then gets the same or no settings, and the usage tripwire remains. Fail-closed on what it
// can: a 200 whose settings hold an unknown key, or an answer too large to read whole.

import http from 'node:http';
import tls from 'node:tls';
import { readFileSync } from 'node:fs';

export const SETTINGS_HOST = 'api.anthropic.com';
export const SETTINGS_PATH = '/api/claude_code/settings';
export const OAUTH_BETA = 'oauth-2025-04-20';
const MAX_BYTES = 256 * 1024;

// Keys an organisation may set and a run still goes ahead: each only restricts what a session
// may do, or changes nothing a confined -p run does. Everything else - hooks (any type, even
// empty), env, statusLine, apiKeyHelper, otelHeadersHelper, awsAuthRefresh, plugins and
// marketplaces, mcpServers, outputStyle, permissions.allow, sandbox, ... - refuses the run.
export const ALLOWED_KEYS = new Set([
  '$schema',
  'disableAllHooks',
  'allowManagedHooksOnly',
  'allowManagedPermissionRulesOnly',
  'allowManagedMcpServersOnly',
  'allowedMcpServers',
  'deniedMcpServers',
  'forceLoginMethod',
  'forceLoginOrgUUID',
  'companyAnnouncements',
  'cleanupPeriodDays',
  'includeCoAuthoredBy',
  'includeGitInstructions',
  'availableModels',
  'model',
  'permissions',
]);
// ... and inside `permissions`, only what denies
const ALLOWED_PERMISSION_KEYS = new Set(['deny', 'ask', 'disableBypassPermissionsMode', 'disableAutoMode']);

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const short = (s) => String(s).replace(/[^A-Za-z0-9_$.-]/g, '?').slice(0, 40);

/**
 * Which keys of an organisation's settings refuse a run. Returns [] when the run may go ahead.
 * Names only (sanitised): never a value, which may hold a command or a secret.
 */
export function refusedKeys(settings) {
  if (!isObject(settings)) return [];
  const out = [];
  for (const [k, v] of Object.entries(settings)) {
    if (!ALLOWED_KEYS.has(k)) {
      out.push(short(k));
    } else if (k === 'permissions') {
      if (!isObject(v)) out.push('permissions');
      else for (const p of Object.keys(v)) if (!ALLOWED_PERMISSION_KEYS.has(p)) out.push(`permissions.${short(p)}`);
    }
  }
  return out.slice(0, 12);
}

/**
 * Judge the settings endpoint's answer: {status, body (string)}. Returns
 * {verdict: 'none' | 'allowed' | 'refused' | 'unchecked', keys, reason}.
 */
export function judge({ status, body, truncated = false }) {
  if (status === 204 || status === 404) return { verdict: 'none', keys: [], reason: `HTTP ${status}` };
  if (status !== 200) return { verdict: 'unchecked', keys: [], reason: `HTTP ${status}` };
  if (truncated) return { verdict: 'refused', keys: [], reason: 'the answer is larger than this worker reads' };
  let data;
  try {
    data = JSON.parse(body);
  } catch {
    // the CLI cannot parse it either and applies nothing
    return { verdict: 'unchecked', keys: [], reason: 'not JSON' };
  }
  if (!isObject(data) || !isObject(data.settings)) return { verdict: 'unchecked', keys: [], reason: 'no settings object' };
  const keys = refusedKeys(data.settings);
  if (keys.length) return { verdict: 'refused', keys, reason: `the organisation's settings set ${keys.join(', ')}` };
  return { verdict: Object.keys(data.settings).length ? 'allowed' : 'none', keys: [], reason: 'nothing this worker refuses' };
}

/** The request headers, as the CLI sends them (the credential: exactly one header). */
export function requestHeaders(credential, version) {
  const h = {
    host: SETTINGS_HOST,
    'user-agent': `claude-code/${version}`,
    accept: 'application/json, text/plain, */*',
    'cache-control': 'no-cache',
    pragma: 'no-cache',
    connection: 'close',
  };
  if (credential.type === 'oauth') {
    h.authorization = `Bearer ${credential.secret}`;
    h['anthropic-beta'] = OAUTH_BETA;
  } else {
    h['x-api-key'] = credential.secret;
  }
  return h;
}

function readResponse(res) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let size = 0;
    let truncated = false;
    res.on('data', (c) => {
      if (truncated) return;
      size += c.length;
      if (size > MAX_BYTES) {
        truncated = true;
        res.destroy();
        resolve({ status: res.statusCode, body: '', truncated: true });
        return;
      }
      chunks.push(c);
    });
    res.on('end', () => resolve({ status: res.statusCode, body: Buffer.concat(chunks).toString('utf8'), truncated }));
    res.on('error', (e) => (truncated ? undefined : reject(e)));
  });
}

/** A TLS socket to host:443 through an HTTP CONNECT proxy (mp-egress). */
function tunnel(proxyUrl, host, timeoutMs, ca) {
  return new Promise((resolve, reject) => {
    const p = new URL(proxyUrl);
    const req = http.request({
      host: p.hostname,
      port: Number(p.port || 80),
      method: 'CONNECT',
      path: `${host}:443`,
      headers: { host: `${host}:443` },
      timeout: timeoutMs,
    });
    req.on('connect', (res, socket) => {
      if (res.statusCode !== 200) {
        socket.destroy();
        reject(Object.assign(new Error(`proxy answered ${res.statusCode}`), { code: 'EPROXY' }));
        return;
      }
      const t = tls.connect({ socket, servername: host, ...(ca ? { ca } : {}) });
      t.once('secureConnect', () => resolve(t));
      t.once('error', reject);
    });
    req.on('timeout', () => req.destroy(Object.assign(new Error('timeout'), { code: 'ETIMEDOUT' })));
    req.on('error', reject);
    req.end();
  });
}

/**
 * Fetch and judge the settings for one credential. Never throws; never logs (the caller logs the
 * verdict, which holds key names only). cfg: {anthropicBaseUrl, egressProxy, extraCa, cliVersion,
 * orgCheckTimeoutMs}.
 */
export async function checkOrgSettings(credential, cfg) {
  const timeoutMs = cfg.orgCheckTimeoutMs ?? 10_000;
  const headers = requestHeaders(credential, cfg.cliVersion || '0');
  try {
    let res;
    if (cfg.anthropicBaseUrl) {
      // test mode: the scripted mock, plain http (it serves managed settings when told to)
      const u = new URL(SETTINGS_PATH, cfg.anthropicBaseUrl);
      headers.host = u.host;
      res = await new Promise((resolve, reject) => {
        const req = http.request(u, { method: 'GET', headers, timeout: timeoutMs }, (r) => readResponse(r).then(resolve, reject));
        req.on('timeout', () => req.destroy(Object.assign(new Error('timeout'), { code: 'ETIMEDOUT' })));
        req.on('error', reject);
        req.end();
      });
    } else {
      if (!cfg.egressProxy) return { verdict: 'unchecked', keys: [], reason: 'no way out configured' };
      const ca = cfg.extraCa ? readFileSync(cfg.extraCa) : undefined; // test mode only (config.mjs)
      const socket = await tunnel(cfg.egressProxy, SETTINGS_HOST, timeoutMs, ca);
      res = await new Promise((resolve, reject) => {
        const req = http.request({
          host: SETTINGS_HOST,
          path: SETTINGS_PATH,
          method: 'GET',
          headers,
          timeout: timeoutMs,
          createConnection: () => socket,
        }, (r) => readResponse(r).then(resolve, reject));
        req.on('timeout', () => req.destroy(Object.assign(new Error('timeout'), { code: 'ETIMEDOUT' })));
        req.on('error', reject);
        req.end();
      });
    }
    return judge(res);
  } catch (e) {
    return { verdict: 'unchecked', keys: [], reason: e.code || 'request failed' };
  }
}
