/**
 * The wellness API's payloads, mirrored from api/app/Domain/Wellness: the
 * morning check-in, session RPE, the journal and Za upis. Three stores never merged.
 *
 * Scales are fixed and ship as data (`registry`): Likert 1-5 where 5 is ALWAYS good (soreness 5 =
 * none), Borg CR10 0-10 for RPE (sRPE = RPE x minutes). Missing is not zero: an unanswered field is
 * null, an unlogged day has `record: null`, and nulls stay out of every baseline. Labels and anchor
 * words are the screen's (i18n keyed by field); numbers are formatted at render time only.
 */

import type { Freshness, Instant, IsoDate, SportType } from '../training/types'

export type WellnessFieldKey =
  | 'sleep_s'
  | 'sleep_quality'
  | 'fatigue'
  | 'soreness'
  | 'stress'
  | 'mood'
  | 'motivation'
  | 'resting_hr'
  | 'hrv_rmssd_ms'
  | 'weight_kg'
export type LikertKey = 'sleep_quality' | 'fatigue' | 'soreness' | 'stress' | 'mood' | 'motivation'
export type WellnessFlag = 'sick' | 'injured' | 'travel' | 'alcohol' | 'altitude' | 'heat'
export type JournalType = 'injury' | 'illness' | 'note' | 'weight'
export type JournalSide = 'left' | 'right' | 'both'
export type FollowupKind = 'log' | 'closed' | 'reopened'
export type JournalTraining = 'as_planned' | 'felt_it' | 'shortened' | 'could_not' | 'none'
export type JournalSymptom = 'fever' | 'throat' | 'nose' | 'cough' | 'stomach' | 'fatigue'
/** why the app may ask "is it over?": the two newest rated days are both 0, or nothing was written for a while */
export type JournalAsk = 'painfree' | 'silent'

export interface WellnessField {
  key: WellnessFieldKey
  type: 'duration' | 'likert' | 'int' | 'float'
  min: number
  max: number
  step: number
  unit: 's' | 'bpm' | 'ms' | 'kg' | null
  control: 'duration' | 'segmented' | 'stepper' | 'number'
  /** which way is good; null = described, never judged (weight) */
  polarity: 'higher_is_better' | 'lower_is_better' | null
  group: 'wellness' | 'physiology'
  /** inactive fields are kept, not asked (motivation) */
  active: boolean
  in_composite: boolean
}

export interface RpeScale {
  scale: 'cr10'
  min: 0
  max: 10
  /** the points that carry an anchor word (words: i18n) */
  anchors: number[]
}

export interface WellnessRegistry {
  fields: WellnessField[]
  flags: WellnessFlag[]
  soreness_sites: string[]
  /** the five items' sum; 5 is always good, so `higher_is_better` */
  composite: { keys: LikertKey[]; min: 5; max: 25; polarity: 'higher_is_better' | 'lower_is_better' | null }
  rpe: RpeScale
  baseline: { days: number; min_n: number }
}

export interface CheckinRecord {
  date: IsoDate
  sleep_s: number | null
  sleep_quality: number | null
  fatigue: number | null
  soreness: number | null
  stress: number | null
  mood: number | null
  motivation: number | null
  resting_hr: number | null
  hrv_rmssd_ms: number | null
  weight_kg: number | null
  /** true / false as answered; an absent flag is unanswered */
  flags: Partial<Record<WellnessFlag, boolean>> | null
  soreness_sites: string[] | null
  note: string | null
  /** the five items' sum, 5..25 - null unless all five are answered (a partial sum is another scale) */
  composite: number | null
  answered: number
  of: number
  /** 20 x ln(rMSSD) */
  hrv_score: number | null
  /** fields a device supplied rather than the athlete */
  measured: WellnessFieldKey[]
  version: number
  updated_at: Instant | null
}

export interface Baseline {
  mean: number | null
  sd: number | null
  /** under registry.baseline.min_n a deviation is not drawn */
  n: number
  from: IsoDate
  to: IsoDate
}

export type Baselines = Record<WellnessFieldKey | 'composite', Baseline>

export interface CheckinDayPayload {
  date: IsoDate
  today: IsoDate
  is_today: boolean
  is_future: boolean
  timezone: string
  prev_date: IsoDate
  next_date: IsoDate | null
  registry: WellnessRegistry
  /** a Likert item answered (a partial check-in is logged) */
  logged: boolean
  record: CheckinRecord | null
  version: number | null
  /** each field over the 30 days before this date, nulls excluded */
  baseline: Baselines
}

export interface CheckinWriteResult extends CheckinDayPayload {
  written?: { date: IsoDate; version: number; created: boolean }
  deleted?: boolean
}

/** PUT /wellness/checkin/{date}: only what changed; null clears. */
export interface CheckinPatch {
  version?: number
  /** seconds */
  sleep_s?: number | null
  /** as typed: "7h20", "7:20", "7,33" (hours), minutes, seconds */
  sleep?: string | number | null
  sleep_quality?: number | null
  fatigue?: number | null
  soreness?: number | null
  stress?: number | null
  mood?: number | null
  motivation?: number | null
  resting_hr?: number | string | null
  hrv_rmssd_ms?: number | string | null
  weight_kg?: number | string | null
  /** per flag: true / false written, null cleared; `flags: null` clears all */
  flags?: Partial<Record<WellnessFlag, boolean | null>> | null
  soreness_sites?: string[] | null
  note?: string | null
}

// ------------------------------------------------------------------------------- session RPE

export interface RpeActivity {
  id: number
  name: string | null
  sport_type: SportType
  local_date: IsoDate
  start_local: string | null
  moving_time_s: number | null
  distance_m: number | null
}

export interface Rating {
  /** the number in force: the session's own, else the perceived exertion the watch or Strava recorded (`device`) */
  rpe: number | null
  source: 'session' | 'device' | null
  session_rpe: number | null
  strava_value: number | null
  note: string | null
  rated: boolean
  /** RPE x minutes, arbitrary units */
  srpe_load: number | null
  /** the debrief's version (null when there is none) */
  version: number | null
  updated_at: Instant | null
}

export interface RpePayload {
  activity: RpeActivity
  rating: Rating
  scale: RpeScale
}

export interface RpeWriteResult extends RpePayload {
  written: { activity_id: number; version: number; created: boolean } | null
  deleted?: boolean
}

/** PUT /wellness/rpe/{activity}: rpe and/or note (null clears one); feeling, vs_plan and tags are ignored. */
export interface RpePatch {
  version?: number
  rpe?: number | null
  note?: string | null
}

// ------------------------------------------------------------------------------- journal

export interface JournalEntry {
  id: number
  client_id: string | null
  version: number
  date: IsoDate
  type: JournalType
  area: string | null
  label: string | null
  /** 1-5 */
  severity: number | null
  note: string | null
  /** kg for a weight */
  value: number | null
  resolved: boolean
  resolved_on: IsoDate | null
  affects_running: boolean | null
  /** came from an imported journal file (provenance only) */
  imported: boolean
  updated_at: Instant | null
  side: JournalSide | null
  /** "is it over?" is not asked before this day */
  ask_after: IsoDate | null
  /** rows under it, any kind */
  followups: number
  /** the newest row that has a rating */
  last: { date: IsoDate; rating: number } | null
  /**
   * injury / illness: which day of the stretch it is in (or how many that stretch lasted), both
   * ends counted: from the day it last came back, else from its date, to today (open) or to
   * resolved_on (closed; never past today). null for the other types and for one closed without
   * a date
   */
  day: number | null
}

/** A dated row under an injury or an illness: what was written for that day, or the closing / reopening of the record. */
export interface JournalFollowup {
  id: number
  entry_id: number
  client_id: string | null
  version: number
  date: IsoDate
  kind: FollowupKind
  /** 0-10: 0 = no pain / feeling fine, 10 = worst; null = not rated (never a zero) */
  rating: number | null
  training: JournalTraining | null
  /** only under an illness; empty when none was tapped */
  symptoms: JournalSymptom[]
  note: string | null
  /** a log that is the entry's first row, on the entry's own date */
  opens: boolean
  updated_at: Instant
}

/** POST /wellness/journal/{entry}/followups. `kind` defaults to 'log'; 'closed' carries only a note. */
export interface JournalFollowupBody {
  client_id: string
  kind?: FollowupKind
  date: IsoDate
  rating?: number | null
  training?: JournalTraining | null
  symptoms?: JournalSymptom[]
  note?: string | null
}

/** PATCH /wellness/journal/{entry}/followups/{followup}: the same fields, all optional; `kind` never changes. */
export type JournalFollowupPatch = Partial<Omit<JournalFollowupBody, 'client_id' | 'kind'>> & { version?: number }

/** The worst rating written for a day; null = nothing rated that day (unknown, not zero). */
export interface DayRating {
  date: IsoDate
  rating: number | null
}

export interface BodyOpenCard {
  entry: JournalEntry
  /** oldest first, ends today, at most 14 days, never before the entry's date */
  series: DayRating[]
  /** null also while ask_after is in the future */
  ask: JournalAsk | null
  /**
   * days since its newest row of any kind (or since its date), and never counted from before the
   * day that row (or the entry) was written: 0 for anything written today, however it is dated
   */
  quiet_days: number
}

/** What a row needs to name its record without the whole entry. */
export interface JournalEntryRef {
  id: number
  type: JournalType
  area: string | null
  side: JournalSide | null
  label: string | null
  resolved: boolean
}

export type BodyDayItem =
  | { kind: 'followup'; followup: JournalFollowup; entry: JournalEntryRef }
  /** a note on its date; an injury / illness on its date only when no row with opens=true exists; never a weight */
  | { kind: 'entry'; entry: JournalEntry }

/** Only days that have a check-in record or an item; items oldest written first. */
export interface BodyDay {
  date: IsoDate
  checkin: CheckinRecord | null
  items: BodyDayItem[]
}

/** GET /wellness/body?from=&to= */
export interface BodyPayload {
  today: IsoDate
  /** default: to = today, from = to - 13; the span is clamped to 400 days */
  from: IsoDate
  to: IsoDate
  /** every open injury and illness whatever its age, newest activity first */
  open: BodyOpenCard[]
  /** newest first */
  days: BodyDay[]
  closed: { count: number }
  /** anything exists before `from` */
  older: boolean
  /** the rating's scale: 0, 10 */
  scale: { min: number; max: number }
  /** when "is it over?" is asked, and for how long a snooze silences it: 7, 2, 7 */
  ask: { silent_days: number; painfree_days: number; snooze_days: number }
  trainings: JournalTraining[]
  symptoms: JournalSymptom[]
  sides: JournalSide[]
}

/** GET /wellness/journal/{entry} */
export interface JournalEntryDetail {
  today: IsoDate
  entry: JournalEntry
  /** newest first (date, then id) */
  thread: JournalFollowup[]
  /** ends at resolved_on or today (never after today), at most 28 days, never before the entry's date */
  series: DayRating[]
  /**
   * over the whole life of the entry. logs: rows written about a day (a reopening that carries a
   * rating, the training, symptoms or a note is one; a closing never). empty_days: days nothing was written for, without today
   * while it is open and without the days it stood closed between a closing and the next reopening
   */
  stats: { logs: number; rated_days: number; empty_days: number; peak: number | null }
  ask: JournalAsk | null
  scale: { min: number; max: number }
  trainings: JournalTraining[]
  symptoms: JournalSymptom[]
  sides: JournalSide[]
}

/** GET /wellness/journal/closed: every closed injury and illness, newest resolved_on first (unknown last). */
export interface JournalClosedPayload {
  today: IsoDate
  entries: JournalEntry[]
}

/** A follow-up write answers the row (null after a delete) and its entry, whose state and version may have moved with it. */
export interface FollowupWriteResult {
  followup: JournalFollowup | null
  entry: JournalEntry
  replayed?: boolean
}

export interface JournalPayload {
  from: IsoDate
  to: IsoDate
  today: IsoDate
  count: number
  counts: { by_type: Record<JournalType, number> }
  /** newest first */
  entries: JournalEntry[]
  /** unresolved injuries and illnesses from before the window (a niggle never falls off the screen) */
  open_before: JournalEntry[]
  types: JournalType[]
  filters: { active: { key: string; value: string }[]; unreadable: string[] }
}

export interface JournalQueryParams {
  type?: JournalType | string | null
  from?: IsoDate | null
  to?: IsoDate | null
  /** unresolved injuries and illnesses only */
  open?: boolean | null
  q?: string | null
}

export interface JournalBody {
  client_id?: string
  type: JournalType
  date?: IsoDate
  area?: string | null
  label?: string | null
  severity?: number | null
  note?: string | null
  value?: number | string | null
  resolved?: boolean
  resolved_on?: IsoDate | null
  affects_running?: boolean | null
  side?: JournalSide | null
  /** injury / illness: when it holds anything, the first row of the thread, written on the entry's date */
  first?: { rating?: number | null; training?: JournalTraining | null; symptoms?: JournalSymptom[]; note?: string | null }
}

export type JournalPatch = Partial<Omit<JournalBody, 'client_id' | 'first'>> & {
  version?: number
  /** today or later, or null */
  ask_after?: IsoDate | null
}

export interface JournalWriteResult {
  entry: JournalEntry
  replayed: boolean
}

// ------------------------------------------------------------------------------- Za upis

export type InboxNeed = 'rpe' | 'strength' | 'checkin'
export type InboxFigure = 'distance' | 'moving_time' | 'pace' | 'elevation' | 'average_heartrate' | 'max_heartrate'

export interface InboxRules {
  window_hours: number
  min_moving_s: number
  exclude_commute: boolean
  checkin_hours: [number, number]
  /** cards per sheet; the rest are counted (counts.over_cap), never dropped */
  cap: number
  backlog_days: number
  figures: InboxFigure[]
  figures_shown: number
  sync_behind_hours: number
  window_from: 'activity_start'
}

export interface InboxHave {
  rpe: number | null
  rpe_source: 'session' | 'device' | null
  note: string | null
  version: number | null
  strength: boolean
  strength_session_id: number | null
  strength_line: string | null
}

export interface InboxActivityCard {
  id: number
  name: string | null
  sport_type: SportType
  gym: boolean
  manual: boolean
  local_date: IsoDate
  /** HH:MM on the watch */
  start_local: string | null
  moving_time_s: number | null
  distance_m: number | null
  pace_s_per_km: number | null
  elevation_gain_m: number | null
  avg_hr: number | null
  max_hr: number | null
  load: number | null
  load_source: string | null
  shape: unknown
  shape_breaks: unknown
  shape_aspect: number | null
  not_applicable: string[]
  derived: { metrics: boolean; pending: boolean }
}

export interface InboxActivityItem {
  key: string
  kind: 'activity'
  at: Instant
  needs: InboxNeed[]
  done: null
  activity: InboxActivityCard
  /** what the card's strip draws, in order */
  figures: InboxFigure[]
  have: InboxHave
}

export interface InboxCheckinItem {
  key: string
  kind: 'checkin'
  at: Instant
  date: IsoDate
  needs: InboxNeed[]
  done: 'saved' | 'skipped' | null
  done_at?: Instant | null
  have: { answered: number; of: number }
}

export type InboxItem = InboxActivityItem | InboxCheckinItem

export interface InboxSettledActivity {
  key: string
  kind: 'activity'
  at: Instant
  name: string | null
  sport_type: SportType
  activity_id: number
  needs: InboxNeed[]
  done: 'saved' | 'skipped' | null
  done_at: Instant | null
  have: InboxHave
}

export interface InboxCheckinState {
  date: IsoDate
  logged: boolean
  answered: number
  of: number
  composite: number | null
  sleep_s: number | null
  version: number | null
  done: 'saved' | 'skipped' | null
  done_at: Instant | null
  due: boolean
  window: { from: Instant; until: Instant; open: boolean; passed: boolean }
}

export interface InboxPayload {
  generated_at: Instant
  date: IsoDate
  timezone: string
  rules: InboxRules
  rpe: RpeScale
  /** always present, due or not (a tap on the morning notification opens it after 14:00) */
  checkin: InboxCheckinState
  /** pending only, uncapped, chronological - never re-sorted under the user */
  items: InboxItem[]
  pending: number
  counts: { activities: number; checkin: number; rpe: number; strength: number; over_cap: number }
  /** the other half of the window: answered by the data or closed by a mark */
  settled: (InboxSettledActivity | InboxCheckinItem)[]
  backlog: { count: number; days: number; since: IsoDate; sessions: { key: string; id: number; name: string | null; sport_type: SportType; local_date: IsoDate }[] }
  freshness: Freshness
  caveats: string[]
}

export interface InboxMarkResult {
  mark?: { key: string; state: 'saved' | 'skipped'; closed_at: Instant }
  reopened?: boolean
  key?: string
  inbox: InboxPayload
}
