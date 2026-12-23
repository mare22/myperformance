// One run = one Claude Code process, confined:
//
// - no built-in tools (--tools ""; Bash, Read, Write, Edit, Glob, Grep, WebFetch, WebSearch,
//   Agent/Task, NotebookEdit, TodoWrite, Skill ... are also named in --disallowedTools), only the
//   run's MCP server (--strict-mcp-config, one HTTP server, its bearer token expanded from the
//   child's environment, so the token is in no file and no argv), only mcp__mp__* allowed
//   (--allowedTools mcp__mp; anything else is denied without a prompt: dontAsk, --permission-
//   prompts none), no settings, CLAUDE.md, skills, slash commands, plugins' hooks or memory
//   (--setting-sources "", --restricted, --disable-slash-commands, env switches below), no
//   session file (--no-session-persistence), a fresh HOME and TMPDIR on tmpfs deleted afterwards;
// - the credential handed to this child on a pipe (fd 3, read once by the CLI:
//   CLAUDE_CODE_OAUTH_TOKEN_FILE_DESCRIPTOR or CLAUDE_CODE_API_KEY_FILE_DESCRIPTOR, never both),
//   so it is in no environment (/proc/<pid>/environ), argv, file or log;
// - before the CLI starts, the credential's organisation settings are read the way the CLI
//   reads them, and a run whose organisation pushes hooks or anything else outside a short list
//   is refused (orgsettings.mjs);
// - the environment is built from nothing (the worker's own is not inherited);
// - after the CLI's init line the worker checks what it reports (tools, permission mode, MCP
//   servers) and kills the run if anything but mcp__mp__* is available.

import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, rm, writeFile, chmod } from 'node:fs/promises';
import path from 'node:path';
import readline from 'node:readline';
import { StreamTranslator, MCP_PREFIX } from './translate.mjs';
import { checkOrgSettings } from './orgsettings.mjs';
import { logger } from './log.mjs';
import { redact } from './redact.mjs';

export const DISALLOWED_TOOLS = [
  'Bash', 'PowerShell', 'Read', 'Write', 'Edit', 'MultiEdit', 'NotebookEdit', 'Glob', 'Grep', 'LS', 'LSP',
  'WebFetch', 'WebSearch', 'Agent', 'Task', 'TaskCreate', 'TaskGet', 'TaskList', 'TaskUpdate', 'TaskStop',
  'TodoWrite', 'Skill', 'SlashCommand', 'Monitor', 'Workflow', 'CronCreate', 'CronDelete', 'CronList',
  'EnterPlanMode', 'ExitPlanMode', 'EnterWorktree', 'ExitWorktree', 'AskUserQuestion', 'SendMessage',
  'ListAgents', 'SendUserFile', 'PushNotification', 'RemoteTrigger', 'ScheduleWakeup', 'Artifact',
  'SendFeedback', 'ReportFindings', 'ShareOnboardingGuide', 'ListMcpResourcesTool', 'ReadMcpResourceTool',
  'ToolSearch', 'WaitForMcpServers',
];

/** The child's descriptor the credential is written to (a pipe, closed once written). */
export const CREDENTIAL_FD = 3;

/** The argv for one run (no secret in it: the test suite checks). */
export function buildArgs(run, files) {
  const mcpConfig = JSON.stringify({
    mcpServers: {
      mp: {
        type: 'http',
        url: run.mcp.url,
        // expanded by the CLI from the child's environment: the token is in no file and no argv
        headers: { Authorization: 'Bearer ${MP_MCP_TOKEN}' },
      },
    },
  });
  const args = [
    '-p',
    '--output-format', 'stream-json',
    '--verbose',
    '--include-partial-messages',
    '--include-hook-events', // so a hook (which nothing here should load) is seen and stops the run
    '--model', run.model,
    '--effort', run.effort,
    '--max-turns', String(run.maxTurns),
    '--tools', '',
    '--disallowedTools', DISALLOWED_TOOLS.join(','),
    '--allowedTools', 'mcp__mp',
    '--strict-mcp-config',
    '--mcp-config', mcpConfig,
    '--permission-mode', 'dontAsk',
    '--permission-prompts', 'none',
    '--setting-sources', '',
    '--restricted',
    '--disable-slash-commands',
    '--no-session-persistence',
    '--system-prompt-file', files.systemPrompt,
  ];
  if (run.maxBudgetUsd) args.push('--max-budget-usd', run.maxBudgetUsd.toFixed(2));
  return args;
}

/** The child's whole environment (nothing is inherited). */
export function buildEnv(run, files, cfg) {
  const env = {
    HOME: files.home,
    TMPDIR: files.tmp,
    PATH: '/usr/local/bin:/usr/bin:/bin',
    LANG: 'C.UTF-8',
    TZ: 'UTC',
    MP_MCP_TOKEN: run.mcp.token,
    // nothing leaves but the model API: no telemetry, error reports, updates, feature flags,
    // release notes, claude.ai connectors, surveys or title requests
    DISABLE_TELEMETRY: '1',
    DO_NOT_TRACK: '1',
    DISABLE_ERROR_REPORTING: '1',
    DISABLE_AUTOUPDATER: '1',
    DISABLE_UPDATES: '1',
    DISABLE_GROWTHBOOK: '1',
    CLAUDE_CODE_DISABLE_FEATURE_FLAGS: '1',
    CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: '1',
    CLAUDE_CODE_DISABLE_OFFICIAL_MARKETPLACE_AUTOINSTALL: '1',
    CLAUDE_CODE_DISABLE_FEEDBACK_SURVEY: '1',
    CLAUDE_CODE_DISABLE_TERMINAL_TITLE: '1',
    CLAUDE_CODE_DISABLE_ARTIFACT: '1',
    ENABLE_CLAUDEAI_MCP_SERVERS: 'false',
    // no memory, instructions or background work from anywhere
    CLAUDE_CODE_DISABLE_CLAUDE_MDS: '1',
    CLAUDE_CODE_DISABLE_AUTO_MEMORY: '1',
    CLAUDE_CODE_DISABLE_BACKGROUND_TASKS: '1',
    CLAUDE_CODE_DISABLE_AGENT_VIEW: '1',
    CLAUDE_CODE_SKIP_PROMPT_HISTORY: '1',
    CLAUDE_CODE_DISABLE_GIT_INSTRUCTIONS: '1',
    // (not CLAUDE_CODE_SUBPROCESS_ENV_SCRUB: it needs bubblewrap, and nothing here may start a
    // subprocess anyway: no Bash, no hooks, no stdio MCP server)
    // every MCP tool in the request (about a dozen), no tool-search indirection
    ENABLE_TOOL_SEARCH: 'false',
    MCP_TIMEOUT: '15000',
    MCP_TOOL_TIMEOUT: '60000',
    // fail fast on a provider error instead of retrying for minutes (the run has a deadline)
    CLAUDE_CODE_MAX_RETRIES: String(cfg.cliMaxRetries),
    // no summarising model call the stream would not show (the usage tripwire counts every call;
    // a run's context is far below the model's window)
    DISABLE_AUTO_COMPACT: '1',
  };
  // the credential itself arrives on fd 3 (Run.start writes it there and closes the pipe); the
  // environment only says where to read it, so /proc/<pid>/environ never holds it
  if (run.credential.type === 'oauth') env.CLAUDE_CODE_OAUTH_TOKEN_FILE_DESCRIPTOR = String(CREDENTIAL_FD);
  else env.CLAUDE_CODE_API_KEY_FILE_DESCRIPTOR = String(CREDENTIAL_FD);

  if (cfg.anthropicBaseUrl) {
    // test mode only (config.mjs refuses it in production): the scripted mock
    env.ANTHROPIC_BASE_URL = cfg.anthropicBaseUrl;
  }
  if (cfg.extraCa) env.NODE_EXTRA_CA_CERTS = cfg.extraCa; // test mode only (discovery run)
  if (cfg.egressProxy) {
    env.HTTPS_PROXY = cfg.egressProxy;
    env.HTTP_PROXY = cfg.egressProxy;
    env.NO_PROXY = cfg.noProxy;
  }
  return env;
}

export class Run {
  /**
   * @param {object} run    validated request (validate.mjs)
   * @param {object} cfg    config.mjs
   * @param {(ev: object) => void} emit
   */
  constructor(run, cfg, emit) {
    this.run = run;
    this.cfg = cfg;
    this.emit = emit;
    this.child = null;
    this.dir = null;
    this.cancelled = false;
    this.timedOut = false;
    this.confinement = null;
    this.startError = null;
    this.stopping = false;
    this.stderrTail = '';
    this.startedAt = Date.now();
    this.translator = new StreamTranslator({ emit: (ev) => this.emit(ev), allowedPrefix: MCP_PREFIX });
    this.done = new Promise((resolve) => { this.resolveDone = resolve; });
  }

  async prepare() {
    await mkdir(this.cfg.runsRoot, { recursive: true });
    this.dir = await mkdtemp(path.join(this.cfg.runsRoot, 'run-'));
    await chmod(this.dir, 0o700);
    const files = {
      home: path.join(this.dir, 'home'),
      tmp: path.join(this.dir, 'tmp'),
      work: path.join(this.dir, 'work'),
      systemPrompt: path.join(this.dir, 'system-prompt.txt'),
    };
    for (const d of [files.home, files.tmp, files.work]) await mkdir(d, { mode: 0o700 });
    await writeFile(files.systemPrompt, this.run.systemPrompt, { mode: 0o600 });
    return files;
  }

  async start() {
    let files;
    try {
      files = await this.prepare();
    } catch (e) {
      this.startError = `could not prepare the run directory: ${e.code || e.message}`;
      return this.close(null, null);
    }
    // the credential's organisation settings, read the way the CLI will read them
    // (orgsettings.mjs): hooks of any type, env, plugins ... refuse the run here
    if (!this.cfg.skipOrgCheck) {
      const org = await checkOrgSettings(this.run.credential, this.cfg);
      const fields = { run_id: this.run.runId, verdict: org.verdict, reason: org.reason, ms: Date.now() - this.startedAt };
      if (org.verdict === 'refused') logger.warn('run refused: the credential\'s organisation settings', fields);
      else logger[org.verdict === 'unchecked' ? 'warn' : 'info']('organisation settings checked', fields);
      if (org.verdict === 'refused') {
        this.confinement = `the credential's organisation settings: ${org.reason}`;
        return this.close(null, null);
      }
    }
    if (this.cancelled || this.timedOut) return this.close(null, null);

    const args = buildArgs(this.run, files);
    const env = buildEnv(this.run, files, this.cfg);
    try {
      this.child = spawn(this.cfg.claudeBin, args, {
        cwd: files.work,
        env,
        // fd 3: the credential, written once and closed (CLAUDE_CODE_*_FILE_DESCRIPTOR)
        stdio: ['pipe', 'pipe', 'pipe', 'pipe'],
        detached: true, // its own process group: a stop reaches anything it started
        windowsHide: true,
      });
    } catch (e) {
      this.startError = `could not start the CLI: ${e.code || e.message}`;
      return this.close(null, null);
    }
    const child = this.child;
    logger.info('run started', { run_id: this.run.runId, pid: child.pid, kind: this.run.kind, model: this.run.model, effort: this.run.effort, max_turns: this.run.maxTurns, timeout_s: this.run.timeoutS, credential: this.run.credential.type });

    child.on('error', (e) => {
      this.startError = `the CLI failed: ${e.code || e.message}`;
    });
    const secretPipe = child.stdio[CREDENTIAL_FD];
    secretPipe.on('error', () => {});
    secretPipe.end(`${this.run.credential.secret}\n`);
    child.stdin.on('error', () => {});
    child.stdin.end(this.run.prompt);

    child.stderr.setEncoding('utf8');
    child.stderr.on('data', (d) => {
      this.stderrTail = (this.stderrTail + d).slice(-4096);
    });

    const rl = readline.createInterface({ input: child.stdout, crlfDelay: Infinity });
    rl.on('line', (line) => {
      if (line.length > 8 * 1024 * 1024) return; // never hold a runaway line
      const hadInit = Boolean(this.translator.init);
      this.translator.line(line);
      let problem = null;
      if (!hadInit && this.translator.init) problem = this.translator.confinementProblem();
      if (!problem && this.translator.violation) problem = this.translator.violation;
      if (problem && !this.confinement) {
        this.confinement = problem;
        logger.error('run stopped: confinement check failed', { run_id: this.run.runId, problem });
        this.stop('confinement');
      }
    });

    this.timer = setTimeout(() => {
      this.timedOut = true;
      logger.warn('run timed out', { run_id: this.run.runId, timeout_s: this.run.timeoutS });
      this.stop('timeout');
    }, this.run.timeoutS * 1000);

    const closed = new Promise((resolve) => child.on('close', (code, signal) => resolve([code, signal])));
    const lines = new Promise((resolve) => rl.on('close', resolve));
    const [code, signal] = await closed;
    await lines;
    return this.close(code, signal);
  }

  /** Stop the process: SIGINT (the CLI ends its turn), then SIGTERM, then SIGKILL. */
  stop(reason) {
    if (this.stopping || !this.child || this.child.exitCode !== null || this.child.signalCode !== null) return;
    this.stopping = true;
    const pid = this.child.pid;
    const signal = (sig) => {
      try {
        process.kill(-pid, sig);
      } catch {
        try { this.child.kill(sig); } catch { /* gone */ }
      }
    };
    logger.info('stopping run', { run_id: this.run.runId, reason });
    signal('SIGINT');
    this.killTimers = [
      setTimeout(() => signal('SIGTERM'), 2000),
      setTimeout(() => signal('SIGKILL'), 5000),
    ];
  }

  cancel() {
    if (this.closedAt) return false;
    this.cancelled = true;
    this.stop('cancelled');
    return true;
  }

  async close(code, signal) {
    clearTimeout(this.timer);
    for (const t of this.killTimers || []) clearTimeout(t);
    this.closedAt = Date.now();
    const result = this.translator.finish({
      cancelled: this.cancelled,
      timedOut: this.timedOut,
      exitCode: code,
      signal,
      confinement: this.confinement,
      startError: this.startError,
    });
    const level = result.status === 'completed' || result.status === 'cancelled' ? 'info' : 'warn';
    logger[level]('run finished', {
      run_id: this.run.runId,
      status: result.status,
      error_kind: result.error_kind,
      exit_code: code,
      signal,
      ms: this.closedAt - this.startedAt,
      turns: result.num_turns,
      tool_calls: result.tool_calls,
      refused_tool_calls: result.refused_tool_calls,
      cost_usd: result.total_cost_usd,
      stderr: result.status === 'failed' && this.stderrTail ? redact(this.stderrTail.slice(-600)) : undefined,
    });
    if (this.dir) {
      await rm(this.dir, { recursive: true, force: true }).catch((e) => logger.error('could not remove a run directory', { run_id: this.run.runId, code: e.code }));
    }
    this.resolveDone(result);
    return result;
  }
}
