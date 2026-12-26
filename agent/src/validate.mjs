// The shape of POST /runs. Anything outside it is a 400 naming the
// field, never echoing the value (it may be a secret).

export const KINDS = ['chat', 'meal_parse', 'strength_parse'];

// What Laravel may send, and the kind it means. `plan_proposal` and `meal_plan` are ai_jobs.kind
// values of a chat run. `obradi_meal` and `obradi_strength` are the names an API one version older
// sends for the two processing runs: this code is baked into the worker's image and api/ is
// mounted, so the two are never replaced at the same moment, and a kind this map does not know is
// a refused run. The next version can drop them.
const KIND_ALIASES = {
  chat: 'chat',
  plan_proposal: 'chat',
  meal_plan: 'chat',
  meal_parse: 'meal_parse',
  strength_parse: 'strength_parse',
  obradi_meal: 'meal_parse',
  obradi_strength: 'strength_parse',
};

// Per kind: the most turns and seconds a run may ask for (the request's own values are clamped
// to these and to the worker's MP_AGENT_MAX_TURNS / MP_AGENT_MAX_TIMEOUT_S).
export const KIND_LIMITS = {
  chat: { maxTurns: 30, maxTimeoutS: 600 },
  meal_parse: { maxTurns: 15, maxTimeoutS: 300 },
  strength_parse: { maxTurns: 15, maxTimeoutS: 300 },
};

export const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];
const MODEL_ALIASES = ['sonnet', 'opus', 'haiku'];
const MODEL_ID = /^claude-[a-z0-9]+(?:-[a-z0-9]+){1,6}$/;
const RUN_ID = /^[A-Za-z0-9_-]{1,64}$/;
// a credential or token: printable, no whitespace, no quotes (the MCP token goes into an env variable)
const SECRET = /^[\x21\x23-\x26\x28-\x5b\x5d-\x7e]{20,512}$/;
const CALLBACK_KEY = /^[A-Za-z0-9_-]{32,128}$/;

export class ValidationError extends Error {
  constructor(field, problem) {
    super(`${field}: ${problem}`);
    this.field = field;
  }
}

function str(obj, key, { max, re, required = true } = {}) {
  const v = obj[key];
  if (v === undefined || v === null || v === '') {
    if (required) throw new ValidationError(key, 'required');
    return null;
  }
  if (typeof v !== 'string') throw new ValidationError(key, 'must be a string');
  if (max && v.length > max) throw new ValidationError(key, `longer than ${max} characters`);
  if (re && !re.test(v)) throw new ValidationError(key, 'not in the allowed form');
  return v;
}

function intIn(obj, key, min, max, fallback) {
  const v = obj[key];
  if (v === undefined || v === null) {
    if (fallback === undefined) throw new ValidationError(key, 'required');
    return fallback;
  }
  if (!Number.isInteger(v) || v < min || v > max) throw new ValidationError(key, `an integer in [${min}, ${max}]`);
  return v;
}

/**
 * Validate and normalise a run request. `cfg` supplies the worker's limits and the MCP URLs it
 * accepts. Returns a new object; the caller keeps nothing else from the request.
 */
export function validateRun(body, cfg) {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw new ValidationError('body', 'a JSON object');
  const known = new Set(['run_id', 'user_id', 'kind', 'model', 'effort', 'credential', 'mcp', 'callback_key', 'system_prompt', 'prompt', 'max_turns', 'timeout_s', 'max_budget_usd']);
  for (const k of Object.keys(body)) if (!known.has(k)) throw new ValidationError(k, 'unknown field');

  const runId = typeof body.run_id === 'number' && Number.isSafeInteger(body.run_id) && body.run_id > 0
    ? String(body.run_id)
    : str(body, 'run_id', { re: RUN_ID });

  let userId = null;
  if (body.user_id !== undefined && body.user_id !== null) {
    if (!Number.isSafeInteger(body.user_id) || body.user_id < 1) throw new ValidationError('user_id', 'a positive integer');
    userId = body.user_id;
  }

  const kindRaw = str(body, 'kind', { max: 32 });
  const kind = KIND_ALIASES[kindRaw];
  if (!kind) throw new ValidationError('kind', `one of ${KINDS.join(', ')}`);

  const model = str(body, 'model', { max: 64 });
  if (!MODEL_ALIASES.includes(model) && !MODEL_ID.test(model)) throw new ValidationError('model', 'an alias (sonnet, opus, haiku) or a claude-* model id');
  const effort = str(body, 'effort', { max: 8 });
  if (!EFFORTS.includes(effort)) throw new ValidationError('effort', `one of ${EFFORTS.join(', ')}`);

  const cred = body.credential;
  if (!cred || typeof cred !== 'object' || Array.isArray(cred)) throw new ValidationError('credential', 'an object');
  for (const k of Object.keys(cred)) if (!['type', 'secret'].includes(k)) throw new ValidationError(`credential.${k}`, 'unknown field');
  if (!['oauth', 'api_key'].includes(cred.type)) throw new ValidationError('credential.type', 'oauth or api_key');
  if (typeof cred.secret !== 'string' || !SECRET.test(cred.secret)) throw new ValidationError('credential.secret', '20-512 printable characters, no spaces or quotes');

  const mcp = body.mcp;
  if (!mcp || typeof mcp !== 'object' || Array.isArray(mcp)) throw new ValidationError('mcp', 'an object');
  for (const k of Object.keys(mcp)) if (!['url', 'token'].includes(k)) throw new ValidationError(`mcp.${k}`, 'unknown field');
  if (typeof mcp.url !== 'string' || !cfg.mcpUrls.includes(mcp.url)) throw new ValidationError('mcp.url', 'not an MCP URL this worker accepts');
  if (typeof mcp.token !== 'string' || !SECRET.test(mcp.token)) throw new ValidationError('mcp.token', '20-512 printable characters');
  if (mcp.token === cred.secret) throw new ValidationError('mcp.token', 'must differ from the credential');

  // the key this run's events are signed with (Laravel's own per-run key: a key that leaks
  // covers one run only, and the shared HMAC key cannot post events at all)
  const callbackKey = body.callback_key;
  if (typeof callbackKey !== 'string' || !CALLBACK_KEY.test(callbackKey)) throw new ValidationError('callback_key', '32-128 characters of [A-Za-z0-9_-]');
  if (callbackKey === cred.secret || callbackKey === mcp.token) throw new ValidationError('callback_key', 'must differ from the other secrets');

  const systemPrompt = str(body, 'system_prompt', { max: 200_000 });
  const prompt = str(body, 'prompt', { max: 1_000_000 });

  const limits = KIND_LIMITS[kind];
  const maxTurns = Math.min(intIn(body, 'max_turns', 1, 200, 10), limits.maxTurns, cfg.maxTurns);
  const timeoutS = Math.min(intIn(body, 'timeout_s', 10, 3600, 180), limits.maxTimeoutS, cfg.maxTimeoutS);

  let maxBudgetUsd = null;
  if (body.max_budget_usd !== undefined && body.max_budget_usd !== null) {
    const b = body.max_budget_usd;
    if (typeof b !== 'number' || !Number.isFinite(b) || b <= 0 || b > 1000) throw new ValidationError('max_budget_usd', 'a number in (0, 1000]');
    maxBudgetUsd = b;
  }

  return {
    runId,
    userId,
    kind,
    model,
    effort,
    credential: { type: cred.type, secret: cred.secret },
    mcp: { url: mcp.url, token: mcp.token },
    callbackKey,
    systemPrompt,
    prompt,
    maxTurns,
    timeoutS,
    maxBudgetUsd,
  };
}
