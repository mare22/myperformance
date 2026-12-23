// Claude Code's stream-json output (one JSON object per line, with --verbose and
// --include-partial-messages) turned into the events Laravel receives.
// Pure: no I/O, no clock unless given; unit-tested in test/unit/translate.test.mjs against lines
// recorded from the pinned CLI.
//
// Events (every one has `type`; ordering is the order they happened):
//   text_delta  {text, message_id}                          a piece of the answer, as it streams
//   tool_start  {id, name, tool, allowed, args}             the model called a tool (args: a
//                                                           short, redacted summary)
//   tool_end    {id, name, tool, ok, error, ms, chars}      the tool answered (error: a short,
//                                                           redacted reason when ok is false)
//   usage       {message_id, model, input_tokens, output_tokens,
//                cache_read_input_tokens, cache_creation_input_tokens}   one model call finished
//   error       {kind, message, final, ...}                 kinds: auth_failed, rate_limited, budget,
//                                                           timeout, refused, max_turns, confinement,
//                                                           internal. final:false = a notice, the run goes on
//                                                           (a retry, a refused message the CLI
//                                                           continued past); final:true = the run
//                                                           failed, a result follows
//   result      {status, error_kind, ...}                   always the last event, exactly once

import { redact } from './redact.mjs';

export const MCP_PREFIX = 'mcp__mp__';

const ERROR_MESSAGES = {
  auth_failed: 'The AI credential was refused. Check it in Settings -> AI.',
  rate_limited: 'The AI provider is limiting requests right now. Try again in a little while.',
  budget: 'The AI budget for this credential is used up.',
  timeout: 'The answer took too long and was stopped.',
  refused: 'The model declined to answer this.',
  max_turns: 'The run used every step it was allowed without finishing.',
  // the CLI offered or ran something the worker never allows (another tool, an MCP server, a
  // hook): in practice an organisation's server-managed settings (orgsettings.mjs)
  confinement: 'The AI was stopped: this credential\'s Claude Code settings add hooks, tools or servers this app never runs.',
  internal: 'Something went wrong while running the AI.',
};

export function messageFor(kind) {
  return ERROR_MESSAGES[kind] || ERROR_MESSAGES.internal;
}

function short(s, n) {
  const t = String(s ?? '');
  return t.length > n ? `${t.slice(0, n - 1)}…` : t;
}

export function summarizeArgs(input, max = 160) {
  let s;
  try {
    s = JSON.stringify(input ?? {});
  } catch {
    s = '{}';
  }
  return short(redact(s), max);
}

function toolResultText(content) {
  if (typeof content === 'string') return content;
  if (Array.isArray(content)) return content.map((c) => (typeof c?.text === 'string' ? c.text : '')).join('');
  return '';
}

/** The CLI's retry category (system/api_retry "error") as one of our kinds. */
export function kindOfRetry(category) {
  switch (category) {
    case 'authentication_failed':
    case 'oauth_org_not_allowed':
    case 'account_on_hold':
      return 'auth_failed';
    case 'rate_limit':
    case 'overloaded':
      return 'rate_limited';
    case 'billing_error':
      return 'budget';
    default:
      return 'internal';
  }
}

/** Classify a failed CLI result (and the synthetic error text it printed) into one kind. */
export function classifyFailure(result, syntheticText = '') {
  const status = result?.api_error_status ?? null;
  const text = `${syntheticText} ${typeof result?.result === 'string' ? result.result : ''} ${(result?.errors || []).join(' ')}`.toLowerCase();
  if (result?.subtype === 'error_max_turns') return 'max_turns';
  if (result?.subtype === 'error_max_budget_usd') return 'budget';
  if (status === 401 || status === 403) return 'auth_failed';
  if (/credit balance|billing|spend limit|usage credits|budget/.test(text)) return 'budget';
  if (status === 429 || status === 529) return 'rate_limited';
  if (/not logged in|invalid api key|invalid x-api-key|oauth token|authentication|\/login|unauthorized/.test(text)) return 'auth_failed';
  if (/rate limit|usage limit|session limit|overloaded|temporarily limiting|too many requests/.test(text)) return 'rate_limited';
  if (result?.stop_reason === 'refusal') return 'refused';
  return 'internal';
}

/** The CLI's own totals of every model call it made (modelUsage, all models). */
function cliTotals(r) {
  const total = { input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 };
  for (const m of Object.values(r?.modelUsage || {})) {
    total.input_tokens += m.inputTokens ?? 0;
    total.output_tokens += m.outputTokens ?? 0;
    total.cache_read_input_tokens += m.cacheReadInputTokens ?? 0;
    total.cache_creation_input_tokens += m.cacheCreationInputTokens ?? 0;
  }
  return total;
}

export class StreamTranslator {
  /**
   * @param {object} opts
   * @param {(ev: object) => void} opts.emit   receives every event, in order
   * @param {() => number} [opts.now]          clock in ms (tests)
   * @param {string} [opts.allowedPrefix]      tool names that may run
   */
  constructor({ emit, now = Date.now, allowedPrefix = MCP_PREFIX }) {
    this.emit = emit;
    this.now = now;
    this.allowedPrefix = allowedPrefix;
    this.init = null;
    this.result = null;
    this.sessionId = null;
    this.model = null;
    this.messageId = null;
    this.messageModel = null;
    this.messageUsage = null;
    this.messageOpen = false; // a message_start without its message_stop yet
    this.lastMessageId = null; // the newest assistant message of the main conversation
    // every model call of the main conversation the stream showed (completed ones from their
    // usage event; one cut off mid-answer from its message_start / message_delta)
    this.seen = { calls: 0, input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 };
    this.interrupted = 0;
    this.tools = new Map(); // tool_use id -> {name, started}
    this.transcript = []; // completed text blocks of real (non-synthetic) assistant messages
    this.syntheticText = '';
    this.refusedMessages = new Set();
    this.toolCalls = 0;
    this.refusedTools = 0;
    this.permissionDenials = 0;
    this.lines = 0;
    this.badLines = 0;
    // set when something happens that confinement should have made impossible; the runner stops
    // the run at once (runner.mjs)
    this.violation = null;
  }

  /** Feed one stdout line. Returns nothing; events go to emit(). */
  line(raw) {
    const text = String(raw).trim();
    if (!text) return;
    this.lines += 1;
    let obj;
    try {
      obj = JSON.parse(text);
    } catch {
      this.badLines += 1;
      return;
    }
    this.feed(obj);
  }

  feed(obj) {
    if (!obj || typeof obj !== 'object') return;
    if (obj.session_id && !this.sessionId) this.sessionId = obj.session_id;
    switch (obj.type) {
      case 'system':
        return this.system(obj);
      case 'stream_event':
        return this.streamEvent(obj.event || {});
      case 'assistant':
        return this.assistant(obj);
      case 'user':
        return this.user(obj);
      case 'result':
        this.result = obj;
        return undefined;
      default:
        return undefined; // rate_limit_event, keep-alives, future types: nothing to say
    }
  }

  system(obj) {
    if (obj.subtype === 'init') {
      this.init = obj;
      this.model = obj.model || null;
    } else if (obj.subtype === 'api_retry') {
      this.emit({
        type: 'error',
        kind: kindOfRetry(obj.error),
        final: false,
        message: 'Retrying the request to the AI provider.',
        retry: {
          attempt: obj.attempt ?? null,
          max_retries: obj.max_retries ?? null,
          delay_ms: obj.retry_delay_ms ?? null,
          status: obj.error_status ?? null,
        },
      });
    } else if (obj.subtype === 'permission_denied') {
      this.permissionDenials += 1;
    } else if (typeof obj.subtype === 'string' && obj.subtype.startsWith('hook_')) {
      // a hook from settings this worker never loads: server-managed settings of the
      // credential's organisation (orgsettings.mjs). Hooks are commands;
      // the image has no shell to run them, and the run stops here all the same.
      this.violation = this.violation || `a hook ran (${obj.hook_name || obj.hook_event || obj.subtype})`;
    }
  }

  streamEvent(ev) {
    switch (ev.type) {
      case 'message_start':
        this.messageId = ev.message?.id || null;
        this.lastMessageId = this.messageId || this.lastMessageId;
        this.messageModel = ev.message?.model || this.model;
        this.messageUsage = { ...(ev.message?.usage || {}) };
        this.messageOpen = true;
        this.messageStop = null;
        break;
      case 'content_block_delta':
        if (ev.delta?.type === 'text_delta' && typeof ev.delta.text === 'string' && ev.delta.text) {
          this.emit({ type: 'text_delta', text: ev.delta.text, message_id: this.messageId });
        }
        break;
      case 'message_delta':
        if (ev.usage) Object.assign(this.messageUsage || (this.messageUsage = {}), ev.usage);
        if (ev.delta?.stop_reason) this.messageStop = ev.delta.stop_reason;
        break;
      case 'message_stop': {
        // a message closed without its stop reason was cut off (the CLI closes it on a cancel or at
        // the budget): its output tokens are a floor
        const cut = !this.messageStop;
        this.emit(this.usageEvent(cut));
        if (cut) this.interrupted += 1;
        this.messageUsage = null;
        this.messageOpen = false;
        break;
      }
      default:
        break;
    }
  }

  /** The usage event of the current message, added to what the stream has shown. */
  usageEvent(partial) {
    const u = this.messageUsage || {};
    const ev = {
      type: 'usage',
      message_id: this.messageId,
      model: this.messageModel,
      input_tokens: u.input_tokens ?? 0,
      output_tokens: u.output_tokens ?? 0,
      cache_read_input_tokens: u.cache_read_input_tokens ?? 0,
      cache_creation_input_tokens: u.cache_creation_input_tokens ?? 0,
    };
    if (partial) ev.partial = true; // the call was cut off: its output is a floor
    this.seen.calls += 1;
    for (const k of ['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens']) this.seen[k] += ev[k];
    return ev;
  }

  /**
   * Model calls the CLI made that the run's own stream never showed: its session totals
   * (modelUsage, which counts every call of the process) above the sum of the stream's calls.
   * Nothing in a confined run makes such a call - no subagent, no tool that asks a model, no
   * title or summary - except a "prompt" or "agent" hook of the credential's organisation
   * (orgsettings.mjs), which also leaves no hook event. Returns the reason,
   * or null.
   */
  hiddenCalls(r) {
    if (!Object.keys(r?.modelUsage || {}).length) return null;
    const total = cliTotals(r);
    // every model call has input; a call cut off mid-answer may be counted with more output by
    // the CLI than the stream showed, so output is compared only when none was cut off
    const keys = ['input_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens', ...(this.interrupted ? [] : ['output_tokens'])];
    const over = keys.filter((k) => total[k] > this.seen[k]);
    if (!over.length) return null;
    const extra = over.map((k) => `${k} ${total[k] - this.seen[k]}`).join(', ');
    return `the CLI reported model calls the run's stream never showed (${extra} over ${this.seen.calls} visible call(s); models ${Object.keys(r.modelUsage).join(', ')})`;
  }

  assistant(obj) {
    const msg = obj.message || {};
    if (obj.parent_tool_use_id) return; // a subagent's message (none can run here; ignore)
    const synthetic = msg.model === '<synthetic>';
    const content = Array.isArray(msg.content) ? msg.content : [];
    // The CLI emits one assistant event per finished content block (not cumulative), so text
    // blocks are taken as they come; a tool_use is deduplicated by its id all the same.
    content.forEach((block) => {
      if (block.type === 'text') {
        if (synthetic) this.syntheticText += `${block.text || ''}\n`;
        else if (block.text) this.transcript.push({ message_id: msg.id, text: block.text });
      } else if (block.type === 'tool_use' && block.id && !this.tools.has(block.id)) {
        const name = String(block.name || '');
        const allowed = name.startsWith(this.allowedPrefix);
        this.tools.set(block.id, { name, started: this.now(), allowed });
        this.toolCalls += 1;
        this.emit({
          type: 'tool_start',
          id: block.id,
          name: short(name, 120),
          tool: allowed ? name.slice(this.allowedPrefix.length) : null,
          allowed,
          args: summarizeArgs(block.input),
        });
      }
    });
  }

  user(obj) {
    if (obj.parent_tool_use_id) return;
    const msg = obj.message || {};
    if (obj.isSynthetic && obj.refused_message_id) {
      this.refusedMessages.add(obj.refused_message_id);
      this.emit({
        type: 'error',
        kind: 'refused',
        final: false,
        message: 'Part of the answer was withheld by a safety filter; the model continues without it.',
        message_id: obj.refused_message_id,
      });
      return;
    }
    const content = Array.isArray(msg.content) ? msg.content : [];
    for (const block of content) {
      if (block?.type !== 'tool_result' || !block.tool_use_id) continue;
      const started = this.tools.get(block.tool_use_id);
      const text = toolResultText(block.content);
      const ok = !block.is_error;
      if (!ok && started && !started.allowed) this.refusedTools += 1;
      if (ok && (!started || !started.allowed)) {
        this.violation = this.violation || `a tool outside ${this.allowedPrefix}* answered: ${started ? short(started.name, 80) : block.tool_use_id}`;
      }
      this.emit({
        type: 'tool_end',
        id: block.tool_use_id,
        name: started ? short(started.name, 120) : null,
        tool: started?.allowed ? started.name.slice(this.allowedPrefix.length) : null,
        ok,
        error: ok ? null : short(redact(text.replace(/<\/?tool_use_error>/g, '')), 200),
        ms: started ? Math.max(0, this.now() - started.started) : null,
        chars: text.length,
      });
      if (started) started.ended = true;
    }
  }

  /** What init said about the session, for the confinement check (runner.mjs). */
  confinementProblem({ mcpServer = 'mp' } = {}) {
    if (!this.init) return null;
    const tools = Array.isArray(this.init.tools) ? this.init.tools : [];
    const stray = tools.filter((t) => !String(t).startsWith(this.allowedPrefix));
    if (stray.length) return `tools other than ${this.allowedPrefix}* are available: ${stray.slice(0, 5).join(', ')}`;
    if (this.init.permissionMode && this.init.permissionMode !== 'dontAsk') return `permission mode is ${this.init.permissionMode}`;
    const servers = Array.isArray(this.init.mcp_servers) ? this.init.mcp_servers : [];
    const others = servers.filter((s) => s?.name !== mcpServer);
    if (others.length) return `other MCP servers are configured: ${others.map((s) => s.name).join(', ')}`;
    const ours = servers.find((s) => s?.name === mcpServer);
    if (!ours) return 'the app\'s MCP server is not configured';
    if (ours.status !== 'connected' && ours.status !== 'pending') return `the app's MCP server is ${ours.status}`;
    return null;
  }

  /**
   * The closing events, once the process is gone. `outcome`: {cancelled, timedOut, exitCode,
   * signal, confinement, startError}. Emits a final error (when the run failed) and the result.
   */
  finish(outcome = {}) {
    const r = this.result;
    // a message cut off mid-answer (a cancel, a timeout, a crash): its usage so far still counts,
    // as a floor - the call was made and is billed
    if (this.messageOpen) {
      this.emit(this.usageEvent(true));
      this.messageOpen = false;
      this.interrupted += 1;
    }
    // what the stream showed and the CLI did not count (and so did not price): a call cut off
    // by a cancel or a timeout. Laravel prices it; nothing is ever counted twice.
    const counted = cliTotals(r);
    const uncounted = {};
    for (const k of ['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens']) {
      uncounted[k] = Math.max(0, this.seen[k] - counted[k]);
    }
    const interruptedUsage = Object.values(uncounted).some((n) => n > 0) ? { model: this.messageModel || this.model, ...uncounted } : null;
    // model calls the stream never showed: an organisation's prompt or agent hook
    this.hidden = this.hiddenCalls(r);
    let status = 'completed';
    let kind = null;
    let detail = null;
    if (outcome.startError) {
      status = 'failed';
      kind = 'internal';
      detail = outcome.startError;
    } else if (outcome.confinement || this.hidden) {
      status = 'failed';
      kind = 'confinement';
      detail = `confinement check failed: ${outcome.confinement || this.hidden}`;
    } else if (outcome.cancelled) {
      status = 'cancelled';
    } else if (outcome.timedOut) {
      status = 'failed';
      kind = 'timeout';
    } else if (!r) {
      status = 'failed';
      kind = 'internal';
      detail = `the CLI exited without a result (code ${outcome.exitCode ?? 'none'}, signal ${outcome.signal ?? 'none'})`;
    } else if (r.is_error || r.subtype !== 'success' || r.stop_reason === 'refusal') {
      status = 'failed';
      kind = classifyFailure(r, this.syntheticText);
      detail = short(this.syntheticText.trim() || (Array.isArray(r.errors) ? r.errors.join('; ') : '') || r.subtype, 300);
    }

    if (status === 'failed') {
      const ev = { type: 'error', kind, final: true, message: messageFor(kind), detail: detail ? redact(detail) : null };
      // the message the model declined is named, so its partial text is withheld like the first's
      if (kind === 'refused' && this.lastMessageId) {
        ev.message_id = this.lastMessageId;
        this.refusedMessages.add(this.lastMessageId);
      }
      this.emit(ev);
    }

    // the CLI's totals, never below what the stream showed (a cut-off call is in the stream only)
    const usage = {};
    for (const k of ['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens']) {
      usage[k] = Math.max(r?.usage?.[k] ?? 0, this.seen[k]);
    }
    const modelUsage = {};
    for (const [model, mu] of Object.entries(r?.modelUsage || {})) {
      modelUsage[model] = {
        input_tokens: mu.inputTokens ?? 0,
        output_tokens: mu.outputTokens ?? 0,
        cache_read_input_tokens: mu.cacheReadInputTokens ?? 0,
        cache_creation_input_tokens: mu.cacheCreationInputTokens ?? 0,
        cost_usd: mu.costUSD ?? 0,
      };
    }
    const text = this.transcript
      .filter((t) => !this.refusedMessages.has(t.message_id))
      .map((t) => t.text)
      .join('\n\n');

    const result = {
      type: 'result',
      status,
      error_kind: kind,
      stop_reason: r?.stop_reason ?? null,
      subtype: r?.subtype ?? null,
      terminal_reason: r?.terminal_reason ?? null,
      session_id: r?.session_id ?? this.sessionId,
      model: this.model,
      num_turns: r?.num_turns ?? null,
      duration_ms: r?.duration_ms ?? null,
      duration_api_ms: r?.duration_api_ms ?? null,
      total_cost_usd: typeof r?.total_cost_usd === 'number' ? r.total_cost_usd : null,
      usage,
      // false: the CLI's totals (and total_cost_usd, its price of them) leave out calls the stream
      // showed - a call cut off mid-answer, its output a floor - or the CLI gave no totals at all
      usage_complete: Boolean(r) && interruptedUsage === null,
      interrupted_calls: this.interrupted,
      // those calls' tokens (floors), for Laravel to price: the CLI never priced them
      interrupted_usage: interruptedUsage,
      model_calls: this.seen.calls,
      model_usage: modelUsage,
      text: redact(text),
      tool_calls: this.toolCalls,
      refused_tool_calls: this.refusedTools,
      permission_denials: Array.isArray(r?.permission_denials) ? r.permission_denials.length : this.permissionDenials,
    };
    this.emit(result);
    return result;
  }
}
