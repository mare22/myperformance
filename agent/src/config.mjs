// mp-agent's configuration, from the environment compose gives it (compose.yaml, service
// "agent"). Read once at start; anything unsafe stops the worker before it listens.

import { readFileSync } from 'node:fs';
import { loadKeys } from './hmac.mjs';

// the pinned CLI's version (package.json), sent as the organisation-settings check's user agent
function cliVersion() {
  try {
    const pkg = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'));
    return String(pkg.dependencies?.['@anthropic-ai/claude-code'] || '0');
  } catch {
    return '0';
  }
}

const int = (v, d, min, max) => {
  const n = v === undefined || v === '' ? d : Number(v);
  if (!Number.isInteger(n) || n < min || n > max) throw new Error(`expected an integer in [${min}, ${max}], got ${v}`);
  return n;
};

const list = (v) => String(v || '').split(',').map((s) => s.trim()).filter(Boolean);

// Variables that would put a credential, an endpoint or a behaviour change into every run. The
// worker's own environment must hold none of them: a run's credential comes with the run, stays
// in memory until the run ends, and reaches the CLI on a pipe (runner.mjs).
export const FORBIDDEN_ENV = [
  'ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'CLAUDE_CODE_OAUTH_TOKEN', 'CLAUDE_CODE_OAUTH_REFRESH_TOKEN',
  'ANTHROPIC_BASE_URL', 'ANTHROPIC_BEDROCK_BASE_URL', 'ANTHROPIC_VERTEX_BASE_URL', 'CLAUDE_CODE_USE_BEDROCK',
  'CLAUDE_CODE_USE_VERTEX', 'CLAUDE_CODE_USE_FOUNDRY', 'NODE_OPTIONS', 'NODE_EXTRA_CA_CERTS',
  'NODE_TLS_REJECT_UNAUTHORIZED', 'CLAUDE_CONFIG_DIR', 'HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy',
];

export function loadConfig(env = process.env) {
  const mode = env.MP_AGENT_MODE === 'test' ? 'test' : 'production';
  if (env.MP_AGENT_MODE && !['test', 'production'].includes(env.MP_AGENT_MODE)) {
    throw new Error('MP_AGENT_MODE must be production or test');
  }
  for (const name of FORBIDDEN_ENV) {
    if (env[name] !== undefined && env[name] !== '') {
      throw new Error(`${name} is set in mp-agent's own environment; it must not be (a run brings its own credential)`);
    }
  }

  const egressProxy = env.MP_AGENT_EGRESS_PROXY || '';
  const anthropicBaseUrl = env.MP_AGENT_ANTHROPIC_BASE_URL || '';
  const extraCa = env.MP_AGENT_TEST_EXTRA_CA || '';
  // test mode only: skip the organisation-settings check, to prove the usage tripwire behind it
  // (./mp ai-smoke discover); stop the worker after this many seconds (./mp ai-smoke up)
  const skipOrgCheck = env.MP_AGENT_TEST_SKIP_ORG_CHECK === '1';
  const testTtlS = int(env.MP_AGENT_TEST_TTL_S, 0, 0, 7 * 24 * 3600);
  if (mode === 'production') {
    if (skipOrgCheck) throw new Error('MP_AGENT_TEST_SKIP_ORG_CHECK is for MP_AGENT_MODE=test only');
    if (testTtlS) throw new Error('MP_AGENT_TEST_TTL_S is for MP_AGENT_MODE=test only');
    if (anthropicBaseUrl) throw new Error('MP_AGENT_ANTHROPIC_BASE_URL is for MP_AGENT_MODE=test only');
    if (extraCa) throw new Error('MP_AGENT_TEST_EXTRA_CA is for MP_AGENT_MODE=test only');
    if (!/^http:\/\/[a-z0-9.-]+:\d+$/.test(egressProxy)) {
      throw new Error('MP_AGENT_EGRESS_PROXY (http://host:port) is required in production: the only way out');
    }
  }
  if (anthropicBaseUrl && !/^https?:\/\/[a-z0-9.-]+(:\d+)?$/.test(anthropicBaseUrl)) {
    throw new Error('MP_AGENT_ANTHROPIC_BASE_URL must be scheme://host[:port]');
  }

  const callbackUrl = (env.MP_AGENT_CALLBACK_URL || 'http://mp-nginx').replace(/\/+$/, '');
  if (!/^https?:\/\/[a-z0-9.-]+(:\d+)?$/.test(callbackUrl)) {
    throw new Error('MP_AGENT_CALLBACK_URL must be scheme://host[:port] (the path is fixed)');
  }

  const mcpUrls = list(env.MP_AGENT_MCP_URLS || 'http://mp-nginx/mcp');
  for (const u of mcpUrls) {
    if (!/^https?:\/\/[a-z0-9.-]+(:\d+)?\/[A-Za-z0-9/_-]*$/.test(u)) throw new Error(`MP_AGENT_MCP_URLS: bad URL ${u}`);
  }

  const hmacFile = env.MP_AGENT_HMAC_FILE || '/run/secrets/mp_agent_hmac';
  const hmacKeys = loadKeys(hmacFile);
  const controlPeers = list(env.MP_AGENT_CONTROL_PEERS || '10.0.252.0/24');

  return {
    mode,
    port: int(env.MP_AGENT_PORT, 8790, 1, 65535),
    hmacKeys,
    replayWindowS: int(env.MP_AGENT_REPLAY_WINDOW_S, 60, 5, 600),
    controlPeers,
    callbackUrl,
    mcpUrls,
    egressProxy,
    noProxy: list(env.MP_AGENT_NO_PROXY || 'mp-nginx').join(','),
    anthropicBaseUrl,
    extraCa,
    skipOrgCheck,
    testTtlS,
    cliVersion: cliVersion(),
    orgCheckTimeoutMs: int(env.MP_AGENT_ORG_CHECK_TIMEOUT_MS, 10_000, 500, 60_000),
    claudeBin: env.MP_AGENT_CLAUDE_BIN || '/usr/local/bin/claude',
    runsRoot: env.MP_AGENT_RUNS_ROOT || '/runs',
    maxRuns: int(env.MP_AGENT_MAX_RUNS, 4, 1, 32),
    maxRunsPerUser: int(env.MP_AGENT_MAX_RUNS_PER_USER, 2, 1, 32),
    maxTimeoutS: int(env.MP_AGENT_MAX_TIMEOUT_S, 900, 10, 3600),
    maxTurns: int(env.MP_AGENT_MAX_TURNS, 40, 1, 200),
    maxBodyBytes: int(env.MP_AGENT_MAX_BODY_BYTES, 2 * 1024 * 1024, 1024, 16 * 1024 * 1024),
    batchMs: int(env.MP_AGENT_BATCH_MS, 150, 20, 5000),
    callbackTimeoutMs: int(env.MP_AGENT_CALLBACK_TIMEOUT_MS, 10_000, 500, 120_000),
    callbackRetryForMs: int(env.MP_AGENT_CALLBACK_RETRY_FOR_MS, 60_000, 0, 600_000),
    cliMaxRetries: int(env.MP_AGENT_CLI_MAX_RETRIES, 3, 0, 10),
    logLevel: env.MP_AGENT_LOG_LEVEL || 'info',
  };
}
