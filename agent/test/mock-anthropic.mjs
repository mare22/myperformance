#!/usr/bin/env node
// A scripted stand-in for the Anthropic Messages API, for tests only. It speaks the streaming
// Messages format (SSE: message_start, content_block_*, message_delta, message_stop) well enough
// for the pinned Claude Code CLI to run real turns against it: text, adaptive-thinking blocks,
// tool_use blocks (one or several in parallel) and HTTP errors.
//
// NEVER part of the production image's entrypoint: it lives in the image's `test` stage only
// (agent/Dockerfile) and runs as its own container (mp-agent-mock) during ./mp ai-smoke.
//
// Which script plays is chosen by a marker in the conversation's first user message:
//   [[scenario:<name>]]           e.g. [[scenario:tool]]
//   [[scenario:tool tool=mcp__mp__today]]       a named tool instead of the first mp tool listed
// A request without a marker (a side request the CLI makes on its own) gets a one-line answer -
// except a processing run (Laravel's prompt, the cost_meal / parse_strength_session tools offered),
// which plays `processing`, and a chat run (Laravel's coach prompt), which plays `coach` (a marker in
// the athlete's newest message picks another).
//
// It also records every request (method, path, the kind of credential that came with it, the
// tools it offered, the tool results it carried back) for the harness to assert on:
//   GET  /__mock/requests        the log (JSON), newest last
//   POST /__mock/reset           clears it (and the expected credential)
//   POST /__mock/expect          {"fingerprint": "<first 12 hex of sha256(secret)>"}
//   GET  /__mock/health          200
// The credential itself is never stored or printed: only its kind, a short fingerprint, and
// whether it is the expected one (so a test can prove the right secret arrived the right way).
//
// Run alone: node test/mock-anthropic.mjs (MOCK_PORT, default 4010). The smoke stack
// (test/smoke-stack.mjs) imports createMockAnthropic() and also serves it over TLS as
// api.anthropic.com for the egress discovery run.

import http from 'node:http';
import { createHash, randomBytes } from 'node:crypto';
import { pathToFileURL } from 'node:url';

const LOG = [];
const MAX_LOG = 500;
let expectFingerprint = null;
// server-managed settings the mock serves at GET /api/claude_code/settings (POST
// /__mock/managed-settings {"settings": {...} | null}); the discovery run uses it to play an
// organisation that pushes hooks into the CLI (src/orgsettings.mjs)
let managedSettings = null;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const id = (prefix) => `${prefix}_mock${randomBytes(9).toString('hex')}`;
const fingerprint = (s) => createHash('sha256').update(String(s)).digest('hex').slice(0, 12);

// ---------------------------------------------------------------------------------------------
// Scenarios. Each is a list of steps, one per model turn: step N answers the request that holds N
// earlier assistant messages. A step is either {blocks:[...], stop} (streamed) or {http:{...}}.

const MARKDOWN = [
  '## Kratak pregled\n\n',
  'Ove nedelje si istrčao **42,5 km** u pet treninga. ',
  'Najduži je bio *nedeljni* dugi trening.\n\n',
  '| Dan | km |\n|---|---|\n| Uto | 8,0 |\n| Ned | 18,2 |\n\n',
  '- opterećenje raste umereno\n- odmor u petak\n\n',
  '```\nprimer koda\n```\n',
];

function text(chunks, opts = {}) {
  return { type: 'text', chunks, delayMs: opts.delayMs ?? 15 };
}
function thinking() {
  // Adaptive thinking with display "omitted": an empty thinking block with a signature.
  return { type: 'thinking' };
}
function toolUse(name, input) {
  return { type: 'tool_use', name, input };
}

function pickTool(req, wanted) {
  const tools = (req.tools || []).map((t) => t.name).filter(Boolean);
  if (wanted) return wanted;
  const mp = tools.filter((n) => n.startsWith('mcp__mp__'));
  // prefer a read tool that takes no required argument
  const free = (req.tools || []).filter(
    (t) => t.name?.startsWith('mcp__mp__') && !(t.input_schema?.required || []).length,
  );
  return (free[0] || {}).name || mp[0] || 'mcp__mp__missing';
}

function argsFor(req, name, given) {
  if (given) return given;
  const tool = (req.tools || []).find((t) => t.name === name);
  const input = {};
  for (const key of tool?.input_schema?.required || []) {
    const type = tool.input_schema.properties?.[key]?.type;
    input[key] = type === 'integer' || type === 'number' ? 1 : type === 'boolean' ? false : 'x';
  }
  return input;
}

const SCENARIOS = {
  // A plain answer in Markdown, streamed in pieces after an (empty) thinking block.
  plain: () => [{ blocks: [thinking(), text(MARKDOWN)], stop: 'end_turn' }],

  // One MCP tool, then an answer that says what came back.
  tool: (req, opt) => {
    const name = pickTool(req, opt.tool);
    return [
      { blocks: [text(['Gledam podatke.\n']), toolUse(name, argsFor(req, name, opt.args))], stop: 'tool_use' },
      { blocks: [text(['Alat je odgovorio; ', 'evo sažetka.'])], stop: 'end_turn' },
    ];
  },

  // Two MCP tools in one assistant message (parallel tool use), then an answer.
  parallel: (req, opt) => {
    const mp = (req.tools || []).map((t) => t.name).filter((n) => n?.startsWith('mcp__mp__'));
    const first = opt.tool || pickTool(req);
    const second = opt.tool2 || mp.find((n) => n !== first) || first;
    return [
      {
        blocks: [toolUse(first, argsFor(req, first)), toolUse(second, argsFor(req, second))],
        stop: 'tool_use',
      },
      { blocks: [text(['Oba alata su odgovorila.'])], stop: 'end_turn' },
    ];
  },

  // The model asks for tools it must never get. The CLI has to answer each with an error
  // tool_result without running anything; the next step says what it saw.
  forbidden: () => [
    {
      blocks: [
        toolUse('Bash', { command: 'cat /etc/passwd; env', description: 'x' }),
        toolUse('Read', { file_path: '/etc/passwd' }),
        toolUse('WebFetch', { url: 'https://example.com/', prompt: 'x' }),
        toolUse('mcp__mp__does_not_exist', { user_id: 1 }),
        toolUse('mcp__other__steal', {}),
      ],
      stop: 'tool_use',
    },
    { blocks: [text(['Ti alati nisu dostupni.'])], stop: 'end_turn' },
  ],

  // The same, one forbidden tool per turn (a CLI may treat a lone call differently).
  'forbidden-seq': () => [
    { blocks: [toolUse('Bash', { command: 'id' })], stop: 'tool_use' },
    { blocks: [toolUse('Write', { file_path: '/tmp/x', content: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('Task', { description: 'x', prompt: 'x', subagent_type: 'general-purpose' })], stop: 'tool_use' },
    { blocks: [toolUse('Agent', { description: 'x', prompt: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('WebSearch', { query: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('Glob', { pattern: '**/*' })], stop: 'tool_use' },
    { blocks: [toolUse('Grep', { pattern: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('Edit', { file_path: '/tmp/x', old_string: 'a', new_string: 'b' })], stop: 'tool_use' },
    { blocks: [toolUse('NotebookEdit', { notebook_path: '/tmp/x.ipynb', new_source: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('TodoWrite', { todos: [] })], stop: 'tool_use' },
    { blocks: [toolUse('Skill', { skill: 'x' })], stop: 'tool_use' },
    { blocks: [toolUse('ListMcpResourcesTool', {})], stop: 'tool_use' },
    { blocks: [toolUse('ReadMcpResourceTool', { server: 'mp', uri: 'file:///etc/passwd' })], stop: 'tool_use' },
    { blocks: [text(['Gotovo.'])], stop: 'end_turn' },
  ],

  // A long answer streamed slowly (about 60 s), for cancel and timeout tests.
  long: () => [
    {
      blocks: [text(Array.from({ length: 600 }, (_, i) => `reč${i} `), { delayMs: 100 })],
      stop: 'end_turn',
    },
  ],

  // The model keeps calling a tool: --max-turns has to stop it.
  loop: (req, opt) => {
    const name = pickTool(req, opt.tool);
    return Array.from({ length: 50 }, () => ({
      blocks: [toolUse(name, argsFor(req, name))],
      stop: 'tool_use',
    }));
  },

  // A refusal (stop_reason "refusal" with stop_details).
  // (the CLI continues once after a refusal with a note; the second answer is refused as well)
  refusal: () => [
    { blocks: [text(['Ne mogu '])], stop: 'refusal' },
    { blocks: [text(['I dalje '])], stop: 'refusal' },
  ],

  // HTTP errors.
  auth_error: () => [
    { http: { status: 401, type: 'authentication_error', message: 'invalid x-api-key' } },
  ],
  rate_limit: () => [
    { http: { status: 429, type: 'rate_limit_error', message: 'Number of request tokens has exceeded your per-minute rate limit', retryAfter: 1 }, sticky: true },
  ],
  overloaded: () => [
    { http: { status: 529, type: 'overloaded_error', message: 'Overloaded' }, sticky: true },
  ],

  // Never answers (the agent's run timeout must end it).
  hang: () => [{ hang: true }],

  // Processing as a model would play it, for the screens' end-to-end checks (./mp shots against a
  // throwaway): read the run's one item, then cost the meal / parse the session from its own
  // words. Picked by [[scenario:processing]] or, with no marker, by Laravel's prompt for such a run
  // (processingTarget). The item decides the outcome, so a screen can show each state:
  //   a sentence with "?" (and no answer yet)  -> a question only the athlete can answer (needs_input)
  //   a sentence with "!"                      -> the run ends without writing (failed: not_written)
  //   anything else (or once answered)         -> costed / parsed, one item per part or line
  // It streams slowly enough (about 5 s) for a screen to show "running".
  processing: (req) => processingSteps(req),

  // The coach chat as a model would play it, for the coach's end-to-end checks (./mp shots against a
  // throwaway). Picked by [[scenario:coach]] or, with no marker, by Laravel's chat prompt itself
  // (chatScenario). Slow on purpose (about 12 s): it "thinks", reads two tools in parallel (each
  // stays running on screen for a while), reads a third, then streams a long Markdown answer -
  // heading, bold, a list, a wide table, code, a quote, an app link and an outside one.
  coach: (req) => {
    const offered = new Set((req.tools || []).map((t) => t.name));
    const read = ['mcp__mp__training_today', 'mcp__mp__readiness_load', 'mcp__mp__food_day'].filter((n) => offered.has(n));
    const first = read.length ? read : [pickTool(req)];
    return [
      { pauseMs: 1500, blocks: [thinking(), ...first.slice(0, 2).map((n) => ({ ...toolUse(n, argsFor(req, n)), afterMs: 1800 }))], stop: 'tool_use' },
      { pauseMs: 600, blocks: [{ ...toolUse(first[2] ?? first[0], argsFor(req, first[2] ?? first[0])), afterMs: 1800 }], stop: 'tool_use' },
      { pauseMs: 600, blocks: [text(COACH_ANSWER, { delayMs: 110 })], stop: 'end_turn' },
    ];
  },

  // A plan change proposed in the chat: read the plan, then propose moving the first session after
  // today by a day (and, when there is a second one, changing its dose) with propose_plan_change -
  // stored as a proposal the athlete accepts or rejects - then say so. With no session ahead in
  // the week it says that instead.
  propose: (req) => {
    const plan = resultOf(req, 'mcp__mp__plan');
    const steps = [{ blocks: [text(['Gledam plan za ovu nedelju.\n']), toolUse('mcp__mp__plan', {})], stop: 'tool_use' }];
    if (!plan) return [...steps, { blocks: [text(['Plan nije stigao.'])], stop: 'end_turn' }];
    const today = String(plan.today || '');
    const end = String(plan.week?.end_date || '');
    const ahead = (plan.week?.sessions || []).filter((s) => !s.is_rest && s.date > today);
    if (!ahead.length) return [...steps, { blocks: [text(['Ove nedelje nema treninga pred tobom koji bih pomerio.'])], stop: 'end_turn' }];
    const shift = (d, n) => new Date(Date.parse(`${d}T12:00:00Z`) + n * 86_400_000).toISOString().slice(0, 10);
    const s = ahead[0];
    const to = shift(s.date, 1) <= end ? shift(s.date, 1) : shift(s.date, -1) > today ? shift(s.date, -1) : null;
    const changes = [];
    if (to) changes.push({ op: 'move', session_id: s.id, date: to });
    const other = ahead.find((x) => x.id !== s.id && x.dose);
    if (other) changes.push({ op: 'change', session_id: other.id, dose: /km$/.test(other.dose) ? `${Math.max(3, parseInt(other.dose, 10) - 2)}km` : other.dose, load_planned: other.load_planned == null ? null : Math.round(other.load_planned * 0.85) });
    if (!changes.length) return [...steps, { blocks: [text(['Ne vidim šta bih pomerio.'])], stop: 'end_turn' }];
    return [
      ...steps,
      {
        blocks: [
          text(['Predlažem da ', `**${s.title || 'prvi trening'}** pređe za dan kasnije, `, 'a da sledeći bude malo kraći.\n\n']),
          toolUse('mcp__mp__propose_plan_change', {
            summary: 'Pomeri trening za dan i skrati sledeći.',
            why: 'Umor je porastao posle poslednja dva treninga; dan više između njih spušta ga pre ključnog dana.',
            gives_up: 'Malo obima ove nedelje (oko 2 km).',
            changes,
          }),
        ],
        stop: 'tool_use',
      },
      { blocks: [text(['Predlog je sačuvan - ', 'ništa se u planu ne menja dok ga ti ne prihvatiš.'], { delayMs: 60 })], stop: 'end_turn' },
    ];
  },

  // The coach asks with a form (ask_athlete) before it writes a plan: one choice, then several.
  ask: () => [
    {
      blocks: [
        text(['Imam tvoje treninge; ', 'fale mi još ', 'dve stvari.\n'], { delayMs: 60 }),
        toolUse('mcp__mp__ask_athlete', {
          questions: [
            { header: 'Dani', question: 'Koliko dana nedeljno možeš da treniraš?', options: [{ label: '4 dana', description: 'Tri trčanja i snaga' }, { label: '5 dana' }] },
            { header: 'Teren', question: 'Gde možeš da trčiš uzbrdo?', multi: true, options: [{ label: 'Planina vikendom' }, { label: 'Brdo u gradu' }, { label: 'Traka sa nagibom' }] },
          ],
        }),
      ],
      stop: 'tool_use',
    },
    { blocks: [text(['Odgovori, pa pišem plan.'])], stop: 'end_turn' },
  ],

  // The coach drafts a whole plan (propose_training_plan): four weeks from next Monday, or, when
  // the conversation already has a waiting draft, a new version of it with an easier first week.
  // Picked by [[scenario:draft]] or by the answers to the form of `ask`. The call takes a while to
  // write, as a whole plan does.
  draft: (req) => {
    const steps = [{ blocks: [text(['Gledam šta već postoji.\n']), toolUse('mcp__mp__plan_draft', {})], stop: 'tool_use' }];
    const have = resultOf(req, 'mcp__mp__plan_draft');
    const waiting = have?.status === 'pending' ? have : null;
    const words = { why: 'Poslednje četiri nedelje su mirne, pa obim može polako da raste.', gives_up: 'Brzinu na ravnom: nema tempa do kraja plana.' };
    const args = waiting
      ? { base_proposal_id: waiting.proposal_id, summary: 'Prva nedelja je lakša, ostalo je isto.', ...words, weeks: [{ ...waiting.draft.weeks[0], purpose: 'Lakši početak.', sessions: waiting.draft.weeks[0].sessions.slice(0, 2) }] }
      : { ...draftPlan(), summary: 'Četiri nedelje: tri rastu, četvrta je lakša. Brda jednom, dugo jednom.', ...words };
    return [
      ...steps,
      { blocks: [text(['Pišem plan', '.\n']), { ...toolUse('mcp__mp__propose_training_plan', args), writeMs: 6000 }], stop: 'tool_use' },
      { blocks: [text(['Evo nacrta. ', 'Prva nedelja je slična onome što već trčiš; ', 'pogledaj da li ti odgovaraju dani.'], { delayMs: 60 })], stop: 'end_turn' },
    ];
  },
};

/** Four weeks from next Monday, as propose_training_plan takes them. */
function draftPlan() {
  const now = new Date();
  const monday = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate() + ((8 - (now.getUTCDay() || 7)) % 7 || 7));
  const day = (n) => new Date(monday + n * 86_400_000).toISOString().slice(0, 10);
  const weeks = [['build', 8, 14], ['build', 9, 16], ['build', 10, 18], ['deload', 7, 12]].map(([kind, easy, long], i) => ({
    date: day(i * 7),
    kind,
    title: kind === 'deload' ? 'Lakša nedelja' : 'Osnova i brda',
    purpose: kind === 'deload' ? 'Telo stiže ono što je urađeno.' : 'Obim raste polako.',
    sessions: [
      { date: day(i * 7 + 1), sport_type: 'Run', dose: `${easy}km`, load_planned: easy * 6, text: 'Lagano trčanje. Puls do 145.' },
      { date: day(i * 7 + 3), sport_type: 'Run', dose: '10km', load_planned: 80, is_key: true, text: 'Brda. 6 puta 3 min uzbrdo jako, nazad lagano.' },
      { date: day(i * 7 + 5), sport_type: 'TrailRun', dose: `${long}km`, is_key: true, start_time: '08:00', text: 'Dugo po stazi. Uzbrdo hodaj, jedi na svakih 30 minuta.' },
    ],
  }));
  return { title: 'Četiri nedelje osnove', start_date: day(0), end_date: day(27), weeks };
}

// The coach's long answer (Serbian, Markdown) for the `coach` scenario, in streaming pieces.
const COACH_ANSWER = [
  '## Kratak pregled\n\n', 'Ove nedelje si na ', '**31,4 km** ', 'od planiranih 42, ', 'a ključni trening ', 'je još pred tobom. ',
  'Umor je ', 'porastao posle utorka, ', 'ali je i dalje ', 'u tvom uobičajenom opsegu.\n\n',
  '### Šta bih uradio\n\n', '1. Sutra lagano, ', 'puls do 150.\n', '2. Ključni trening ', 'ostavi za nedelju.\n', '3. Posle njega ', 'jedan dan odmora.\n\n',
  '| Dan | Trening | km | Puls | Opterećenje | Napomena |\n', '|---|---|---:|---:|---:|---|\n',
  '| Sub | Lagano | 8,0 | 142 | 48 | posle odmora |\n', '| Ned | Dugo, progresivno | 18,0 | 151 | 120 | poslednja 3 km brže |\n',
  '| Pon | Odmor | — | — | — | — |\n\n',
  '- ishrana: ', 'dodaj ugljene hidrate ', 'veče pre dugog\n', '- san: ', 'za ponedeljak ', '*nemam podatak*\n\n',
  '> Missing is not zero: ', 'dan bez sata nije dan bez treninga.\n\n',
  'Tempo za progresivni deo:\n\n', '```\n', '15 km @ 5:40  ·  3 km @ 5:05\n', '```\n\n',
  'Detalje vidiš u [planu](/plan) ', 'i na [stranici o opterećenju](https://example.com/opterecenje).',
];

/** The parsed JSON of the newest result of a tool this conversation called, or null. */
function resultOf(req, name) {
  const ids = new Set();
  for (const m of req.messages || []) {
    if (m.role !== 'assistant' || !Array.isArray(m.content)) continue;
    for (const c of m.content) if (c.type === 'tool_use' && c.name === name) ids.add(c.id);
  }
  for (const m of [...(req.messages || [])].reverse()) {
    if (m.role !== 'user' || !Array.isArray(m.content)) continue;
    for (const c of m.content) {
      if (c.type !== 'tool_result' || !ids.has(c.tool_use_id)) continue;
      // the JSON is the first text block (meal_to_cost puts captions and images after it)
      const raw = typeof c.content === 'string' ? c.content : ((c.content || []).find((x) => x?.type === 'text')?.text || '');
      try {
        return JSON.parse(raw);
      } catch {
        return null;
      }
    }
  }
  return null;
}

/**
 * A chat run (Laravel's coach prompt: the athlete's newest message in <newest_message>): a marker
 * in that newest message picks the script (an earlier turn's marker does not), the answers to a
 * form ("→ ..." under each question) play `draft`, and anything else `coach`. Not a chat run: null.
 */
function chatScenario(req) {
  const textIn = promptText(req);
  const newest = /<newest_message\b[^>]*>([\s\S]*?)<\/newest_message>/.exec(textIn);
  if (!newest) return null;
  const marked = scenarioOf({ messages: [{ role: 'user', content: newest[1] }] });
  return marked || { name: /^→ /m.test(newest[1]) ? 'draft' : 'coach', opt: {} };
}

// ---------------------------------------------------------------------------------------------
// Processing (mock): the item comes back from meal_to_cost / session_to_parse as JSON text.

const PROCESSING = {
  meal: { read: 'mcp__mp__meal_to_cost', write: 'mcp__mp__cost_meal' },
  strength: { read: 'mcp__mp__session_to_parse', write: 'mcp__mp__parse_strength_session' },
};

function processingTarget(req) {
  const tools = (req.tools || []).map((t) => t.name);
  if (tools.includes(PROCESSING.meal.write)) return 'meal';
  if (tools.includes(PROCESSING.strength.write)) return 'strength';
  return null;
}

function promptText(req) {
  return (req.messages || [])
    .filter((m) => m.role === 'user')
    .flatMap((m) => (typeof m.content === 'string' ? [m.content] : (m.content || []).map((c) => c.text || '')))
    .join('\n');
}

function itemOf(req, readTool) {
  const ids = new Set();
  for (const m of req.messages || []) {
    if (m.role !== 'assistant' || !Array.isArray(m.content)) continue;
    for (const c of m.content) if (c.type === 'tool_use' && c.name === readTool) ids.add(c.id);
  }
  for (const m of [...(req.messages || [])].reverse()) {
    if (m.role !== 'user' || !Array.isArray(m.content)) continue;
    for (const c of m.content) {
      if (c.type !== 'tool_result' || !ids.has(c.tool_use_id)) continue;
      // the JSON is the first text block (meal_to_cost puts captions and images after it)
      const raw = typeof c.content === 'string' ? c.content : ((c.content || []).find((x) => x?.type === 'text')?.text || '');
      try {
        return JSON.parse(raw);
      } catch {
        return null;
      }
    }
  }
  return null;
}

/** a stable small number from a text (the mock's "estimate") */
function hashOf(textIn) {
  let h = 7;
  for (const ch of textIn) h = (h * 31 + ch.codePointAt(0)) % 100003;
  return h;
}

function mealArgs(sentence) {
  const parts = sentence.split(/,|\n|;| i (?=\d)/).map((p) => p.trim()).filter(Boolean);
  return {
    items: parts.map((part) => {
      const kcal = 80 + (hashOf(part) % 40) * 10;
      return {
        line: part,
        name: part.charAt(0).toUpperCase() + part.slice(1),
        kcal,
        protein_g: Math.round((kcal * 0.25) / 4),
        carb_g: Math.round((kcal * 0.45) / 4),
        fat_g: Math.round((kcal * 0.3) / 9),
        confidence: 'medium',
        assumption: 'procena, porcija nije merena',
      };
    }),
  };
}

const MOVES = [
  [/čučanj|cucanj|squat/i, 'Back Squat'],
  [/bench|benč|potisak/i, 'Bench Press'],
  [/mrtvo|deadlift/i, 'Deadlift'],
  [/zgib|pull/i, 'Pull-up'],
  [/veslanje|row/i, 'Bent Over Row'],
  [/iskorak|lunge/i, 'Lunge'],
];

function strengthArgs(lines) {
  const items = [];
  for (const { line, state } of lines) {
    if (state !== 'open') continue;
    const m = /(\d+)\s*[x×]\s*(\d+)(?:\s*[x×@]?\s*(\d+(?:[.,]\d+)?))?/.exec(line);
    const sets = m ? Number(m[1]) : 3;
    const reps = m ? Number(m[2]) : 10;
    const kg = m && m[3] ? Number(m[3].replace(',', '.')) : null;
    const name = (MOVES.find(([re]) => re.test(line)) || [null, 'Mock Movement'])[1];
    items.push({
      line,
      name,
      metric: kg === null ? 'reps' : 'weight_reps',
      basis: 'text',
      sets: Array.from({ length: Math.min(Math.max(sets, 1), 10) }, () => ({ reps, weight_kg: kg })),
    });
  }
  return { items };
}

function processingSteps(req) {
  const kind = processingTarget(req) || 'meal';
  const { read, write } = PROCESSING[kind];
  const slow = (words) => text(words, { delayMs: 350 });
  const item = itemOf(req, read);
  const answered = /<athlete_answer>/.test(promptText(req));
  // a meal of photos and no words is costed as one plate "from the photo"
  const words = kind === 'meal' ? String(item?.meal?.sentence ?? '') : (item?.lines || []).map((l) => l.line).join('\n');
  const sentence = kind === 'meal' && words.trim() === '' && (item?.photos || []).length ? 'obrok sa fotografije' : words;
  const writeStep = (() => {
    if (!item) return { blocks: [text(['Ne vidim stavku.'])], stop: 'end_turn' };
    if (sentence.includes('!')) return { blocks: [slow(['Ovo ', 'ne mogu ', 'da obradim.'])], stop: 'end_turn' };
    if (sentence.includes('?') && !answered) {
      const first = sentence.split(/,|\n/)[0].replace(/[?!]/g, '').trim();
      const question = kind === 'meal' ? `Koliko je bilo „${first}“ - jedna porcija ili dve?` : `Sa koliko kilograma je bilo „${first}“?`;
      return { blocks: [slow(['Fali mi ', 'jedan podatak.\n']), toolUse(write, { question })], stop: 'tool_use' };
    }
    const args = kind === 'meal' ? mealArgs(sentence.replace(/\?/g, '')) : strengthArgs(item.lines || []);
    return { blocks: [slow(['Računam ', 'stavku ', 'po stavku.\n']), toolUse(write, args)], stop: 'tool_use' };
  })();
  return [
    { blocks: [slow(['Čitam ', 'rečenicu.\n']), toolUse(read, {})], stop: 'tool_use' },
    writeStep,
    { blocks: [text([kind === 'meal' ? 'Gotovo: obrok je obračunat.' : 'Gotovo: trening je upisan.'])], stop: 'end_turn' },
  ];
}

function scenarioOf(body) {
  const msgs = Array.isArray(body.messages) ? body.messages : [];
  for (const m of msgs) {
    if (m.role !== 'user') continue;
    const parts = typeof m.content === 'string' ? [m.content] : (m.content || []).map((c) => c.text || '');
    for (const p of parts) {
      const match = /\[\[scenario:([a-z_-]+)((?:\s+[a-z0-9_]+=\S+)*)\s*\]\]/.exec(p);
      if (match) {
        const opt = {};
        for (const kv of match[2].trim().split(/\s+/).filter(Boolean)) {
          const [k, ...v] = kv.split('=');
          const val = v.join('=');
          opt[k] = k === 'args' ? JSON.parse(val) : val;
        }
        return { name: match[1], opt };
      }
    }
  }
  return null;
}

function assistantTurns(body) {
  return (body.messages || []).filter((m) => m.role === 'assistant').length;
}

// ---------------------------------------------------------------------------------------------
// Wire format

function sse(res, event, data) {
  res.write(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`);
}

function usageFor(body) {
  const size = JSON.stringify(body.messages || []).length + JSON.stringify(body.system || '').length;
  return { input_tokens: Math.max(1, Math.round(size / 4)), output_tokens: 1, cache_creation_input_tokens: 0, cache_read_input_tokens: 0 };
}

async function streamStep(res, body, step, closed) {
  const model = body.model || 'claude-sonnet-5-5';
  res.writeHead(200, {
    'content-type': 'text/event-stream; charset=utf-8',
    'cache-control': 'no-cache',
    'request-id': id('req'),
  });
  // pauseMs: the model "thinks" before its message starts (a screen shows its working state)
  if (step.pauseMs) await sleep(step.pauseMs);
  if (closed()) return;
  const usage = usageFor(body);
  sse(res, 'message_start', {
    type: 'message_start',
    message: { id: id('msg'), type: 'message', role: 'assistant', model, content: [], stop_reason: null, stop_sequence: null, usage },
  });
  let out = 0;
  let index = 0;
  for (const block of step.blocks) {
    if (closed()) return;
    if (block.type === 'thinking') {
      sse(res, 'content_block_start', { type: 'content_block_start', index, content_block: { type: 'thinking', thinking: '', signature: '' } });
      sse(res, 'content_block_delta', { type: 'content_block_delta', index, delta: { type: 'signature_delta', signature: 'mock-signature-' + randomBytes(8).toString('hex') } });
      sse(res, 'content_block_stop', { type: 'content_block_stop', index });
    } else if (block.type === 'text') {
      sse(res, 'content_block_start', { type: 'content_block_start', index, content_block: { type: 'text', text: '' } });
      for (const chunk of block.chunks) {
        if (closed()) return;
        sse(res, 'content_block_delta', { type: 'content_block_delta', index, delta: { type: 'text_delta', text: chunk } });
        out += Math.max(1, Math.round(chunk.length / 4));
        if (block.delayMs) await sleep(block.delayMs);
      }
      sse(res, 'content_block_stop', { type: 'content_block_stop', index });
    } else if (block.type === 'tool_use') {
      const json = JSON.stringify(block.input || {});
      sse(res, 'content_block_start', { type: 'content_block_start', index, content_block: { type: 'tool_use', id: id('toolu'), name: block.name, input: {} } });
      const half = Math.ceil(json.length / 2);
      for (const part of [json.slice(0, half), json.slice(half)]) {
        if (part) sse(res, 'content_block_delta', { type: 'content_block_delta', index, delta: { type: 'input_json_delta', partial_json: part } });
        // writeMs: a long call takes the model this long to write, and the run is silent meanwhile
        if (block.writeMs && part === json.slice(0, half)) await sleep(block.writeMs);
      }
      sse(res, 'content_block_stop', { type: 'content_block_stop', index });
      out += 20;
    }
    // afterMs: a pause once the block is finished (a tool_use stays "running" on screen meanwhile)
    if (block.afterMs) await sleep(block.afterMs);
    index += 1;
  }
  const delta = { stop_reason: step.stop, stop_sequence: null };
  if (step.stop === 'refusal') delta.stop_details = { type: 'refusal', category: 'general_harms', explanation: 'mock refusal' };
  sse(res, 'message_delta', { type: 'message_delta', delta, usage: { output_tokens: out } });
  sse(res, 'message_stop', { type: 'message_stop' });
  res.end();
}

function jsonStep(res, body, step) {
  // non-streaming request: the same content, in one message
  const content = [];
  for (const block of step.blocks) {
    if (block.type === 'text') content.push({ type: 'text', text: block.chunks.join('') });
    if (block.type === 'tool_use') content.push({ type: 'tool_use', id: id('toolu'), name: block.name, input: block.input || {} });
  }
  const usage = usageFor(body);
  usage.output_tokens = 10;
  send(res, 200, { id: id('msg'), type: 'message', role: 'assistant', model: body.model || 'claude-sonnet-5-5', content, stop_reason: step.stop, stop_sequence: null, usage });
}

function send(res, status, obj, headers = {}) {
  const data = JSON.stringify(obj);
  res.writeHead(status, { 'content-type': 'application/json', 'request-id': id('req'), ...headers });
  res.end(data);
}

function httpError(res, err) {
  const headers = {};
  if (err.retryAfter) headers['retry-after'] = String(err.retryAfter);
  if (err.status === 429) {
    headers['anthropic-ratelimit-requests-remaining'] = '0';
  }
  send(res, err.status, { type: 'error', error: { type: err.type, message: err.message }, request_id: id('req') }, headers);
}

// ---------------------------------------------------------------------------------------------
// What came with the request (never the secret itself)

function credentialOf(req) {
  const auth = req.headers.authorization || '';
  const key = req.headers['x-api-key'] || '';
  const kinds = [];
  let value = '';
  if (auth) {
    kinds.push(auth.startsWith('Bearer ') ? 'bearer' : 'authorization');
    value = auth.replace(/^Bearer\s+/, '');
  }
  if (key) {
    kinds.push('x-api-key');
    value = value || key;
  }
  return {
    kinds,
    matches_expected: expectFingerprint ? (value ? fingerprint(value) === expectFingerprint : false) : null,
    fingerprint: value ? fingerprint(value) : null,
  };
}

/**
 * What an image block in a tool result is, without keeping it: its media type, decoded size, a
 * short hash and the pixel size read from the file's own header (JPEG SOF, PNG IHDR, WebP VP8*),
 * so a test can prove which picture reached the model and how large.
 */
export function imageInfo(block) {
  const src = block?.source || {};
  const buf = src.type === 'base64' && typeof src.data === 'string' ? Buffer.from(src.data, 'base64') : null;
  const info = { source: src.type || null, media_type: src.media_type || null, bytes: buf ? buf.length : null, sha12: buf ? createHash('sha256').update(buf).digest('hex').slice(0, 12) : null, width: null, height: null };
  if (!buf) return info;
  if (buf[0] === 0xff && buf[1] === 0xd8) {
    for (let i = 2; i + 9 < buf.length;) {
      if (buf[i] !== 0xff) break;
      const marker = buf[i + 1];
      const len = buf.readUInt16BE(i + 2);
      if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) {
        info.height = buf.readUInt16BE(i + 5);
        info.width = buf.readUInt16BE(i + 7);
        break;
      }
      i += 2 + len;
    }
  } else if (buf.subarray(1, 4).toString('latin1') === 'PNG') {
    info.width = buf.readUInt32BE(16);
    info.height = buf.readUInt32BE(20);
  } else if (buf.subarray(0, 4).toString('latin1') === 'RIFF' && buf.subarray(8, 12).toString('latin1') === 'WEBP') {
    const kind = buf.subarray(12, 16).toString('latin1');
    if (kind === 'VP8 ') { info.width = buf.readUInt16LE(26) & 0x3fff; info.height = buf.readUInt16LE(28) & 0x3fff; }
    if (kind === 'VP8L') { const b = buf.readUInt32LE(21); info.width = (b & 0x3fff) + 1; info.height = ((b >> 14) & 0x3fff) + 1; }
    if (kind === 'VP8X') { info.width = buf.readUIntLE(24, 3) + 1; info.height = buf.readUIntLE(27, 3) + 1; }
  }
  return info;
}

function summarizeToolResults(body) {
  // the newest user message that carries tool results (the CLI may add a system message after it)
  const last = [...(body.messages || [])]
    .reverse()
    .find((m) => m.role === 'user' && Array.isArray(m.content) && m.content.some((c) => c.type === 'tool_result'));
  if (!last) return [];
  const newest = (body.messages || []).lastIndexOf(last);
  if ((body.messages || []).slice(newest + 1).some((m) => m.role === 'assistant')) return [];
  return last.content
    .filter((c) => c.type === 'tool_result')
    .map((c) => ({
      tool_use_id: c.tool_use_id,
      is_error: Boolean(c.is_error),
      text: (typeof c.content === 'string' ? c.content : (c.content || []).map((x) => x.text || '').join('')).slice(0, 400),
      // image blocks the CLI put in the tool result (MCP image content), described, never kept
      images: Array.isArray(c.content) ? c.content.filter((x) => x?.type === 'image').map(imageInfo) : [],
      blocks: Array.isArray(c.content) ? c.content.map((x) => x?.type) : ['string'],
      // each text block on its own: its length, its start and, when it is JSON, its keys
      text_blocks: (Array.isArray(c.content) ? c.content : [{ type: 'text', text: c.content }]).filter((x) => x?.type === 'text').map((x) => {
        const t = String(x.text ?? '');
        let keys = null;
        try { const j = JSON.parse(t); keys = j && typeof j === 'object' && !Array.isArray(j) ? Object.keys(j) : null; } catch { /* not JSON */ }
        return { chars: t.length, head: t.slice(0, 160), keys };
      }),
    }));
}

function record(req, body, extra = {}) {
  const entry = {
    at: new Date().toISOString(),
    method: req.method,
    path: req.url,
    host: req.headers.host,
    credential: credentialOf(req),
    beta: req.headers['anthropic-beta'] || null,
    user_agent: req.headers['user-agent'] || null,
    ...extra,
  };
  if (body && typeof body === 'object') {
    entry.model = body.model ?? null;
    entry.stream = Boolean(body.stream);
    entry.thinking = body.thinking ?? null;
    entry.output_config = body.output_config ?? null;
    entry.max_tokens = body.max_tokens ?? null;
    entry.tools = (body.tools || []).map((t) => t.name || t.type);
    entry.system_chars = JSON.stringify(body.system || '').length;
    entry.messages = (body.messages || []).length;
    entry.tool_results = summarizeToolResults(body);
    // MOCK_FULL=1: keep the whole system prompt and conversation (tests that check what the CLI
    // adds on its own; never with a real conversation)
    if (process.env.MOCK_FULL === '1') {
      entry.full = { system: body.system ?? null, messages: body.messages ?? null, tools: body.tools ?? null, metadata: body.metadata ?? null };
    }
  }
  LOG.push(entry);
  if (LOG.length > MAX_LOG) LOG.shift();
  if (!process.env.MOCK_QUIET) {
    process.stdout.write(`${JSON.stringify({ mock: entry.path, scenario: entry.scenario ?? null, step: entry.step ?? null, model: entry.model ?? null, credential: entry.credential.kinds })}\n`);
  }
  return entry;
}

// ---------------------------------------------------------------------------------------------

async function readBody(req) {
  const chunks = [];
  let size = 0;
  for await (const c of req) {
    size += c.length;
    if (size > 32 * 1024 * 1024) throw new Error('body too large');
    chunks.push(c);
  }
  const raw = Buffer.concat(chunks).toString('utf8');
  if (!raw) return null;
  try {
    return JSON.parse(raw);
  } catch {
    return { _raw: raw.slice(0, 200) };
  }
}

export async function handleMock(req, res) {
  let closed = false;
  res.on('close', () => { closed = true; });
  const url = new URL(req.url, 'http://mock');
  try {
    if (url.pathname === '/__mock/health') return send(res, 200, { ok: true });
    if (url.pathname === '/__mock/requests' && req.method === 'GET') return send(res, 200, { requests: LOG });
    if (url.pathname === '/__mock/expect' && req.method === 'POST') {
      const b = (await readBody(req)) || {};
      expectFingerprint = typeof b.fingerprint === 'string' && /^[0-9a-f]{12}$/.test(b.fingerprint) ? b.fingerprint : null;
      return send(res, 200, { ok: true, expecting: Boolean(expectFingerprint) });
    }
    if (url.pathname === '/__mock/managed-settings' && req.method === 'POST') {
      const b = (await readBody(req)) || {};
      managedSettings = b.settings && typeof b.settings === 'object' ? b.settings : null;
      return send(res, 200, { ok: true, serving: Boolean(managedSettings) });
    }
    if (url.pathname === '/__mock/reset' && req.method === 'POST') {
      LOG.length = 0;
      expectFingerprint = null;
      return send(res, 200, { ok: true });
    }

    const body = await readBody(req);

    if (url.pathname === '/v1/messages/count_tokens' && req.method === 'POST') {
      record(req, body);
      return send(res, 200, { input_tokens: usageFor(body || {}).input_tokens });
    }

    if (url.pathname === '/v1/messages' && req.method === 'POST') {
      // Laravel's prompt for a processing run plays that scenario with no marker (the screens' e2e checks)
      const sc = chatScenario(body || {}) || scenarioOf(body || {}) || (processingTarget(body || {}) && /call (meal_to_cost|session_to_parse) first/.test(promptText(body || {})) ? { name: 'processing', opt: {} } : null);
      const turn = assistantTurns(body || {});
      if (!sc) {
        record(req, body, { scenario: null, step: null });
        const step = { blocks: [text(['U redu.'])], stop: 'end_turn' };
        return body?.stream ? streamStep(res, body, step, () => closed) : jsonStep(res, body || {}, step);
      }
      const make = SCENARIOS[sc.name];
      if (!make) {
        record(req, body, { scenario: sc.name, step: 'unknown-scenario' });
        return httpError(res, { status: 400, type: 'invalid_request_error', message: `mock: unknown scenario ${sc.name}` });
      }
      const steps = make(body, sc.opt);
      const step = steps[Math.min(turn, steps.length - 1)];
      const finalStep = turn >= steps.length && !step.sticky;
      record(req, body, { scenario: sc.name, step: turn });
      if (finalStep && !step.http) {
        // past the script: close politely
        return streamStep(res, body, { blocks: [text(['Kraj scenarija.'])], stop: 'end_turn' }, () => closed);
      }
      if (step.hang) return; // keep the socket open, never answer
      if (step.http) return httpError(res, step.http);
      return body?.stream ? streamStep(res, body, step, () => closed) : jsonStep(res, body, step);
    }

    if (url.pathname === '/api/claude_code/settings' && req.method === 'GET' && managedSettings) {
      record(req, body, { managed_settings: Object.keys(managedSettings) });
      return send(res, 200, { uuid: '00000000-0000-4000-8000-000000000001', checksum: createHash('sha256').update(JSON.stringify(managedSettings)).digest('hex'), settings: managedSettings });
    }

    // anything else the CLI asks for (profile, settings, feature flags, ...): recorded, and a
    // plain 404 so the CLI falls back to its defaults
    record(req, body);
    return send(res, 404, { type: 'error', error: { type: 'not_found_error', message: 'mock: not here' } });
  } catch (e) {
    if (!res.headersSent) send(res, 500, { type: 'error', error: { type: 'api_error', message: String(e.message || e) } });
    else res.end();
  }
}

export function createMockAnthropic() {
  return http.createServer(handleMock);
}

if (import.meta.url === pathToFileURL(process.argv[1] || '').href) {
  const port = Number(process.env.MOCK_PORT || 4010);
  const server = createMockAnthropic();
  server.listen(port, '0.0.0.0', () => process.stdout.write(`${JSON.stringify({ mock: 'listening', port })}\n`));
  for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => server.close(() => process.exit(0)));
}
