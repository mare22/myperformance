/**
 * The plan API's payloads, mirrored from api/app/Domain/Plans. SI units (m, s),
 * local dates ('YYYY-MM-DD'), nothing formatted: format at render time only.
 *
 * Plan against actual is COUNTS (done / moved / missed / skipped / pending / unknown) plus
 * per-session ratios with their basis and direction - never an adherence percentage, and no type
 * here has room for one. `unknown` (the watch has not synced since the session's day) is never
 * drawn as missed. A planned load of `null` is a dash (the author declined to cost it), never a
 * zero; a sum with a dash in it is a floor (`*_partial`). A ceiling never reads "under".
 * Codes (statuses, kinds, reasons, notes, positions, caveats) are translated by the screen.
 */

import type { Freshness, Instant, IsoDate, Prediction, SportType } from '../training/types'

export type PlanStatus = 'draft' | 'upcoming' | 'active' | 'archived'
export type WeekKind = 'build' | 'deload' | 'peak' | 'taper' | 'race' | 'recovery' | 'ceiling'
export type SkipReason = 'travel' | 'illness' | 'injury' | 'work' | 'choice' | 'weather' | 'other'
/** A session's status; honoured / deviation only on prescribed rest. */
export type SessionStatus = 'pending' | 'done' | 'moved' | 'skipped' | 'missed' | 'unknown' | 'honoured' | 'deviation'
export type RatioBasis = 'distance' | 'duration' | 'load' | 'none'
/** on (within 2 %), over, under; a ceiling: within or over, never under. */
export type RatioDirection = 'on' | 'over' | 'under' | 'within'
export type RangeNote = 'above_ceiling' | 'above_band' | 'below_band'
export type LoadPosition = 'below' | 'within' | 'above'
export type FocusReason = 'today' | 'before_plan' | 'after_plan' | 'between_weeks'
export type WeekState = 'past' | 'current' | 'future'
export type PlanSource = 'file' | 'app'
export type LifeEventKind = 'travel' | 'event' | 'work' | 'other'
/** Caveat codes a plan or season payload may carry. */
export type PlanCaveat = 'freshness_stale' | 'projection_stops_at_dash' | 'projection_ends_with_plan'

// ------------------------------------------------------------------------------- the plan

export interface PlanListItem {
  id: number
  title: string
  status: PlanStatus | null
  start_date: IsoDate
  end_date: IsoDate
  source?: PlanSource
  selected?: boolean
}

export interface PlanView {
  id: number
  slug: string
  title: string
  status: PlanStatus | null
  start_date: IsoDate
  end_date: IsoDate
  race_id: number | null
  source: PlanSource
  structured: boolean
  updated_at: Instant | null
}

export interface PlanLink {
  activity_id: number
  source: 'explicit' | 'auto'
  method: 'explicit' | 'day_sport' | 'aggregate' | 'flex'
  day_offset: number
}

/** One activity as the plan compares it (Strava's 0.0 distance read as null). */
export interface PlanActivity {
  activity_id: number
  name: string | null
  sport_type: SportType
  local_date: IsoDate
  distance_m: number | null
  moving_time_s: number | null
  elevation_gain_m: number | null
  load: number | null
  load_source: string | null
}

export interface PlanActual {
  activity_ids: number[]
  count: number
  distance_m: number | null
  moving_time_s: number | null
  elevation_gain_m: number | null
  load: number | null
  load_source: string | null
  sport_types: SportType[]
}

/** The session an activity counted for. */
export interface CountedFor {
  session_id: number
  date: IsoDate
  date_end: IsoDate | null
  sport_type: SportType
  status: SessionStatus | null
  day_offset: number
}

export interface RestRun extends PlanActivity {
  /** The session that took this run (moved onto the rest day), or null: it is unplanned. */
  counted_for: CountedFor | null
}

/** An activity of a day with the session it counted for (any week of the block), or null: outside the plan. */
export interface PlanDayActivity extends PlanActivity {
  session_id: number | null
  counted_for: CountedFor | null
}

/** One part of a workout read from the prose; every number is the plan's. */
export interface WorkoutStep {
  kind: 'warmup' | 'work' | 'recovery' | 'cooldown' | 'backward'
  /** The plan's word for a work part ("Tempo", "Threshold", "Long easy"); null on the other kinds. */
  label: string | null
  rep?: number
  reps?: number
  /** A range ("110–120 min") when they differ; both null = the plan gives no length. */
  duration_min_s: number | null
  duration_max_s: number | null
  /** The cool-down is what remains of the session's duration. */
  derived: boolean
  /** null = "easy", no target. */
  hr_lo: number | null
  hr_hi: number | null
  progressive?: boolean
  speed_lo_kmh: number | null
  speed_hi_kmh: number | null
  speed_approx: boolean
  speed_note: string | null
  grade_pct: number | null
  /** The target's zone in the set in force on the day (0-based); null without a target. */
  zone_index: number | null
}

export interface WorkoutZone {
  zone_index: number
  lo: number
  hi: number | null
}

export interface Workout {
  grade_pct: number | null
  total_min_s: number | null
  total_max_s: number | null
  /** The work parts' band: what the trace counts against. */
  target: { hr_lo: number; hr_hi: number; zone_index: number | null } | null
  zones: WorkoutZone[]
  steps: WorkoutStep[]
}

/** GET /plan/sessions/{id}/trace?activity= - moving seconds against the target, never a percentage. */
export interface WorkoutTrace {
  session_id: number
  activity_id: number
  target: Workout['target']
  /** One mean per elapsed minute; null where a minute has no sample; null without an HR stream. */
  hr_per_min: Array<number | null> | null
  moving_s: number | null
  below_s: number | null
  in_s: number | null
  above_s: number | null
}

export interface PlanSession {
  id: number
  client_id: string | null
  /** Send it back with an edit: an older one is a 409 `stale`. */
  version: number
  plan_id: number
  date: IsoDate
  date_end: IsoDate | null
  seq: number
  sport_type: SportType
  is_rest: boolean
  title: string | null
  /** A short title read from the prose ("Tempo 3 × 12 min"); the screens show this, not `title`. */
  name: string | null
  /** The prose left once the name and the parts are taken out, plain text. */
  rest: string | null
  /** The parts, when the prose has a shape the server reads; else null (name and rest only). */
  workout: Workout | null
  /** The prescription verbatim (Markdown, prose; conditionals stay prose). */
  prescription_md: string | null
  dose_text: string | null
  /** null on a ceiling: it has no floor. */
  distance_min_m: number | null
  distance_max_m: number | null
  duration_min_s: number | null
  duration_max_s: number | null
  is_ceiling: boolean
  /** null = a dash (not costed), never 0. */
  load_planned: number | null
  load_estimated: boolean
  is_key: boolean
  is_goal_race: boolean
  /** Days late it may still turn up (key sessions 0). */
  flex_days: number
  start_time: string | null
  strength: string | null
  labels: string[] | null
  /** The athlete's own note. */
  note: string | null
  skip_reason: SkipReason | null
  skip_note: string | null
  /** The date first planned, when moved by hand. */
  planned_date: IsoDate | null
  moved_by_hand_days: number | null
  linked_activity_id: number | null
  status: SessionStatus | null
  /** pending with its day behind today but its flex window still open ("open", not "ahead"). */
  open: boolean
  /** Days from the planned day to the day it happened (moved); 0 otherwise. */
  day_offset: number
  window_closes: IsoDate | null
  links: PlanLink[]
  actual: PlanActual | null
  actual_activities: PlanActivity[]
  basis: RatioBasis
  /** actual / planned, unbounded; null on a ceiling and when nothing compares. */
  ratio: number | null
  direction: RatioDirection | null
  /** The ratio crosses the plan's forward load estimate and the streams' load: two instruments. */
  estimator_mismatch: boolean
  range_note: RangeNote | null
  rest_runs: RestRun[]
  /** What a hand edit may still change (a day that is over is never rewritten). */
  editable: { move: boolean; dose: boolean; skip: boolean; link: boolean; delete: boolean }
  over: boolean
  edited_at: Instant | null
  updated_at: Instant | null
}

export interface PlanCounts {
  planned: number
  /** The denominator of "4 of 6 done": sessions that are not prescribed rest. */
  training: number
  /** Includes moved (a moved session is also counted in `moved`). */
  done: number
  moved: number
  skipped: number
  missed: number
  pending: number
  unknown: number
  honoured: number
  deviation: number
  training_pending: number
  /** Of training_pending: the day is behind today, the flex window still open. */
  training_open: number
  key_planned: number
  key_done: number
  /** null when nothing moved (0 would claim everything happened on the day). */
  avg_shift_days: number | null
}

export interface PlanWeekPlanned {
  load: number | null
  /** A training session said "-": the load is a floor. */
  load_partial: boolean
  load_estimated: boolean
  distance_min_m: number | null
  distance_max_m: number | null
  /** A session with no dose that should have one (a gym session has none by nature). */
  distance_partial: boolean
  run_distance_max_m: number | null
  duration_max_s: number | null
}

/** What a span cost, every sport, from the activities; runs apart. */
export interface PlanSpanActual {
  activities: number
  distance_m: number | null
  run_distance_m: number | null
  moving_time_s: number | null
  load: number | null
  /** Activities with no computable load: the load is then a floor. */
  unloaded: number
}

export interface PlanLoadTarget {
  min: number | null
  max: number | null
  planned: number | null
  planned_partial: boolean
  actual: number | null
  /** Where the week landed against its band (2 % tolerance), once it is over; a position, never a verdict. */
  position: LoadPosition | null
}

export interface PlanWeekSummary {
  week_index: number
  start_date: IsoDate
  end_date: IsoDate
  kind: WeekKind | null
  heading: string | null
  /** The week's one-line purpose (the `>` line above its fence). */
  purpose: string | null
  state: WeekState
  partial: boolean
  aligns_with_week_start: boolean
  session_count: number
  counts: PlanCounts
  planned: PlanWeekPlanned
  /** null for a week that has not started. */
  actual: PlanSpanActual | null
  load_target: PlanLoadTarget
  /** Why the week has no ratio yet: week_not_started | week_not_over | week_not_over_sessions_ahead. */
  ratio_suppressed_reason: string | null
  selected: boolean
  prev_index: number | null
  next_index: number | null
  /** Sessions first planned in this week that the athlete moved by hand into another: not in its counts, never without a trace. */
  moved_out: PlanMovedOut[]
}

export interface PlanMovedOut {
  id: number
  sport_type: SportType
  title: string | null
  planned_date: IsoDate
  to_date: IsoDate
  /** The plan week it stands in now (null: outside the plan's weeks). */
  to_week_index: number | null
  status: SessionStatus | null
}

export interface PlanDay {
  date: IsoDate
  state: 'past' | 'today' | 'future'
  session_ids: number[]
  statuses: (SessionStatus | null)[]
  rest_only: boolean
  has_sessions: boolean
  planned_load: number | null
  planned_load_partial: boolean
  planned_load_estimated: boolean
  planned_distance_min_m: number | null
  planned_distance_max_m: number | null
  planned_distance_partial: boolean
  planned_duration_max_s: number | null
  /** Activities that counted for the plan on this day (by the day they happened). */
  actual_load: number | null
  actual_distance_m: number | null
  actual_moving_time_s: number | null
  actual_activities: number
  /**
   * Everything done on the day: the plan's own first (whichever session of the block took it - a
   * run done here by flex for last week's Sunday included), then what matched no session.
   */
  activities: PlanDayActivity[]
  /** What matched no session: an extra run is not an overshoot, so never in actual_load. */
  unplanned: PlanActivity[]
  unplanned_load: number | null
}

export interface PlanWeek extends PlanWeekSummary {
  notes_md: string | null
  notes_words: number
  sessions: PlanSession[]
  /** Every day of the week (seven), empty ones included. */
  days: PlanDay[]
  unplanned: PlanActivity[]
  /** English, for an agent. */
  denominator: string
}

export interface PlanFocus {
  date: IsoDate
  week_index: number
  reason: FocusReason
  days_until: number
}

export interface PlanTodayBlock {
  date: IsoDate
  reason: FocusReason
  is_today: boolean
  sessions: PlanSession[]
  day: PlanDay | null
  unplanned: PlanActivity[]
}

export interface PlanNextSession {
  id: number
  date: IsoDate
  date_end: IsoDate | null
  sport_type: SportType
  title: string | null
  name: string | null
  dose_text: string | null
  distance_max_m: number | null
  duration_max_s: number | null
  load_planned: number | null
  is_key: boolean
  start_time: string | null
  days_until: number
}

export interface PlanGoalRace {
  id: number
  name: string
  date: IsoDate
  start_time?: string | null
  days_until: number
  weeks_until: number
  is_past: boolean
  priority: 'A' | 'B' | 'C' | null
  distance_m: number | null
  elevation_gain_m?: number | null
  format: string | null
  week_index?: number | null
  /** season only: the plan's goal race, or the next race when the plan names none */
  source?: 'plan' | 'next_race'
}

export interface PlanPhase {
  kind: WeekKind | null
  weeks: number
  start_date: IsoDate
  end_date: IsoDate
  first_week_index: number
  last_week_index: number
}

export interface PlanBlock {
  first_week_start: IsoDate
  last_week_end: IsoDate
  weeks_total: number
  weeks_done: number
  /** 1-based position of the current week, null outside the block. */
  current_position: number | null
  days_to_end: number
  phases: PlanPhase[]
  completed_planned_distance_m: number | null
  completed_planned_distance_partial: boolean
  completed_actual_run_distance_m: number | null
  completed_planned_load: number | null
  completed_planned_load_partial: boolean
  completed_actual_load: number | null
  /** "17 of 21" over the finished weeks - a count beside a count. */
  completed_done: number | null
  completed_training: number | null
  counts: Partial<Record<keyof PlanCounts, number>>
}

export interface ProjectionDay {
  date: IsoDate
  planned_load: number
  tsb_morning: number
  ctl: number
  atl: number
}

/** Tier C: measured fitness carried over the plan's own loads. Describe it, never as a verdict. */
export interface PlanProjection {
  tier: 'C'
  available: boolean
  reason: 'no_load_curve' | null
  days: ProjectionDay[]
  anchor_date: IsoDate | null
  anchor_ctl: number | null
  anchor_atl: number | null
  through: IsoDate
  /** The first day the plan gives no load for (a dash is not a zero): the line stops there. */
  stops_at: IsoDate | null
  stops_reason: 'load_not_given' | null
  basis: string
}

export interface PlanSection {
  number: number
  title: string | null
  level: number | null
  where: string | null
  md: string | null
}

export interface PlanVocab {
  statuses: SessionStatus[]
  kinds: WeekKind[]
  skip_reasons: SkipReason[]
  bases: RatioBasis[]
  directions: RatioDirection[]
  range_notes: RangeNote[]
  positions: LoadPosition[]
  event_kinds?: LifeEventKind[]
}

export interface PlanRules {
  range_tolerance: number
  default_flex_days: number
  key_flex_days: number
}

export interface PlanPayload {
  today: IsoDate
  timezone: string
  week_start: string
  freshness: Freshness
  plans: PlanListItem[]
  plan: PlanView | null
  not_found_reason: 'no_plans' | 'no_plan_selected' | 'no_weeks' | null
  focus: PlanFocus | null
  today_block: PlanTodayBlock | null
  selected_week: number | null
  week: PlanWeek | null
  weeks: PlanWeekSummary[]
  next_session: PlanNextSession | null
  goal_race: PlanGoalRace | null
  goal_race_note: 'no_goal_race' | 'goal_race_missing' | null
  block: PlanBlock | null
  unplanned: PlanActivity[]
  plan_sections: PlanSection[]
  parse_notes: { file?: string; line: number | null; note: string }[]
  projection: PlanProjection | null
  filters: { unreadable: string[] }
  vocab: PlanVocab
  rules: PlanRules
  caveats: PlanCaveat[]
  basis: { adherence: string }
}

export interface PlanQueryParams {
  /** a plan id (default: the plan in force) */
  plan?: number | null
  /** a week index, or 'next' */
  week?: number | 'next' | null
  /** the week containing this day */
  date?: IsoDate | null
}

// ------------------------------------------------------------------------------- the season

export interface SeasonWeek {
  /** The row's position (0-based); focus_index names this week's row. */
  index: number
  start_date: IsoDate
  end_date: IsoDate
  state: WeekState
  in_plan: boolean
  plan_week_index: number | null
  kind: WeekKind | null
  heading: string | null
  purpose: string | null
  /** null outside the plan. */
  planned: PlanWeekPlanned | null
  load_target: PlanLoadTarget | null
  /** null for a week that has not started. */
  actual: PlanSpanActual | null
  counts: PlanCounts | null
  unplanned: number | null
  race_ids: number[]
  event_ids: number[]
  /** Tier C, at the week's last projected day. */
  projection: { date: IsoDate; ctl: number; atl: number; tsb_morning: number } | null
}

export interface SeasonRace {
  id: number
  name: string
  date: IsoDate
  start_time: string | null
  sport_type: SportType | null
  priority: 'A' | 'B' | 'C' | null
  status: string | null
  format: string | null
  distance_m: number | null
  elevation_gain_m: number | null
  goal_time_s: number | null
  days_until: number
  weeks_until: number
  is_past: boolean
  activity_id: number | null
  predictable: boolean
  not_predictable_reason: string | null
  /** Upcoming and predictable only (the Records prediction). */
  prediction: Prediction | null
  week_index: number | null
  is_goal: boolean
}

export interface LifeEvent {
  id: number
  client_id: string | null
  version: number
  date: IsoDate
  /** A range's last day; null for one day. */
  end_date: IsoDate | null
  days: number
  title: string
  kind: LifeEventKind
  note: string | null
  updated_at: Instant | null
}

export interface SeasonPhase {
  /** a week kind, 'unspecified' (a plan week without one) or 'outside_plan' */
  kind: WeekKind | 'unspecified' | 'outside_plan'
  weeks: number
  start_date: IsoDate
  end_date: IsoDate
  first_index: number
  last_index: number
}

export interface SeasonPayload {
  today: IsoDate
  timezone: string
  week_start: string
  freshness: Freshness
  plan: { id: number; title: string; status: PlanStatus | null; start_date: IsoDate; end_date: IsoDate; source: PlanSource; weeks: number } | null
  plans: PlanListItem[]
  goal_race: PlanGoalRace | null
  goal_race_note: string | null
  window: { start: IsoDate; end: IsoDate; end_reason: 'goal_race' | 'plan_end' | 'query' | 'default'; weeks: number; capped: boolean }
  /** This week's row: the phone opens here (today first). */
  focus_index: number | null
  weeks: SeasonWeek[]
  phases: SeasonPhase[]
  races: SeasonRace[]
  events: LifeEvent[]
  projection: PlanProjection | null
  metrics: { projection: { tier: 'C'; label: string; note: string } }
  filters: { unreadable: string[] }
  vocab: PlanVocab
  caveats: PlanCaveat[]
  basis: { adherence: string; weeks: string }
}

export interface SeasonQueryParams {
  plan?: number | null
  /** a later season end */
  until?: IsoDate | null
}

// ------------------------------------------------------------------------------- writes

/** PATCH /plan/sessions/{id}: only the fields that changed (null clears), plus the version. */
export interface PlanSessionPatch {
  version?: number
  /** move (the session's day and the target must not be over; the target inside a plan week) */
  date?: IsoDate
  sport_type?: SportType
  /** '13km', '6-8km', '<=8km', '90min', '1h'; null clears */
  dose?: string | null
  /** null = not costed (a dash), never 0 */
  load_planned?: number | string | null
  title?: string | null
  prescription_md?: string | null
  is_key?: boolean
  start_time?: string | null
  note?: string | null
  /** any day; null undoes the skip (and clears skip_note) */
  skip_reason?: SkipReason | null
  skip_note?: string | null
  /** the explicit link; null unlinks */
  activity_id?: number | null
}

export interface PlanSessionWriteResult {
  /** the session as the plan now matches it */
  session: PlanSession
  /** the plan payload of the session's week */
  plan: PlanPayload
  written: { id: number; client_id: string | null; version: number }
  replayed: boolean
}

export interface LifeEventBody {
  client_id?: string
  date: IsoDate
  end_date?: IsoDate | null
  title: string
  kind?: LifeEventKind
  note?: string | null
}

export interface LifeEventPatch {
  version?: number
  date?: IsoDate
  end_date?: IsoDate | null
  title?: string
  kind?: LifeEventKind
  note?: string | null
}

export interface LifeEventWriteResult {
  event: LifeEvent
  replayed: boolean
}

// ------------------------------------------------------------------------------- races

export type RacePriority = 'A' | 'B' | 'C'
export type RaceStatus = 'planned' | 'done' | 'dnf' | 'dns' | 'cancelled'
/** A format that changes how a finish is predicted; null is a normal race. */
export type RaceFormat = 'backyard'

/**
 * A race as the athlete edits it (GET /plan/races): every field, SI units, nulls where nothing
 * was entered. `updated_at` is the version an edit is made against.
 */
export interface Race {
  id: number
  slug: string
  name: string
  date: IsoDate
  /** HH:MM */
  start_time: string | null
  sport_type: SportType | null
  format: RaceFormat | null
  distance_m: number | null
  elevation_gain_m: number | null
  /** Backyard only. */
  lap_distance_m: number | null
  goal_laps: number | null
  goal_time_s: number | null
  goal_note: string | null
  priority: RacePriority | null
  status: RaceStatus
  notes: string | null
  /** The activity that is its result, when one is linked. */
  result_activity_id: number | null
  /** The training plans that name it as their goal. */
  plans: { id: number; title: string }[]
  updated_at: Instant | null
}

export interface RacesPayload {
  today: IsoDate
  count: number
  /** Every race on file, oldest first: the cancelled and the past ones too. */
  races: Race[]
  vocab: { priorities: RacePriority[]; statuses: RaceStatus[]; formats: RaceFormat[] }
}

/** POST /plan/races: a name and a date; every other field may be left out or null. */
export interface RaceBody {
  name: string
  date: IsoDate
  start_time?: string | null
  sport_type?: string | null
  format?: RaceFormat | null
  distance_m?: number | null
  elevation_gain_m?: number | null
  lap_distance_m?: number | null
  goal_laps?: number | null
  goal_time_s?: number | null
  goal_note?: string | null
  priority?: RacePriority | null
  status?: RaceStatus
  notes?: string | null
}

/** PATCH /plan/races/{id}: only the fields that changed (null clears), plus the `updated_at` read. */
export type RacePatch = Partial<RaceBody> & { updated_at?: Instant | null }

export interface RaceWriteResult {
  race: Race
  /** true when the same race was already on file and nothing new was made */
  replayed: boolean
}

export interface RaceDeleteResult {
  deleted: number
  plans_unlinked: number
}
