/**
 * The strength API's payloads, field for field. SI units (kg, s, m), local
 * dates `YYYY-MM-DD`, times `HH:MM`. `null` = not known (draw an em-dash), never a zero. A field
 * added to a payload is added here in the same change.
 */

import type { LoadSource } from '../training/types'

export type IsoDate = string
export type Metric = 'weight_reps' | 'reps' | 'time' | 'distance'
export type SetKind = 'normal' | 'warmup' | 'dropset' | 'failure'
export type SessionStatus = 'pending' | 'parsed' | 'needs_input'
export type SessionSource = 'app' | 'ai' | 'manual' | 'import'
export type Basis = 'athlete' | 'photo' | 'text' | 'estimate'
/** free-exercise-db's 17 muscles (the catalogue's own words; labels live in i18n `strength.muscles`). */
export type Muscle =
  | 'neck' | 'traps' | 'shoulders' | 'chest' | 'biceps' | 'triceps' | 'forearms' | 'lats' | 'middle back'
  | 'lower back' | 'abdominals' | 'glutes' | 'abductors' | 'adductors' | 'quadriceps' | 'hamstrings' | 'calves'

/** A caveat: `code` for the screen (translated), `text` English for agents, plus its numbers. */
export interface Caveat {
  code: string
  text: string
  [extra: string]: unknown
}

// ------------------------------------------------------------------------------- movements

/** A movement (catalogue + the user's book). `ref` is its identity: "ue:{id}" or "ex:{catalogue id}". */
export interface Movement {
  ref: string
  /** the book entry (null: a catalogue movement the user never used) - /snaga/vezba/:id */
  user_exercise_id: number | null
  /** the catalogue id (slug), null for a movement of the user's own */
  exercise_id: string | null
  /** English: the identity */
  name: string
  /** Serbian gloss, display only */
  name_sr: string | null
  aliases: string[]
  metric: Metric
  pattern: string | null
  equipment: string | null
  primary_muscles: Muscle[]
  secondary_muscles: Muscle[]
  in_book: boolean
  key_lift: boolean
  sessions: number
  last_date: IsoDate | null
  has_tested_max: boolean
}

export interface LastSet {
  reps: number | null
  weight_kg: number | null
  seconds: number | null
  distance_m: number | null
  per_side: boolean
  kind: SetKind
}

export interface MovementHit extends Movement {
  matched: { field: 'name' | 'name_sr' | 'alias' | 'key'; text: string; exact: boolean } | null
  /** the latest session's sets, for prefilling the logger (null: never trained) */
  last: { session_id: number; local_date: IsoDate | null; sets: LastSet[] } | null
}

export interface ExerciseSearchPayload {
  q: string
  limit: number
  results: MovementHit[]
}

// ------------------------------------------------------------------------------- sessions

export interface StrengthSet {
  id: number
  client_id: string | null
  version: number
  set_index: number
  kind: SetKind
  reps: number | null
  /** null = bodyweight or band, never 0 */
  weight_kg: number | null
  seconds: number | null
  distance_m: number | null
  /** one set on each side in turn: reps per side, weight_kg the total */
  per_side: boolean
  rpe: number | null
}

export type TopSet = StrengthSet & { index: number }

export interface PreviousSets {
  session_id: number
  local_date: IsoDate | null
  sets: StrengthSet[]
  top_set: TopSet | null
}

export interface SessionExercise {
  id: number
  client_id: string | null
  version: number
  position: number
  ref: string | null
  user_exercise_id: number | null
  exercise_id: string | null
  name: string
  name_sr: string | null
  metric: Metric
  pattern: string | null
  equipment: string | null
  key_lift: boolean
  primary_muscles: Muscle[]
  secondary_muscles: Muscle[]
  /** the line of the sentence (composed for a manual session) */
  line: string
  note: string | null
  basis: Basis | null
  sets: StrengthSet[]
  top_set: TopSet | null
  working_sets: number
  /** never a headline; a floor when tonnage_partial */
  tonnage_kg: number | null
  tonnage_partial: boolean
  /** the latest earlier session of the same movement (the "previous" column) */
  previous: PreviousSets | null
}

export interface SessionHeader {
  id: number
  client_id: string | null
  version: number
  local_date: IsoDate | null
  time: string | null
  status: SessionStatus
  /** where the session came from (provenance only; `import` = imported from a file) */
  source: SessionSource
  sentence: string
  note: string | null
  question: string | null
  activity_id: number | null
  corrected_by_athlete: boolean
  parsed_at: string | null
  created_at: string | null
  updated_at: string | null
}

export interface StrengthActivity {
  id: number
  name: string | null
  sport_type: string
  local_date: IsoDate | null
  start_time: string | null
  moving_time_s: number | null
  elapsed_time_s: number | null
  avg_hr: number | null
  max_hr?: number | null
  calories?: number | null
  /** the activity's own load (heart rate, else duration); kilograms and the rating never feed it */
  load?: number | null
  load_source?: LoadSource | null
  rpe?: number | null
  /** RPE x minutes: its own figure, beside the load, never a source of it */
  srpe?: number | null
}

export interface SessionTotals {
  exercises: number
  sets: number
  working_sets: number
  reps: number | null
  tonnage_kg: number | null
  tonnage_partial: boolean
  seconds: number | null
  distance_m: number | null
}

export interface SessionMuscles {
  primary: Muscle[]
  /** secondary minus primary */
  secondary: Muscle[]
  /** fractional working sets: primary 1, secondary 0.5 */
  sets: Array<{ muscle: Muscle; sets: number }>
  /** the sentence is not processed yet: the lists may miss a movement */
  partial: boolean
  warmup_only: string[]
  untagged: string[]
}

export interface SessionPayload {
  session: SessionHeader & {
    manual: boolean
    editable: { exercises: boolean; sets: boolean; sentence: boolean; details: boolean; delete: boolean }
  }
  activity: (StrengthActivity & { max_hr: number | null; load: number | null }) | null
  link: { state: 'linked' | 'unlinked' | 'missing'; candidates: StrengthActivity[] }
  exercises: SessionExercise[]
  totals: SessionTotals
  /** null while no movement is answered (no panel at all) */
  muscles: SessionMuscles | null
  caveats: Caveat[]
  basis: Record<string, string>
}

/** What a write answered with: the session as GET shows it, plus what was written. */
export interface SessionWriteResult extends SessionPayload {
  written: { type: 'session' | 'exercise' | 'set'; id: number; client_id?: string | null; version?: number; created: boolean; deleted?: boolean }
}

export interface SessionRow extends SessionHeader {
  activity: StrengthActivity | null
  /** null: a sentence waiting to be processed (not known, not 0) */
  exercises: number | null
  sets: number | null
  working_sets: number | null
  tonnage_kg: number | null
  tonnage_partial: boolean | null
  names: string[]
  /** the same movements (up to six) with the Serbian gloss, for display */
  movements: Array<{ name: string; name_sr: string | null }>
}

export interface SessionListPayload {
  total: number
  offset: number
  limit: number
  has_more: boolean
  unreadable: string[]
  counts: { pending: number; needs_input: number; parsed: number }
  sessions: SessionRow[]
}

export interface ActivityStrengthPayload {
  activity: StrengthActivity
  is_gym: boolean
  session: SessionPayload | null
  /** standalone sessions of that day that could be this activity */
  candidates: Array<SessionHeader & { exercises: number | null; names: string[]; movements: Array<{ name: string; name_sr: string | null }> }>
  /** a gym activity with no session yet: offer "Upiši vežbe" */
  can_log: boolean
}

// ------------------------------------------------------------------------------- maxes

export interface MaxPoint {
  weight_kg: number
  reps: number
  per_side: boolean
  local_date: IsoDate
  source: 'tested' | 'logged'
  session_id: number | null
  max_id: number | null
}

export interface PercentRow {
  pct: number
  /** rounded to the nearest 2.5 kg */
  kg: number
  exact_kg: number
  heavy: boolean
  /** plates per side of a 20 kg bar (barbell lifts only); [] = the empty bar */
  plates: number[] | null
}

export interface MaxCard {
  ref: string
  user_exercise_id: number | null
  exercise_id: string | null
  name: string
  name_sr: string | null
  pattern: string | null
  equipment: string | null
  key_lift: boolean
  last_date: IsoDate | null
  sessions: number
  /** only a single on file (a test or a logged one-rep set); null = no one-rep max, no table */
  one_rm: MaxPoint | null
  one_rm_dates: { tested: IsoDate[]; logged: IsoDate[] } | null
  bodyweight_ratio: number | null
  /** the heaviest set ("5 x 70 kg"); without one_rm it leads, labelled not a one-rep max */
  heaviest: MaxPoint
  heaviest_differs: boolean
  latest_test: MaxPoint | null
  latest_test_differs: boolean
  heavy: {
    pct: number
    threshold_kg: number
    last: (MaxPoint & { days_ago: number | null }) | null
    within_window: boolean
    window_days: number
    since: { weight_kg: number; reps: number; local_date: IsoDate; pct: number } | null
    weighed_sessions_since: number | null
  } | null
  /** 40-100 % in 5 % steps; empty without a one-rep max */
  percentages: PercentRow[]
  caveats: Caveat[]
}

export interface MaxesPayload {
  today: IsoDate
  cards: MaxCard[]
  exercises: Movement[]
  default_exercise: string | null
  key_lifts: string[]
  percent_steps: number[]
  rounding: { step_kg: number; rule: string }
  heavy_pct: number
  maintenance_days: number
  body_mass: { kg: number | null; source: 'profile' | null }
  plates: { bar_kg: number; plates_kg: number[]; equipment: string }
  coverage: { sessions: number; unparsed: number; maxes: number; working_sets: number }
  caveats: Caveat[]
  basis: Record<string, string>
}

export interface StrengthMax {
  id: number
  client_id: string | null
  version: number
  user_exercise_id: number
  local_date: IsoDate
  weight_kg: number
  reps: number
  tested: boolean
  body_mass_kg: number | null
  source: string | null
  note: string | null
}

export interface MaxWriteResult {
  max: StrengthMax
  card: MaxCard | null
}

// ------------------------------------------------------------------------------- history

export interface HistorySet {
  id: number
  reps: number | null
  weight_kg: number | null
  seconds: number | null
  distance_m: number | null
  per_side: boolean
  kind: SetKind
  metric: Metric
}

export interface SetGroup {
  count: number
  reps: number | null
  weight_kg: number | null
  seconds: number | null
  distance_m: number | null
  per_side: boolean
  kind: SetKind
  top: boolean
}

export interface HistoryRow {
  session_id: number
  local_date: IsoDate | null
  time: string | null
  days_ago: number | null
  activity_id: number | null
  status: SessionStatus | null
  source: SessionSource | null
  basis: Basis | null
  metric: Metric
  sets: HistorySet[]
  groups: SetGroup[]
  top_set: (HistorySet & { index: number }) | null
  pct_of_max: number | null
}

export type PlotUnit = 'kg' | 'reps' | 's' | 'm'

export interface ExerciseHistoryPayload {
  exercise: Movement & {
    book: { key: string | null; aliases: string[]; note: string | null; version: number | null; source: string | null; own: boolean }
  }
  card: MaxCard | null
  maxes: Array<{ id: number; version: number; local_date: IsoDate; weight_kg: number; reps: number; tested: boolean; body_mass_kg: number | null; note: string | null }>
  total: number
  offset: number
  limit: number
  has_more: boolean
  /** rows of the actual sets, newest first (paged) */
  sessions: HistoryRow[]
  /** one point per session, oldest first, the whole history */
  series: {
    /** the heaviest working set in plot.unit */
    top: Array<{ session_id: number; local_date: IsoDate | null; value: number | null; reps: number | null; weight_kg: number | null; seconds: number | null; distance_m: number | null; per_side: boolean }>
    reps: Array<{ session_id: number; local_date: IsoDate | null; value: number | null; sets: number }>
    volume: Array<{ session_id: number; local_date: IsoDate | null; value: number | null; partial: boolean }>
  }
  plot: {
    unit: PlotUnit | null
    unplotted_sets: number
    one_rm_kg: number | null
    heavy_kg: number | null
    best: { value: number; local_date: IsoDate | null; session_id: number; reps: number | null; weight_kg: number | null; seconds: number | null; distance_m: number | null } | null
  }
  records: Array<{ reps: number; weight_kg: number; local_date: IsoDate; session_id: number | null; tested: boolean }>
  totals: { sessions: number; sets: number; working_sets: number; first_date: IsoDate | null; last_date: IsoDate | null }
  caveats: Caveat[]
}

// ------------------------------------------------------------------------------- weeks

export type CoverageState = 'none' | 'under' | 'held' | 'over'

export interface WeekRow {
  week: IsoDate
  sessions: number | null
  sessions_with_sets: number | null
  watch_only: number | null
  sets: number | null
  reps: number | null
  tonnage_kg: number | null
  tonnage_partial: boolean | null
  minutes: number | null
  partial: boolean
  no_record: boolean
}

export interface WeeksPayload {
  end: IsoDate
  weeks: number
  week_start: string
  unreadable: string[]
  window_unavailable: boolean
  week_keys: IsoDate[]
  series: WeekRow[]
  /** per muscle, aligned with week_keys: fractional working sets (null = no costed session that week) */
  coverage: Array<{ muscle: Muscle; sets: Array<number | null>; states: CoverageState[]; total: number }>
  patterns: Array<{ pattern: string; sets: number | null; no_record: boolean }>
  untouched: Muscle[]
  first_logged_week: IsoDate | null
  bands: Array<{ key: CoverageState; lo: number | null; hi: number | null }>
  counting: { primary: number; secondary: number; warmups: boolean }
  totals: { sessions: number; sessions_with_sets: number; watch_only: number }
  caveats: Caveat[]
  basis: Record<string, string>
}

// ------------------------------------------------------------------------------- write bodies

export interface SetInput {
  client_id?: string
  reps?: number | null
  weight_kg?: number | null
  seconds?: number | null
  distance_m?: number | null
  per_side?: boolean
  kind?: SetKind
  rpe?: number | null
  /** insert at this index (default: last) */
  position?: number
}

/** A line names its movement by one of: user_exercise_id, exercise (catalogue id), name. */
export interface ExerciseInput {
  client_id?: string
  user_exercise_id?: number
  exercise?: string
  name?: string
  metric?: Metric
  note?: string | null
  position?: number
  sets?: SetInput[]
}

export interface SessionCreateInput {
  client_id?: string
  activity_id?: number
  local_date?: IsoDate
  time?: string | null
  note?: string | null
  /** a typed sentence: stored verbatim as pending (no exercises with it) */
  sentence?: string
  /** the manual logger: source manual, status parsed */
  exercises?: ExerciseInput[]
}

/** Only the fields that changed; null clears, absent leaves alone. */
export interface SessionPatch {
  version?: number
  local_date?: IsoDate
  time?: string | null
  note?: string | null
  activity_id?: number | null
  sentence?: string
}

export interface ExercisePatch {
  version?: number
  user_exercise_id?: number
  exercise?: string
  name?: string
  metric?: Metric | null
  note?: string | null
}

export interface SetPatch {
  version?: number
  reps?: number | null
  weight_kg?: number | null
  seconds?: number | null
  distance_m?: number | null
  per_side?: boolean
  kind?: SetKind
  rpe?: number | null
}

export interface MaxInput {
  client_id?: string
  user_exercise_id?: number
  exercise?: string
  local_date: IsoDate
  weight_kg: number
  reps?: number
  body_mass_kg?: number | null
  note?: string | null
}
