/**
 * The AI API, as TypeScript: settings (Podešavanja -> AI), runs and their live
 * events, the coach chat (Trener), Obradi and the plan proposals. A field added to a payload in
 * api/app/Domain/Ai is added here in the same change.
 */

// ------------------------------------------------------------------------------------ settings

export type AiProvider = 'subscription' | 'api_key' | 'disabled'
export type AiModel = 'sonnet' | 'opus' | 'haiku'
export type AiEffort = 'low' | 'medium' | 'high'

export interface AiUsage {
  /** the user's own calendar month, YYYY-MM */
  month: string
  since: string
  runs: number
  /** every run's cost as the CLI prices it (a subscription's runs cost the user nothing extra) */
  cost_usd: number
  /** what counts against an API key's budget */
  api_key_cost_usd: number
  input_tokens: number
  output_tokens: number
  cache_read_tokens: number
  cache_write_tokens: number
  /** runs stopped mid-answer or lost: their tokens are floors, their cost estimated (the totals are then floors) */
  partial_runs: number
  /** null unless the provider is api_key with a budget */
  budget_usd: number | null
  remaining_usd: number | null
  over_budget: boolean
}

export interface AiSettingsPayload {
  provider: AiProvider
  model: AiModel
  /** the model the alias means today (claude-sonnet-5-5 ...) */
  model_id: string | null
  effort: AiEffort
  monthly_budget_usd: number | null
  /** the budget is enforced for an API key only */
  budget_applies: boolean
  /** write-only: never the secret, at most its last four characters */
  secret: { set: boolean; hint: string | null; updated_at: string | null }
  /** a provider and its credential: runs may start */
  ready: boolean
  usage: AiUsage
  limits: { chat_runs_per_hour: number; obradi_runs_per_hour: number }
  options: {
    providers: AiProvider[]
    models: { alias: AiModel; model_id: string }[]
    efforts: AiEffort[]
    default_model: AiModel
    default_effort: AiEffort
  }
}

/** PUT /ai/settings: only the fields that change. A new provider wipes the stored secret. */
export interface AiSettingsPatch {
  provider?: AiProvider
  model?: AiModel
  effort?: AiEffort
  monthly_budget_usd?: number | null
}

// ------------------------------------------------------------------------------------ runs

export type AiRunKind = 'chat' | 'obradi_meal' | 'obradi_strength' | 'test'
export type AiRunStatus = 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled'

/** Why a run ended badly: a code the screen translates (the message is English, for logs). */
export interface AiRunError {
  kind: AiErrorKind
  message: string
}

export type AiErrorKind =
  | 'auth_failed'
  | 'rate_limited'
  | 'budget'
  | 'timeout'
  | 'refused'
  | 'max_turns'
  | 'internal'
  | 'confinement'
  | 'agent_unreachable'
  | 'agent_refused'
  | 'not_started'
  | 'ai_not_configured'
  | 'budget_exceeded'
  | 'subject_gone'
  | 'already_costed'
  | 'already_parsed'
  | 'not_manual'
  | 'no_sentence'
  | 'not_written'
  | (string & {})

export type ObradiOutcomeKind = 'parsed' | 'needs_input' | 'failed'

export interface ObradiOutcome {
  outcome: ObradiOutcomeKind
  /** needs_input: what only the athlete can answer; parsed: a question riding along, or null */
  question: string | null
  /** failed: why (an AiErrorKind, or not_written / subject_gone / cancelled) */
  reason: string | null
}

export interface AiTokenUsage {
  input_tokens: number | null
  output_tokens: number | null
  cache_read_tokens: number | null
  cache_write_tokens: number | null
  cost_usd: number | null
  /** runs only: a call was cut off or the result never came (tokens are floors) */
  partial?: boolean
  /** runs only: the CLI's price, an estimate for a cut-off call, or the run's budget reservation */
  cost_basis?: 'cli' | 'estimated' | 'reserved' | null
}

export interface AiRun {
  id: number
  kind: AiRunKind
  status: AiRunStatus
  /** queued or running */
  active: boolean
  cancel_requested: boolean
  error: AiRunError | null
  thread_id: number | null
  /** chat: the assistant message the run fills */
  message_id: number | null
  /** Obradi: the item */
  subject: { type: 'meal' | 'strength_session'; id: number } | null
  /** Obradi, once ended */
  obradi: ObradiOutcome | null
  /** Obradi run again with the athlete's answer */
  answered: { question: string | null; answer: string } | null
  /** settings test: the model's first words */
  reply: string | null
  /** a waiting Obradi run: 1 = next (or running) */
  queue_position: number | null
  provider: AiProvider | null
  model: string | null
  effort: AiEffort | null
  /** once ended */
  usage: AiTokenUsage | null
  created_at: string | null
  started_at: string | null
  finished_at: string | null
  /** GET it as server-sent events (followRun) */
  stream_url: string
}

// ------------------------------------------------------------------------------------ chat

export interface TextBlock {
  type: 'text'
  text: string
}

/** One tool call of an answer, compact: which app tool, whether it answered, how long it took. */
export interface ToolBlock {
  type: 'tool'
  id: string | null
  /** the app tool's name (training_today, food_day ...); null when the model asked for another */
  tool: string | null
  /** what the model asked for when it was not an app tool (it was refused) */
  name: string | null
  allowed: boolean
  /** a short summary of the arguments */
  args: string | null
  ok: boolean | null
  ms: number | null
  error: string | null
}

export type MessageBlock = TextBlock | ToolBlock

export type ChatRole = 'user' | 'assistant'
export type ChatMessageStatus = 'streaming' | 'complete' | 'error' | 'cancelled'

export interface ChatMessage {
  id: number
  thread_id: number
  role: ChatRole
  status: ChatMessageStatus
  /** the text blocks joined (Markdown for the coach, the athlete's own words for the user) */
  text: string
  blocks: MessageBlock[]
  run_id: number | null
  error: AiRunError | null
  model: string | null
  usage: AiTokenUsage | null
  /** plan proposals this answer made (GET /ai/proposals/{id}) */
  proposal_ids: number[]
  client_id: string | null
  created_at: string | null
  updated_at: string | null
}

export interface ChatThread {
  id: number
  title: string | null
  archived: boolean
  archived_at: string | null
  last_message_at: string | null
  created_at: string | null
  /** a run of this thread that is queued or running (one at a time per thread) */
  active_run_id: number | null
  pending_proposals: number
}

export interface ThreadsPayload {
  threads: ChatThread[]
}

/** GET /ai/threads/{id}: a page of messages in chronological order, oldest first. */
export interface ThreadPayload {
  thread: ChatThread
  messages: ChatMessage[]
  has_more: boolean
}

/** POST /ai/threads (with a message) and POST /ai/threads/{id}/messages. */
export interface SendResult {
  thread: ChatThread
  user_message: ChatMessage
  assistant_message: ChatMessage | null
  run: AiRun | null
  /** a resent client_id: the earlier answer, nothing new was stored or run */
  replayed?: boolean
}

export interface NewThreadBody {
  title?: string | null
  message?: string
  client_id?: string
}

export interface SendBody {
  text: string
  client_id?: string
}

// ------------------------------------------------------------------------------------ live events

/** A run's events over SSE (GET /ai/runs/{id}/stream), each with an id to resume after. */
export type RunStreamEvent =
  | { type: 'text_delta'; text: string; message_id: string | null }
  | { type: 'tool_start'; id: string; tool: string | null; name?: string | null; allowed: boolean; args?: string }
  | { type: 'tool_end'; id: string; tool: string | null; ok: boolean; error: string | null; ms: number | null }
  /** final=false: a notice (a retry, a withheld part); final=true: the run failed, done follows */
  | { type: 'error'; kind: string; final: boolean; message: string; message_id?: string | null }
  /** the last event: the run as it ended and, for a chat, the stored message */
  | { type: 'done'; run: AiRun; message: ChatMessage | null }

// ------------------------------------------------------------------------------------ obradi

export interface ObradiRunsPayload {
  runs: AiRun[]
}

/** POST /ai/obradi/meals/{id} and /ai/obradi/strength/{id}: 202 new, 200 the run already there. */
export interface ObradiResult {
  run: AiRun
  existing: boolean
}

export interface ObradiAllBody {
  date?: string | null
  kinds?: ('meals' | 'strength')[]
}

export interface ObradiAllResult {
  runs: AiRun[]
  existing: AiRun[]
  skipped: { type: 'meal' | 'strength_session'; id: number; reason: string }[]
}

// ------------------------------------------------------------------------------------ proposals

export type ProposalKind = 'training_plan' | 'meal_plan'
export type ProposalStatus = 'pending' | 'accepted' | 'rejected' | 'superseded'

export interface PlanSessionValues {
  date: string
  sport_type: string
  dose: string | null
  /** null = not costed (a dash), never 0 */
  load_planned: number | null
  title: string | null
  prescription_md: string | null
  is_key: boolean
  skip_reason: string | null
}

export interface TrainingPlanChange {
  op: 'move' | 'change' | 'add' | 'remove' | 'skip'
  session_id: number | null
  before: PlanSessionValues | null
  after: Partial<PlanSessionValues> | null
}

export interface MealPlanEntryValues {
  entry_key: string
  date: string
  slot: string
  title: string | null
  recipe_id: number | null
  sentence: string | null
  servings: number
  time: string | null
  kcal: number | null
  skipped: boolean
}

export interface MealPlanChange {
  op: 'add' | 'change' | 'remove' | 'skip'
  entry_id: number | null
  before: MealPlanEntryValues | null
  after: Partial<MealPlanEntryValues> | null
}

export interface TrainingPlanProposalPayload {
  version: number
  plan_id: number
  plan_title: string | null
  why: string
  gives_up: string
  changes: TrainingPlanChange[]
}

export interface MealPlanProposalPayload {
  version: number
  week_start: string
  week_end: string
  meal_plan_id: number | null
  why: string
  changes: MealPlanChange[]
}

/** Why a change no longer applies: the row is gone, changed, on a day that is over, or outside the plan's weeks. */
export interface ProposalProblem {
  index: number | null
  op: string | null
  problem: 'gone' | 'changed' | 'day_is_over' | 'no_week'
  fields?: string[]
}

interface ProposalBase {
  id: number
  status: ProposalStatus
  summary: string | null
  training_plan_id: number | null
  meal_plan_id: number | null
  thread_id: number | null
  run_id: number | null
  /** the coach's message that made it */
  message_id: number | null
  /** pending only: Prihvati would apply it now (problems is empty) */
  applicable: boolean | null
  problems: ProposalProblem[]
  created_at: string | null
  decided_at: string | null
  decision_note: string | null
}

export type Proposal =
  | (ProposalBase & { kind: 'training_plan'; payload: TrainingPlanProposalPayload })
  | (ProposalBase & { kind: 'meal_plan'; payload: MealPlanProposalPayload })

export interface ProposalsPayload {
  proposals: Proposal[]
}

export interface AcceptResult {
  proposal: Proposal
  /** what was applied, by operation (moved, changed, added, removed, skipped) */
  applied: Record<string, number>
}
