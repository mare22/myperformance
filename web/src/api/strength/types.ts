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
  /** the latest earlier session of the same movement */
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

/** What an exercise's sets are counted in. */
export type CardCount = 'reps' | 'time' | 'distance'
/** What a set done on each side in turn is said by: "reps per leg". */
export type Limb = 'leg' | 'arm' | 'side'

export interface ExerciseCardSet {
  /** per side when the card's `per_side` */
  reps: number | null
  /** null = none on file (what that means: the card's `load`), never 0 */
  weight_kg: number | null
  seconds: number | null
  distance_m: number | null
  kind: SetKind
  rpe: number | null
  /** the medal: this set was a record on the day of the session; at most one per card */
  record: boolean
}

/**
 * One exercise of a session, whatever the number of lines it was written on: a movement, what its
 * sets are counted in and whether they are per side. In the order of its first set.
 */
export interface ExerciseCard {
  /** unique in the payload */
  key: string
  /** the lines (`SessionExercise.id`) its sets were read from */
  line_ids: number[]
  /** null, like the two ids, for a line nobody resolved: its name is what was written */
  ref: string | null
  user_exercise_id: number | null
  exercise_id: string | null
  name: string
  name_sr: string | null
  /** the first primary muscle; null = none on file */
  muscle: Muscle | null
  /** null: "per side" makes no sense for it and is not offered */
  limb: Limb | null
  count: CardCount
  per_side: boolean
  /** the weight sits on top of body mass: shown as "+15" */
  added_load: boolean
  /** null = the exercise takes a weight and none is on file: a dash, not "body weight" */
  load: 'weight' | 'bodyweight' | 'band' | null
  /** every set, warm-ups too; a per-side set as written, not doubled; null = no set has it */
  totals: { sets: number; reps: number | null; seconds: number | null; distance_m: number | null }
  /** the heaviest working set, or without a weight the total of what is counted */
  headline: { unit: LiftUnit; value: number | null; record: boolean }
  sets: ExerciseCardSet[]
}

export interface SessionPayload {
  session: SessionHeader & {
    /** written set by set: its sentence is composed from its sets and is never processed */
    manual: boolean
    /** the sentence may be rewritten while it waits to be processed, the exercises once it has been */
    editable: { sentence: boolean; exercises: boolean }
  }
  activity: (StrengthActivity & { max_hr: number | null; load: number | null }) | null
  link: { state: 'linked' | 'unlinked' | 'missing'; candidates: StrengthActivity[] }
  /** the lines of the sentence, each with its sets */
  exercises: SessionExercise[]
  /** the same sets by exercise, as the exercises card draws them */
  cards: ExerciseCard[]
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

export interface ActivityStrengthPayload {
  activity: StrengthActivity
  is_gym: boolean
  session: SessionPayload | null
  /** standalone sessions of that day that could be this activity */
  candidates: Array<SessionHeader & { exercises: number | null; names: string[]; movements: Array<{ name: string; name_sr: string | null }> }>
  /** a gym activity with no session yet: its sentence can be typed */
  can_log: boolean
}

/** A row of the exercise picker: how an empty card of it starts. */
export interface ExerciseOption {
  /** null = not in the user's book yet: written by its `exercise_id` */
  user_exercise_id: number | null
  exercise_id: string | null
  name: string
  name_sr: string | null
  muscle: Muscle | null
  limb: Limb | null
  /** as most of its sets were counted, and done, the last time */
  count: CardCount
  per_side: boolean
  added_load: boolean
  /** of an exercise without a weight on any set */
  load: 'bodyweight' | 'band' | null
  /** null = never trained */
  last_date: IsoDate | null
}

/** GET /strength/exercises?q=&limit=: without `q` the trained ones, most recent first. */
export interface ExercisePickerPayload {
  q: string
  limit: number
  exercises: ExerciseOption[]
}

// ------------------------------------------------------------------------------- the Strength page

/** The groups the page lists the muscles in, in its order (labels live in i18n). */
export type MuscleGroup = 'legs' | 'core' | 'back' | 'chest_shoulders' | 'arms'
/** Days since a muscle's last hard set against `bounds.fresh_days` and `bounds.fading_days`. */
export type MuscleState = 'fresh' | 'fading' | 'stale'
/** The last `bounds.window_days` days against the ones before them. */
export type Direction = 'up' | 'level' | 'down'
/** What a chart's values and an exercise's top set are in. */
export type LiftUnit = 'kg' | 'reps' | 's' | 'm'

/** A set as the Strength page ships it: what was done, nothing derived. */
export interface LiftSet {
  /** the stored weight (the total of both hands); null = none (bodyweight, a band) */
  weight_kg: number | null
  /** per side when `per_side` */
  reps: number | null
  seconds: number | null
  distance_m: number | null
  per_side: boolean
}

/** Every number a screen draws against: none of them is a constant in the app. */
export interface StrengthBounds {
  /** a muscle's ring and meter are full at this many hard sets */
  full_sets: number
  /** fresh up to this many days since the last hard set */
  fresh_days: number
  /** fading up to this many, stale after */
  fading_days: number
  /** how many muscles may be pinned */
  max_pins: number
  /** the window a direction, the estimate line, its headline and a new record are read in (days) */
  window_days: number
  /** an estimate is made from sets of up to this many repetitions */
  est_max_reps: number
  /** a set with a logged RPE is hard at this or more */
  hard_rpe: number
  /** a weighed set is hard with at most this many repetitions left */
  hard_reps_left: number
  /** a list row says its age in days up to this, a date after */
  date_after_days: number
}

/** One of the seventeen muscles, always all of them, in the page's order. */
export interface MuscleRow {
  muscle: Muscle
  group: MuscleGroup
  pinned: boolean
  /** the last day with a hard set of an exercise whose primary muscles include it; null = never */
  last_date: IsoDate | null
  /** today minus last_date; null = never trained (a dash, not 0) */
  days: number | null
  /** hard sets on last_date; null = never trained */
  hard_sets: number | null
  state: MuscleState | null
}

/** The `muscles` block of the page; also what PUT /strength/muscles/pins answers. */
export interface MuscleBoard {
  muscles: MuscleRow[]
  /** false while the pinned ones are the default (the five most trained) */
  pins_chosen: boolean
}

/** An exercise as the Strength page names it. */
export interface LiftExercise {
  /** the book entry: the id of its screen (`/strength/exercises/{id}/progress`) */
  user_exercise_id: number
  /** English: the identity */
  name: string
  /** Serbian gloss, display only */
  name_sr: string | null
  /** what it is measured in: what most of its recent working sets are */
  measure: Metric
  /** its sets are done on each side in turn: reps per side */
  per_side: boolean
  /** what its sets with `per_side` are said by; there also when most of its sets are not such */
  limb: Limb
  /** the weight sits on top of body mass (pull-ups, dips): shown as "+kg", never estimated */
  added_load: boolean
  primary_muscles: Muscle[]
  secondary_muscles: Muscle[]
}

/** A row of the page's exercise list. */
export interface OverviewExercise extends LiftExercise {
  /** the user's own words for it (search) */
  aliases: string[]
  last_date: IsoDate
  /** today minus last_date */
  days: number
  /** the top set of its last session; null when that session has only warm-ups */
  top: LiftSet | null
  /** null: too few sessions to say (two in each window), or a band exercise */
  direction: Direction | null
  /**
   * The small line: one value per day trained in the last two windows, oldest first: the estimate
   * (kg) for an estimated exercise, the top set in the exercise's unit otherwise. Null without a
   * direction.
   */
  trend: number[] | null
  /** belongs in the main list (the rest go under "Other") */
  regular: boolean
}

export interface NewRecord {
  user_exercise_id: number
  name: string
  name_sr: string | null
  local_date: IsoDate
  set: LiftSet
}

/** GET /strength/overview: the Strength page. */
export interface StrengthOverviewPayload extends MuscleBoard {
  today: IsoDate
  bounds: StrengthBounds
  /** the latest session with a set; its exercises, in the order they were done, are rows of `exercises` */
  last_session: {
    id: number
    client_id: string | null
    local_date: IsoDate
    time: string | null
    activity_id: number | null
    user_exercise_ids: number[]
  } | null
  /** records set in the last `bounds.window_days` days, one per exercise, newest first */
  new_records: NewRecord[]
  /** every exercise with a logged set, the most recently trained first */
  exercises: OverviewExercise[]
}

/** A set of a session on the exercise screen. */
export interface ProgressSet extends LiftSet {
  kind: SetKind
  /** one of the heaviest working sets of the session (tinted); a warm-up never is */
  top: boolean
}

export interface ProgressSession {
  session_id: number
  client_id: string | null
  activity_id: number | null
  local_date: IsoDate
  /** every set of the exercise in that session, warm-ups included */
  sets: ProgressSet[]
  /** the session's top set; null when it has only warm-ups */
  top: LiftSet | null
}

export interface LiftRecord {
  /** the repetition count a weighed record is for; null for any other (most reps, a hold, a carry) */
  reps: number | null
  set: LiftSet
  local_date: IsoDate
  /** the activity of the session it was set in; null for a max on file and for a session without an activity */
  activity_id: number | null
}

export interface ProgressPoint {
  local_date: IsoDate
  /** in `chart.unit`; an estimate when `chart.kind` is "estimate" */
  value: number
  /** more than `bounds.window_days` days since the point before: the line breaks here */
  breaks_before: boolean
  /** the best real set of that day */
  top: LiftSet
}

/** GET /strength/exercises/{exercise}/progress: one exercise's screen. */
export interface ExerciseProgressPayload {
  today: IsoDate
  bounds: Pick<StrengthBounds, 'window_days' | 'est_max_reps'>
  exercise: LiftExercise
  /** the latest session with it; null = never trained */
  last: ProgressSession | null
  /** all time, heaviest first; empty until the second session */
  records: LiftRecord[]
  /** the headline "≈ kg" (always marked as an estimate); null for a chart of kind "top" and once the line's last day is over `bounds.window_days` days old */
  estimate: { kg: number } | null
  chart: {
    /** estimate: the rolling best estimated one-rep max; top: each day's top set */
    kind: 'estimate' | 'top'
    unit: LiftUnit
    /** how many days `points` cover */
    days: number
    /** the ranges the switch offers (days) and the one it opens on */
    ranges: number[]
    default_range: number
    /** one per day trained, oldest first */
    points: ProgressPoint[]
  }
  /** the sessions before `last`, newest first, a page of them */
  sessions: ProgressSession[]
  /** how many sessions there are before `last` */
  total: number
  offset: number
  limit: number
  has_more: boolean
}

// ------------------------------------------------------------------------------- write bodies

/** The exercise of a written item: the book's entry, a catalogue id, or an English name (a new one becomes the user's own). */
export type ExerciseRef = { user_exercise_id: number } | { exercise: string } | { name: string }

/** An exercise with its sets as a write sends it. */
export type ExerciseInput = ExerciseRef & {
  /** the lines of this session it was read from: the first keeps its words of the sentence and its note (PUT only) */
  line_ids?: number[]
  count: CardCount
  per_side: boolean
  /** a set needs one value; `kind` and `rpe` are lost unless they are sent back */
  sets: Array<{
    reps?: number | null
    weight_kg?: number | null
    seconds?: number | null
    distance_m?: number | null
    kind?: SetKind
    rpe?: number | null
  }>
}

/**
 * POST /strength/sessions: the session of a gym activity, typed as a sentence (stored verbatim,
 * pending) or made of its exercises.
 */
export type SessionCreateInput = { client_id?: string; activity_id: number } & (
  | { sentence: string; exercises?: undefined }
  | { exercises: ExerciseInput[]; sentence?: undefined }
)

/** PUT /strength/sessions/{id}/exercises: all of them, in order. The same body again is a 200. */
export interface SessionExercisesInput {
  version: number
  exercises: ExerciseInput[]
}

/** PATCH /strength/sessions/{id}: only the fields that changed. */
export interface SessionPatch {
  version?: number
  /** while the sentence waits to be processed */
  sentence?: string
  /** tie a session without an activity to this gym activity */
  activity_id?: number
}
