/**
 * The training read API's payloads, mirrored from
 * api/app/Domain/Training/Payloads. SI units throughout (m, s, m/s, bpm); a pace is seconds per
 * kilometre. Dates are the user's local dates ('YYYY-MM-DD'). Nothing here is formatted: format
 * at render time only (Intl sr-Latn-RS / en-GB).
 *
 * Three facts are kept apart on every figure, and the types say which one a field can carry:
 * - `null`: missing - it could exist and was not measured or not derived (draw an em-dash);
 * - a figure named in `not_applicable`: the sport cannot have it (leave the slot blank);
 * - `0`: a real zero (a rest day, a flat run).
 */

import type { SessionStatus } from '../plans/types'

/** A local calendar date, 'YYYY-MM-DD'. */
export type IsoDate = string
/** A wall-clock time without a zone, 'YYYY-MM-DDTHH:MM:SS'. */
export type LocalDateTime = string
/** An instant, ISO 8601 with offset. */
export type Instant = string
/** Strava's sport_type, verbatim ('Run', 'TrailRun', 'WeightTraining', ...). */
export type SportType = string

// ------------------------------------------------------------------------------- shared blocks

export interface UnknownSport {
  requested: string
  did_you_mean: string | null
}

export interface ActiveFilter {
  /** The query-string spelling (min_km, has_rpe, ...): the key a chip removes. */
  key: string
  value: number | boolean | string
  /** English, for an agent; the screen translates by `key`. */
  label: string
}

export interface FiltersBlock {
  start: IsoDate
  end: IsoDate
  days: number
  /** The preset used ('12w', 'all', ...) or 'custom' for explicit dates. */
  range: string
  /** The window began before the first activity and was pulled forward to it. */
  clamped_to_first_activity: boolean
  /** The sport spec as asked ('runs', 'Run,Hike', ...), null when the default applied. */
  sport: string | null
  /** Concrete sport_type values, or ['*'] for every sport. */
  sports: string[]
  /** Asked-for sports that match nothing on file - reported, never corrected. */
  unknown_sports: UnknownSport[]
  active: ActiveFilter[]
  /** Query keys that could not be read and were not applied (never a 400). */
  unreadable: string[]
}

export type ExtentKey = 'km' | 'up' | 'min' | 'hr' | 'load' | 'if' | 'dcpl'

export interface Extent {
  min: number | null
  max: number | null
  /** Sessions in the window with no value for this dimension (missing or not applicable). */
  missing: number
}

export interface FilterExtents {
  /** Sessions in the window and sport (the narrowings cleared). */
  of: number
  ranges: Record<ExtentKey, Extent>
  with_gps: number
  with_rpe: number
  /** Sessions tagged race, long run or workout. */
  tagged: number
  units: Record<ExtentKey, string>
}

export type FreshnessReason =
  | { code: 'curves_behind'; through: IsoDate; days: number }
  | { code: 'never_synced' }
  | { code: 'sync_old'; days: number }

export interface Freshness {
  today: IsoDate
  timezone: string
  last_sync_at: Instant | null
  last_sync_source: 'import' | 'strava' | 'garmin' | null
  sync_age_days: number | null
  sync_age_hours: number | null
  last_activity_date: IsoDate | null
  last_activity_age_days: number | null
  derived_at: Instant | null
  /** The last day the load curves cover. */
  metrics_through: IsoDate | null
  metrics_age_days: number | null
  stale: boolean
  reasons: FreshnessReason[]
  /** English sentence for an agent; null when nothing is stale. */
  note: string | null
}

export type EvidenceTier = 'A' | 'B' | 'C'

export type LoadMetricKey = 'load' | 'ctl' | 'atl' | 'tsb' | 'acwr' | 'ramp_pct' | 'monotony' | 'strain'

export interface MetricTier {
  tier: EvidenceTier
  label: string
  /** English; a Tier C number is described, never judged. */
  note: string
}

/** Band edges and time constants (Analytics\Load::thresholds) - never restated in web/. */
export interface LoadThresholds {
  acwr: { low: number; sweet_hi: number; watch_hi: number }
  tsb: { very_fresh: number; fresh: number; neutral: number; loaded: number }
  monotony: { concern: number }
  strain: { concern: number }
  ctl_days: number
  atl_days: number
}

export interface Evidence {
  metrics: Record<LoadMetricKey, MetricTier>
  thresholds: LoadThresholds
}

export type TsbBandKey = 'very_fresh' | 'fresh' | 'neutral' | 'loaded' | 'deep'

export interface TsbBand {
  key: TsbBandKey
  low: number | null
  high: number | null
}

// ------------------------------------------------------------------------------- session row

/** Figures a session may not have by nature, in the order surfaces print them. */
export type NotApplicableFigure = 'distance' | 'pace' | 'gap' | 'elevation' | 'decoupling' | 'span'

/**
 * Which formula made a session's load (Analytics\Load: rTSS, else hrTSS, else duration). The
 * session RPE never does: sRPE travels beside the session as its own figure.
 */
export type LoadSource = 'rtss' | 'hrtss' | 'duration' | 'none'

export interface Derived {
  /** false: the derive has not seen this activity - its load, GAP and drift are unknown. */
  metrics: boolean
  /** true: changed since (or never) derived; the next derive recomputes it. */
  pending: boolean
}

export interface SessionRating {
  /** Borg CR10. */
  value: number
  source: 'session' | 'device'
}

/** One session as every training payload hands it out (Figures::shape). */
export interface SessionRow {
  id: number
  name: string | null
  local_date: IsoDate
  start_local: LocalDateTime | null
  sport_type: SportType
  /** Strava's integer: 0/null default, 1 race, 2 long run, 3 workout. */
  workout_type: number | null
  distance_m: number | null
  moving_time_s: number | null
  elapsed_time_s: number | null
  /** The climb a device measured; null on a treadmill (missing) or off foot without one. */
  elevation_gain_m: number | null
  /** Descent from the altitude stream, only where the climb is a measurement. */
  elevation_loss_m: number | null
  /** Moving time over distance, on foot only. */
  pace_s_per_km: number | null
  gap_s_per_km: number | null
  avg_hr: number | null
  max_hr: number | null
  load: number | null
  load_source: LoadSource | null
  intensity_factor: number | null
  decoupling_pct: number | null
  efficiency_factor: number | null
  vam_m_per_h: number | null
  calories: number | null
  commute: boolean | null
  trainer: boolean | null
  manual: boolean | null
  has_gps: boolean
  rpe: SessionRating | null
  not_applicable: NotApplicableFigure[]
  derived: Derived
  /** Present where the track is joined (feed, last activity). */
  span_m?: number | null
  has_shape?: boolean
  /** The card's route picture: flat [x0, y0, x1, y1, ...] in a 0..1000 box, y flipped. Never coordinates. */
  shape?: number[] | null
  /** Indices where the pen lifts. */
  shape_breaks?: number[] | null
  shape_aspect?: number | null
}

// ------------------------------------------------------------------------------- spikes

export type SpikeMeasure = 'distance' | 'time' | 'descent'
export type SpikeBandKey = 'over_100' | '30_100' | '10_30'

export interface SpikeBand {
  key: SpikeBandKey
  label: string
  /** Ratio edges against the 30-day biggest (low exclusive, high inclusive; null = open). */
  low: number
  high: number | null
  /** The study's hazard ratio. */
  hr: number
}

export interface SpikeFigure {
  value: number | null
  /** The biggest of the 30 days before (own day excluded); null without a predecessor. */
  max30: number | null
  max30_date: IsoDate | null
  ratio: number | null
  band: SpikeBandKey | null
}

export interface SpikeSession {
  id: number
  local_date: IsoDate
  name: string | null
  sport_type: SportType
  distance?: SpikeFigure
  time?: SpikeFigure
  descent?: SpikeFigure
}

export interface SpikeMeasureInfo {
  unit: 'm' | 's'
  sports: SportType[]
  /** Only distance was studied (Frandsen 2025); time and descent are descriptions. */
  studied: boolean
  basis: string
}

export interface SpikeCoverage {
  sessions: number
  missing: number
  no_baseline: number
  missing_sessions: Array<{
    id: number
    local_date: IsoDate
    name: string | null
    sport_type: SportType
    reason: 'not_recorded' | 'indoor_or_manual' | 'no_stream' | 'no_altitude'
  }>
  missing_more: number
}

export interface SpikeBlock {
  start: IsoDate
  end: IsoDate
  lookback_days: number
  measures: Record<SpikeMeasure, SpikeMeasureInfo>
  bands: SpikeBand[]
  source: string
  /** Newest first. */
  sessions: SpikeSession[]
  coverage: Record<SpikeMeasure, SpikeCoverage>
  /** Sessions in a band of the studied measure (distance). */
  flagged: number
}

// ------------------------------------------------------------------------------- week cards

export type WeekCardKey = 'distance_m' | 'moving_time_s' | 'elevation_gain_m' | 'elevation_loss_m' | 'load' | 'longest_m'

export interface WeekSessionRef {
  id: number
  local_date: IsoDate
  sport_type: SportType
  distance_m: number | null
  moving_time_s: number | null
}

export interface WeekCard {
  key: WeekCardKey
  value: number | null
  /** The same elapsed days of last week; null when last week predates the data. */
  previous: number | null
  delta: number | null
  last_week_total: number | null
  coverage: { n: number; missing: number; previous_n: number; previous_missing: number }
  caveat: string | null
  session?: WeekSessionRef | null
  previous_session?: WeekSessionRef | null
}

export interface WeekSportCount {
  sport_type: SportType
  sessions: number
  previous: number | null
  last_week: number | null
  moving_time_s: number
  distance_m: number | null
}

export interface WeekCards {
  start: IsoDate
  today: IsoDate
  end: IsoDate
  days_elapsed: number
  week_start: string
  sports: string[]
  sessions: number
  compare: {
    start: IsoDate
    end: IsoDate
    whole_end: IsoDate
    sessions: number | null
    basis: string
    unavailable: string | null
  }
  cards: WeekCard[]
  by_sport: WeekSportCount[]
  partial: true
  note: string
}

// ------------------------------------------------------------------------------- activities list

export interface ShapesOmitted {
  count: number
  reason: 'page_too_large' | 'not_requested'
  max_page: number
  text: string
}

export type ActivitySort = 'date' | 'distance' | 'time' | 'pace' | 'climb' | 'hr' | 'load' | 'if' | 'decoupling' | 'span'

/** One heart-rate zone's share of a feed row's zone time (0-based zone index, slowest first). */
export interface FeedZoneShare {
  zone_index: number
  seconds: number
  share_pct: number
}

/** The best efforts Strava ranked 1-3 when they were run (a feed card's medal). */
export interface FeedMedals {
  gold: number
  silver: number
  bronze: number
  /** Best rank first, then the longest distance. */
  top: { name: string; distance_m: number | null; elapsed_time_s: number | null; pr_rank: 1 | 2 | 3 }
}

/** A feed row: the session row plus the card's extras (this page's rows only). */
export interface FeedRow extends SessionRow {
  /** null: no heart-rate zone time on file (missing, not a bar of zeros). */
  hr_zones: FeedZoneShare[] | null
  /** null: no best effort ranked 1-3. */
  medals: FeedMedals | null
}

export interface ActivitiesPayload {
  filters: FiltersBlock & { extents: FilterExtents }
  count: number
  total: number
  offset: number
  limit: number
  has_more: boolean
  sort: ActivitySort
  dir: 'asc' | 'desc'
  sorts: ActivitySort[]
  shapes_omitted: ShapesOmitted | null
  activities: FeedRow[]
}

// ------------------------------------------------------------------------------- calendar

export type CalendarDayState = 'active' | 'rest' | 'future' | 'before_data'

export interface CalendarActivity {
  id: number
  sport_type: SportType
  name: string | null
  distance_m: number | null
  moving_time_s: number | null
  load: number | null
}

export interface CalendarDay {
  date: IsoDate
  in_month: boolean
  is_today: boolean
  state: CalendarDayState
  /** null on a future or before-data day; 0 on a rest day. */
  sessions: number | null
  distance_m: number | null
  moving_time_s: number | null
  load: number | null
  /** Some session that day has no load: the sum is a floor. */
  load_partial: boolean
  sports: SportType[]
  activities: CalendarActivity[]
  /** 0 rest, 1..levels-1 by the user's own quartiles, null when unknown. */
  heat: number | null
}

export interface CalendarPayload {
  month: string
  start: IsoDate
  end: IsoDate
  grid_start: IsoDate
  grid_end: IsoDate
  week_start: string
  today: IsoDate
  prev_month: string
  next_month: string
  filters: FiltersBlock & { ignored: string[] }
  totals: {
    sessions: number
    active_days: number
    rest_days: number
    distance_m: number | null
    moving_time_s: number
    load: number | null
    load_partial: boolean
  } | null
  totals_unavailable: 'future' | 'before_first_activity' | null
  heat: { metric: 'load'; levels: number; edges: number[]; basis: string }
  days: CalendarDay[]
}

// ------------------------------------------------------------------------------- activity detail

export interface HrZoneBound {
  zone_index: number
  name: string
  label: string | null
  unit: 'bpm'
  lo: number
  /** Exclusive; null = the open top zone. */
  hi: number | null
}

export interface PaceZoneBound {
  zone_index: number
  name: string
  label: string | null
  unit: 's_per_km'
  /** null = no limit on that side (a fact, not missing). */
  fast_s_per_km: number | null
  slow_s_per_km: number | null
}

export type ZoneBound = HrZoneBound | PaceZoneBound

export type ZoneModel = 'hr' | 'gap' | 'pace'

export type ActivityZoneReason =
  | 'no_zones_configured'
  | 'derive_pending'
  | 'no_stream'
  | 'no_heart_rate'
  | 'no_pace_signal'
  | 'not_on_foot'
  | 'too_short_or_not_a_run'

export interface ActivityZones {
  model: ZoneModel
  applies: boolean
  available: boolean
  reason: ActivityZoneReason | null
  valid_from: IsoDate | null
  counts: 'elapsed' | 'moving'
  total_s: number | null
  zones: Array<ZoneBound & { seconds: number | null; share_pct: number | null }>
}

export interface ActivityMetricsBlock {
  /** false: no metrics row yet (not derived). */
  available: boolean
  gap_s_per_km: number | null
  gap_distance_m: number | null
  ngp_s_per_km: number | null
  normalized_grade_pct: number | null
  decoupling_pct: number | null
  efficiency_factor: number | null
  intensity_factor: number | null
  load: number | null
  load_source: LoadSource
  load_basis: string | null
  rtss: number | null
  hrtss: number | null
  trimp: number | null
  hr_reserve_avg_pct: number | null
  vam_m_per_h: number | null
  elevation_loss_m: number | null
  elevation_gain_computed_m: number | null
  elevation_per_km: number | null
  formula_version: number | null
  computed_at: Instant | null
  tiers: { load: MetricTier }
  basis: Record<string, string>
}

export interface Split {
  split_index: number
  distance_m: number | null
  elapsed_time_s: number | null
  moving_time_s: number | null
  elevation_difference_m: number | null
  avg_speed_mps: number | null
  pace_s_per_km: number | null
  gap_s_per_km: number | null
  avg_hr: number | null
  pace_zone: number | null
}

export interface Lap {
  lap_index: number
  name: string | null
  distance_m: number | null
  elapsed_time_s: number | null
  moving_time_s: number | null
  avg_speed_mps: number | null
  max_speed_mps: number | null
  pace_s_per_km: number | null
  avg_hr: number | null
  max_hr: number | null
  avg_cadence: number | null
  avg_watts: number | null
  elevation_gain_m: number | null
  start_index: number | null
  end_index: number | null
  pace_zone: number | null
}

export interface ActivityBestEffort {
  name: string
  distance_m: number | null
  elapsed_time_s: number | null
  moving_time_s: number | null
  pace_s_per_km: number | null
  /** Strava's PR rank when it was run (1-3), or null. */
  pr_rank: number | null
  /** Rank today among every effort of this name on file (1 = the current best). */
  rank: number | null
  of: number
  is_best: boolean
  start_index: number | null
  end_index: number | null
}

export type RouteReason = 'derive_pending' | 'no_track' | 'no_gps'

export interface RouteBlock {
  /** [[lat, lon], ...] real coordinates (simplified): only on this payload. */
  track: Array<[number, number]> | null
  /** [west, south, east, north]. */
  bounds: [number, number, number, number] | null
  points: number
  source: 'stream' | 'polyline' | null
  reason: RouteReason | null
  /** Whether this install has a basemap archive; without one the route is drawn on a plain ground. */
  basemap: boolean
}

export interface RpeBlock {
  value: number | null
  source: 'session' | 'device' | null
  scale: 'cr10'
  note: string | null
  /** RPE x moving minutes. */
  srpe_load: number | null
  rated: boolean
  strava_value: number | null
}

export interface JournalEntryRow {
  id: number
  type: 'injury' | 'illness' | 'note' | 'weight' | null
  area: string | null
  label: string | null
  severity: number | null
  note: string | null
  value: number | null
  resolved: boolean
  resolved_on: IsoDate | null
}

/** A row written for that day under an injury or an illness, with what names its record. */
export interface JournalFollowupRow {
  id: number
  entry_id: number
  type: 'injury' | 'illness'
  area: string | null
  side: 'left' | 'right' | 'both' | null
  label: string | null
  kind: 'log' | 'closed' | 'reopened'
  /** 0-10, 10 worst; null = not rated. */
  rating: number | null
  training: 'as_planned' | 'felt_it' | 'shortened' | 'could_not' | 'none' | null
  symptoms: Array<'fever' | 'throat' | 'nose' | 'cough' | 'stomach' | 'fatigue'>
  note: string | null
}

export interface CheckinFields {
  sleep_s: number | null
  /** Likert 1-5, 5 always good (soreness included). */
  sleep_quality: number | null
  fatigue: number | null
  soreness: number | null
  stress: number | null
  mood: number | null
  motivation: number | null
  resting_hr: number | null
  hrv_rmssd_ms: number | null
  weight_kg: number | null
}

export interface DayBlock {
  date: IsoDate
  journal: JournalEntryRow[]
  followups: JournalFollowupRow[]
  checkin: (CheckinFields & { note: string | null }) | null
  load: {
    load: number
    activity_count: number
    unloaded_count: number
    partial: boolean
    ctl: number | null
    atl: number | null
    tsb: number | null
    acwr: number | null
  } | null
}

export type StreamReason = 'not_synced' | 'no_file' | 'empty' | 'unreadable' | 'no_time'

export interface StreamsMeta {
  available: boolean
  reason: StreamReason | null
  source_samples: number | null
  keys: string[]
}

export interface ActivityDetail extends SessionRow {
  strava_id: string | null
  /** where the row came from: the source that created it writes it, forever */
  source: 'strava' | 'manual' | 'garmin' | null
  /** Garmin's activity id, as a string; null for a row Garmin did not create */
  garmin_activity_id: string | null
  description: string | null
  start_utc: Instant | null
  timezone: string | null
  device_name: string | null
  avg_speed_mps: number | null
  max_speed_mps: number | null
  /** As Strava reports it: per leg on foot (steps/min = x cadence_steps_factor). */
  avg_cadence: number | null
  cadence_steps_factor: number | null
  avg_watts: number | null
  weighted_avg_watts: number | null
  kilojoules: number | null
  suffer_score: number | null
  elev_high_m: number | null
  elev_low_m: number | null
  pr_count: number | null
  achievement_count: number | null
  is_race: boolean
  detail_synced: boolean
  streams_synced: boolean
}

export interface ActivityPayload {
  activity: ActivityDetail
  metrics: ActivityMetricsBlock
  not_applicable: NotApplicableFigure[]
  derived: Derived
  splits: Split[]
  laps: Lap[]
  best_efforts: ActivityBestEffort[]
  zones: { hr: ActivityZones; pace: ActivityZones }
  /** Whether chart series exist; fetch them with useActivityStreamsQuery. */
  streams: StreamsMeta
  route: RouteBlock
  rpe: RpeBlock
  day: DayBlock
  /** The spike rule for this session; null off foot. */
  spike: {
    lookback_days: number
    distance: SpikeFigure | null
    time: SpikeFigure | null
    descent: SpikeFigure | null
    measures: Record<SpikeMeasure, SpikeMeasureInfo>
    bands: SpikeBand[]
    source: string
  } | null
  neighbours: { prev_id: number | null; next_id: number | null }
  /** The athlete's correction of an indoor session on foot (null fields = Strava's value). */
  edit: ActivityEdit
}

/** What the athlete corrected on an indoor session, and whether it can be corrected. */
export interface ActivityEdit {
  /** an indoor session on foot without GPS (a treadmill): name, distance and climb can be corrected */
  editable: boolean
  name: string | null
  distance_m: number | null
  elevation_gain_m: number | null
}

/** PATCH body: a key present is written, null takes Strava's value back. */
export interface ActivityEditBody {
  name?: string | null
  distance_m?: number | null
  elevation_gain_m?: number | null
}

export interface ActivityEditResult {
  activity: { id: number; name: string | null; distance_m: number | null; elevation_gain_m: number | null; edit: ActivityEdit }
}

export type StreamChannel =
  | 'time_s'
  | 'distance_m'
  | 'hr'
  | 'velocity_mps'
  | 'pace_s_per_km'
  | 'gap_s_per_km'
  | 'altitude_m'
  | 'cadence'
  | 'grade_pct'
  | 'watts'
  | 'moving'
  | 'hr_zone'
  | 'latlng'

export interface StreamSeries {
  time_s: number[]
  distance_m: Array<number | null> | null
  hr: Array<number | null> | null
  velocity_mps: Array<number | null> | null
  /** On foot only; null in a bin that is mostly standing still. */
  pace_s_per_km: Array<number | null> | null
  gap_s_per_km: Array<number | null> | null
  altitude_m: Array<number | null> | null
  cadence: Array<number | null> | null
  grade_pct: Array<number | null> | null
  watts: Array<number | null> | null
  moving: boolean[]
  /** 0-based HR zone per bin under the set valid on the activity's date. */
  hr_zone: Array<number | null> | null
  /** Absolute position per bin (map marker following the chart). */
  latlng: Array<[number, number] | null> | null
}

export interface StreamsPayload {
  activity_id: number
  local_date: IsoDate
  sport_type: SportType
  unreadable: string[]
  zones: { model: 'hr'; valid_from: IsoDate | null; zones: HrZoneBound[] }
  available: boolean
  reason: StreamReason | null
  source_samples: number
  points: number
  binning?: string
  channels: StreamChannel[]
  units: Record<string, string> | null
  cadence_steps_factor: number | null
  /** Columnar, one entry per bin; a channel not recorded is null as a whole. */
  series: StreamSeries | null
}

// ------------------------------------------------------------------------------- statistics: volume

export type VolumeMetric = 'distance_m' | 'moving_time_s' | 'elevation_gain_m' | 'elevation_loss_m' | 'load'
export type VolumeBucket = 'day' | 'week' | 'month'
export type CompareMode = 'prior' | 'last_year' | 'two_years' | 'none'

export type VolumeValues = Record<VolumeMetric, number | null>

export interface Averages {
  pace_s_per_km: number | null
  gap_s_per_km: number | null
  elevation_per_km: number | null
}

export interface VolumeTotals extends Averages {
  start: IsoDate
  end: IsoDate
  days: number
  activities: number
  distance_m: number | null
  moving_time_s: number | null
  elevation_gain_m: number | null
  elevation_loss_m: number | null
  load: number | null
  elapsed_time_s: number | null
  active_days: number | null
  rest_days: number | null
  longest_m: number | null
  biggest_climb_m: number | null
  avg_hr: number | null
  activities_with_hr: number
  distance_per_week_m: number | null
  /** Sessions whose figure was not measured (left out of the sum). */
  missing: Record<VolumeMetric, number>
  caveats: string[]
  /** Why an empty window is empty when it predates the data. */
  window_unavailable: string | null
}

export interface Delta {
  abs: number | null
  pct: number | null
  /** Set only for pace and GAP (lower is faster); null for volume (described, never judged), average HR (no honest direction) or no change. */
  better: boolean | null
}

export interface CompareBaseline {
  mode: Exclude<CompareMode, 'none'>
  align: 'weekday' | 'date'
  start: IsoDate
  end: IsoDate
  days: number
  /** English: what the delta is measured against. */
  label: string
  partial?: string
}

export interface VolumeBucketRow {
  bucket: string
  start: IsoDate
  end: IsoDate
  /** Still running (today is in it or it ends in the future). */
  partial: boolean
  /** Cut by the window's start or end. */
  clipped: boolean
  days: [IsoDate, IsoDate] | null
  sessions: number | null
  active_days: number | null
  values: VolumeValues
  missing: Record<VolumeMetric, number>
  averages: Averages
  longest_m: number | null
  unavailable: 'future' | 'before_first_activity' | 'starts_before_first_activity' | null
  previous?: {
    start: IsoDate
    end: IsoDate
    sessions: number | null
    values: VolumeValues
    unavailable: 'before_first_activity' | 'starts_before_first_activity' | null
  } | null
}

export interface VolumeCaveat {
  metric: VolumeMetric | null
  text: string
  n?: number
  missing?: number
}

export interface VolumeBuckets {
  bucket: VolumeBucket
  compare: CompareMode
  metrics: VolumeMetric[]
  total: VolumeValues
  previous_total: VolumeValues | null
  buckets: VolumeBucketRow[]
  coverage: Record<VolumeMetric, { n: number; missing: number }>
  caveats: VolumeCaveat[]
  basis: string | null
}

export interface SportVolume extends Averages {
  sport_type: SportType
  sessions: number
  distance_m: number | null
  moving_time_s: number | null
  elevation_gain_m: number | null
  elevation_loss_m: number | null
  load: number | null
  share_of_time_pct: number | null
}

export interface Cumulative {
  since: 'year' | 'month'
  compare: 'prior' | 'last_year' | 'none'
  start: IsoDate
  end: IsoDate
  today: IsoDate
  dates: IsoDate[]
  /** Running sums; null after today and before the first activity. */
  values: Record<VolumeMetric, Array<number | null>>
  previous_start: IsoDate | null
  previous_end: IsoDate | null
  previous_dates: IsoDate[] | null
  previous: Record<VolumeMetric, Array<number | null>> | null
  at_today: VolumeValues
  previous_at_today: VolumeValues | null
  previous_total: VolumeValues | null
  caveats: VolumeCaveat[]
  basis: string | null
  partial: true
}

export interface VolumePayload {
  filters: FiltersBlock
  bucket: VolumeBucket
  totals: VolumeTotals
  compare: {
    mode: CompareMode
    align: 'weekday' | 'date'
    baseline: CompareBaseline | null
    previous: VolumeTotals | null
    delta: Record<string, Delta> | null
    previous_unavailable: string | null
  }
  volume: VolumeBuckets
  by_sport: SportVolume[]
  week: WeekCards
  cumulative: Cumulative | null
  unavailable_metrics: Record<string, string>
  freshness: Freshness
}

// ------------------------------------------------------------------------------- statistics: load

export interface DailyLoadRow {
  local_date: IsoDate
  load: number
  activity_count: number
  unloaded_count: number
  /** Some session that day has no computable load: the load is a floor. */
  partial: boolean
  ctl: number | null
  atl: number | null
  tsb: number | null
  acwr: number | null
  ramp_pct: number | null
  monotony: number | null
  strain: number | null
}

export interface WeeklyLoadRow {
  bucket: IsoDate
  start: IsoDate
  end: IsoDate
  days: number
  load: number | null
  sessions: number | null
  unloaded: number | null
  partial: boolean
}

export interface LoadCurrent extends DailyLoadRow {
  as_of: IsoDate
  /** Positions in English: the same sentence shape in every band, never a verdict. */
  acwr_position: string
  tsb_position: string
  tsb_band: TsbBand | null
  tsb_description: string
  monotony_description: string
}

export interface RecoveryField {
  key: 'sleep_secs' | 'hrv_rmssd' | 'resting_hr'
  label: string
  label_sr: string
  unit: string
  polarity: 'higherIsBetter' | 'lowerIsBetter'
  today: number | null
  baseline: { mean: number | null; n: number; days: number; from: IsoDate; to: IsoDate }
  /** null below min_baseline_n logged days. */
  delta: number | null
  lane_logged: number
  series: Array<{ date: IsoDate; value: number | null }>
}

export interface RecoveryBlock {
  date: IsoDate
  checked_in: boolean
  min_baseline_n: number
  lane_days: number
  fields: RecoveryField[]
  basis: string
}

export interface TargetRace {
  id: number
  name: string
  date: IsoDate
  priority: 'A' | 'B' | 'C' | null
  format: 'backyard' | null
  distance_m: number | null
  days_until: number
  basis: string
}

export interface LoadPayload extends Evidence {
  window: { start: IsoDate; end: IsoDate; range: string; unreadable: string[]; days: number }
  freshness: Freshness
  window_unavailable: string | null
  lanes: Record<LoadMetricKey, { unit: string; tier: LoadMetricKey }>
  daily: DailyLoadRow[]
  weekly: WeeklyLoadRow[]
  current: LoadCurrent | null
  warmup: { days_of_history: number; first: IsoDate; ctl_settled: boolean; acwr_settled: boolean; basis: string } | null
  recovery: RecoveryBlock
  spikes: SpikeBlock
  fitness: { ctl: number | null; as_of: IsoDate | null; change_7d: number | null; change_28d: number | null; basis: string }
  race: TargetRace | null
}

// ------------------------------------------------------------------------------- statistics: zones

export type ZoneBucketState = 'zones' | 'no_sessions' | 'no_zone_data'

export interface ZoneTotal {
  zone_index: number
  zone_name: string
  seconds: number
  share_pct: number | null
  /** Sessions that spent time in this zone. */
  activities: number
}

export interface ZoneBucketRow {
  bucket: string
  start: IsoDate
  end: IsoDate
  partial: boolean
  partial_reason: 'running' | 'clipped' | null
  state: ZoneBucketState
  sessions: number
  with_zones: number
  total_s: number | null
  /** One per zone of by_bucket.zones; null in a no_zone_data bucket, 0 in a no_sessions one. */
  zones: Array<{ zone_index: number; seconds: number | null }>
}

export interface ZonesPayload {
  model: ZoneModel
  available_models: ZoneModel[]
  model_basis: Record<string, unknown> & { model: ZoneModel; zone_count: number; valid_from: IsoDate | null }
  filters: FiltersBlock
  bounds: ZoneBound[]
  bounds_valid_from: IsoDate | null
  sets_in_window: IsoDate[]
  totals: ZoneTotal[]
  total_s: number
  totals_unavailable: {
    code: 'unknown_sport' | 'no_zones_configured' | 'model_has_no_data' | 'no_sessions' | 'no_zone_time'
    text: string
  } | null
  by_bucket: {
    bucketing: VolumeBucket
    chosen: 'auto' | 'asked'
    auto_rule: string
    zones: Array<{ zone_index: number; zone_name: string }>
    buckets: ZoneBucketRow[]
    /** One scale for every zone's chart. */
    scale_max_s: number | null
  }
  coverage: {
    sessions: number
    with_zones: number
    without_zones: number
    not_applicable: number
    missing: Array<{
      id: number
      local_date: IsoDate
      name: string | null
      sport_type: SportType
      reason: 'no_signal' | 'no_stream' | 'not_derived'
    }>
    missing_more: number
  }
  freshness: Freshness
}

// ------------------------------------------------------------------------------- statistics: efficiency

export interface MedianStat {
  median: number | null
  n: number
}

export interface EfficiencyBand {
  lo: number
  hi: number | null
  source: 'zone' | 'query'
  zone_index: number | null
  zone_name: string | null
  valid_from: IsoDate | null
}

export interface EfficiencyMonth {
  month: string
  start: IsoDate
  end: IsoDate
  /** null before the first activity on file. */
  runs: number | null
  efficiency_factor: { median: number | null; p25: number | null; p75: number | null; n: number; without: number }
  decoupling_pct: MedianStat & { without: number }
  band: {
    runs: number | null
    gap_s_per_km: MedianStat
    efficiency_factor: MedianStat
    avg_hr: { median: number | null }
    few: boolean
  } | null
  few: boolean
  partial: boolean
  unavailable: 'before_first_activity' | null
}

export interface EfficiencyPayload {
  metric: 'efficiency_factor'
  unit: 'm_per_min_per_beat'
  aggregate: 'median'
  filter: { sport: string; workout_type: string; min_min: string; label: string }
  start: IsoDate
  end: IsoDate
  months_asked: number
  min_runs: number
  band: EfficiencyBand | null
  /** The zones `band_zone` can name: the heart-rate set in force today, slowest first. */
  band_options: Array<{ zone_index: number; name: string; label: string | null; lo: number; hi: number | null }>
  unreadable: string[]
  months: EfficiencyMonth[]
  basis: string
  caveats: Array<{ code: 'heat' | 'terrain' | 'sensor' | 'few'; text: string; min_runs?: number }>
}

// ------------------------------------------------------------------------------- records

export interface EffortCoverage {
  enriched_activities: number
  total_activities: number
  pending: number
  earliest_effort_date: IsoDate | null
  covered_days: number | null
  complete: boolean
}

export interface BestEntry {
  rank: number | null
  elapsed_time_s: number
  distance_m: number
  pace_s_per_km: number
  activity_id: number
  local_date: IsoDate
  activity_name: string | null
  sport_type: SportType
  avg_hr: number | null
  max_hr: number | null
}

export interface ProgressionPoint {
  local_date: IsoDate
  elapsed_time_s: number
  pace_s_per_km: number
  activity_id: number
}

export interface DistanceBests {
  /** Strava's best-effort name ('5k', 'Half-Marathon', ...). */
  name: string
  distance_m: number
  efforts: number
  best: BestEntry | null
  /** The three fastest, all time. */
  top: BestEntry[]
  recent_best: BestEntry | null
  /** The efforts that set a new best, oldest first. */
  progression: ProgressionPoint[]
}

export interface CriticalSpeed {
  cs_m_per_s: number
  cs_pace_s_per_km: number
  d_prime_m: number
  from: string
}

export interface PredictionEstimate {
  model: 'riegel' | 'critical_speed' | 'threshold_pace'
  from: string
  predicted_s: number
  [key: string]: unknown
}

export interface Prediction {
  predictable: boolean
  not_predictable_reason: string | null
  race_id: number | null
  basis: string[]
  basis_note: string | null
  submaximal_inputs_only: boolean
  coverage: EffortCoverage
  target: { distance_km: number; gain_m: number; loss_m: number; flat_equivalent_km: number }
  form_window_days: number
  used_recent_form: boolean
  estimates: PredictionEstimate[]
  consensus_s: number | null
  range_s: [number, number] | null
  full_range_s: [number, number] | null
  target_pace_s_per_km: number | null
  target_gap_s_per_km: number | null
  critical_speed: CriticalSpeed | null
  reference_efforts: Array<Record<string, unknown>>
  pacing_plan: Array<{
    quarter: number
    km_from: number
    km_to: number
    target_pace_s_per_km: number
    segment_s: number
    cumulative_s: number
  }> | null
  model_caveat: string | null
}

export interface RaceRow {
  id: number
  slug: string
  name: string
  local_date: IsoDate
  start_time: string | null
  sport_type: SportType | null
  format: 'backyard' | null
  distance_m: number | null
  elevation_gain_m: number | null
  lap_distance_m: number | null
  goal_laps: number | null
  goal_time_s: number | null
  goal_note: string | null
  priority: 'A' | 'B' | 'C' | null
  status: 'planned' | 'done' | 'dnf' | 'dns' | 'cancelled' | null
  days_until: number
  weeks_until: number
  is_past: boolean
  predictable: boolean
  not_predictable_reason: string | null
}

export interface UpcomingRace extends RaceRow {
  /** Always present; empty-shaped with not_predictable_reason when the format has no finish. */
  prediction: Prediction
}

export interface PastRace extends RaceRow {
  result: {
    activity_id: number
    local_date: IsoDate
    name: string | null
    distance_m: number | null
    elapsed_time_s: number | null
    moving_time_s: number | null
    elevation_gain_m: number | null
    /** Elapsed minus goal; negative is under the goal. */
    goal_delta_s: number | null
    goal_delta_basis: string
  } | null
}

export interface RecordsPayload {
  today: IsoDate
  form_days: number
  form_since: IsoDate
  unreadable: string[]
  coverage: EffortCoverage
  coverage_note: string | null
  bests: DistanceBests[]
  critical_speed: CriticalSpeed | null
  critical_speed_basis: 'recent' | 'all_time'
  races: { upcoming: UpcomingRace[]; past: PastRace[] }
  model_caveat: string
}

export interface EffortHistoryRow {
  activity_id: number
  local_date: IsoDate
  activity_name: string | null
  sport_type: SportType
  elapsed_time_s: number
  pace_s_per_km: number
  pr_rank: number | null
  /** Rank today among all efforts of this name (1 = the current best). */
  rank: number
  /** It was a new best when it was run. */
  set_best: boolean
  avg_hr: number | null
}

export interface EffortHistoryPayload {
  name: string
  known: boolean
  distance_m: number | null
  names: string[]
  standard_names: string[]
  did_you_mean: string | null
  count: number
  best_s: number | null
  first_date: IsoDate | null
  last_date: IsoDate | null
  /** Oldest first. */
  efforts: EffortHistoryRow[]
  coverage: EffortCoverage
}

// ------------------------------------------------------------------------------- today

export interface FormBlockAvailable {
  available: true
  reason: null
  as_of: IsoDate
  load: number
  ctl: number | null
  atl: number | null
  tsb: number | null
  acwr: number | null
  ramp_pct: number | null
  monotony: number | null
  strain: number | null
  tsb_band: TsbBand | null
  tsb_position: string
  acwr_position: string
  monotony_description: string
  ctl_change_7d: number | null
  ctl_change_28d: number | null
  days_of_history: number
  ctl_settled: boolean
  acwr_settled: boolean
  trend: Array<{ local_date: IsoDate; load: number; partial: boolean; ctl: number | null; atl: number | null; tsb: number | null }>
}

export interface FormBlockUnavailable {
  available: false
  reason: string
  as_of: null
  trend: []
  days_of_history: 0
}

export type FormBlock = FormBlockAvailable | FormBlockUnavailable

export interface PlannedSession {
  id: number
  sport_type: SportType
  is_rest: boolean
  title: string | null
  /** A short title read from the prose (plan API "Workout"); shown instead of `title`. */
  name: string | null
  dose_text: string | null
  distance_min_m: number | null
  distance_max_m: number | null
  duration_min_s: number | null
  duration_max_s: number | null
  /** A ceiling has no floor ("<= 8 km"). */
  is_ceiling: boolean
  /** null = the author declined to cost it (a dash), not 0. */
  load_planned: number | null
  is_key: boolean
  start_date: IsoDate
  end_date: IsoDate | null
  linked_activity_id: number | null
  /** The plan screen's status (PlanMatcher over the whole plan); null when the week is not matched. */
  status: SessionStatus | null
  /** pending with its day behind today but its flex window still open */
  open: boolean
  window_closes: IsoDate | null
  /** Days from the planned day to the day it happened (flex plus a move by hand); 0 otherwise. */
  day_offset: number
  /** The date first planned, when moved by hand. */
  planned_date: IsoDate | null
  moved_by_hand_days: number | null
  skip_reason: string | null
  /** The activities this session took. */
  activity_ids: number[]
}

export interface StripDay {
  date: IsoDate
  is_today: boolean
  is_future: boolean
  activities: Array<{
    id: number
    sport_type: SportType
    name: string | null
    distance_m: number | null
    moving_time_s: number | null
    load: number | null
    workout_type: number | null
    /** The planned session it counted for; null = outside the plan. */
    session_id: number | null
  }>
  planned: PlannedSession[]
  statuses: (SessionStatus | null)[]
  /** Sessions first planned on this day that now stand on another (moved by hand, this week or another). */
  moved_out: Array<{ id: number; sport_type: SportType; title: string | null; name: string | null; planned_date: IsoDate; to_date: IsoDate; status: SessionStatus | null }>
}

export interface WeekStrip {
  start: IsoDate
  end: IsoDate
  days: StripDay[]
  plan: {
    id: number
    title: string
    status: 'draft' | 'upcoming' | 'active' | 'archived' | null
    start_date: IsoDate
    end_date: IsoDate
    week: {
      week_index: number
      kind: string | null
      heading: string | null
      purpose: string | null
      load_target_min: number | null
      load_target_max: number | null
      start_date: IsoDate
      end_date: IsoDate
    } | null
  } | null
  /** Whether the planned sessions carry the plan screen's statuses (a plan with weeks covers the week). */
  matched: boolean
  matching: string
}

export interface TodayPayload extends Evidence {
  today: IsoDate
  timezone: string
  week_start: string
  freshness: Freshness
  /** The newest activity, with the feed card's extras (zone shares, medals). */
  last_activity: FeedRow | null
  /** Every sport (time, load); distance mixes sports here - use week_runs for kilometres. */
  week: WeekCards
  /** The same week cards over runs only (Run, TrailRun, VirtualRun). */
  week_runs: WeekCards
  /** Morning recovery (sleep, rMSSD, resting HR) against the user's own 28 days before today. */
  recovery: RecoveryBlock
  form: FormBlock
  spikes: SpikeBlock
  week_strip: WeekStrip
  checkin: {
    today: boolean
    last: (CheckinFields & { date: IsoDate; days_ago: number }) | null
    last_7_days: number
    last_28_days: number
    scale: string
  }
  rpe: {
    since: IsoDate
    days: number
    sessions: number
    rated: number
    unrated: number
    unrated_sessions: Array<{ id: number; local_date: IsoDate; name: string | null; sport_type: SportType; moving_time_s: number | null }>
    basis: string
  }
  next_race: TargetRace | null
}
