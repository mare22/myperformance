import type { HrZoneBound, PaceZoneBound } from '../training/types'

/** GET/PUT /api/v1/profile/about: the "About me" text the coach reads. */
export interface AboutPayload {
  /** the whole Markdown text (`##` sections); '' when nothing was written */
  text: string
  /** the optimistic lock: a PUT sends the version it read */
  version: number
  /** the text's size in UTF-8 bytes, and the most the server takes */
  bytes: number
  max_bytes: number
}

/** Bounds computed from the anchor on file, to confirm or edit; never stored by themselves. */
export interface ZoneSuggestion<Z> {
  /** what the bounds were computed from: the maximum heart rate, or the threshold pace */
  basis: 'max_hr' | 'threshold_speed'
  /** that anchor's value (bpm or seconds per km) */
  anchor: number
  zones: Z[]
}

/**
 * How heart-rate zones are computed from a maximum heart rate: zone `i + 2` starts at
 * `Math.round(max * shares[i])` and zone 1 at 0, which is what the server's suggestion holds.
 */
export interface HrZoneScheme {
  basis: 'max_hr'
  shares: number[]
}

/** One kind's zone sets: the one in force today, every set's date, and the suggestion. */
export interface ZoneSetsPayload<Z> {
  /** the date the set in force holds from; null without any set */
  valid_from: string | null
  zones: Z[]
  /** every set's valid_from, ascending */
  sets: string[]
  suggestion: ZoneSuggestion<Z> | null
  /** why there is no suggestion: the anchor it needs is not on file, or is so slow that a bound would pass the range */
  suggestion_reason: 'no_max_hr' | 'no_threshold_pace' | 'threshold_pace_too_slow' | null
}

export type Sex = 'M' | 'F' | 'X'

/** The athlete's anchors; null where nothing is on file (never a default). */
export interface Anchors {
  sex: Sex | null
  birthdate: string | null
  /** set when only the year is known (an import); a birth date outranks it */
  birth_year: number | null
  height_cm: number | null
  /** the profile weight: the one the calculations use */
  weight_kg: number | null
  max_hr: number | null
  resting_hr: number | null
  lthr: number | null
  threshold_pace_s_per_km: number | null
  pace_use_gap: boolean
  hr_basis: string | null
  pace_basis: string | null
  /** the optimistic lock: a PUT sends the value it read */
  updated_at: string | null
}

export type AnchorField = 'sex' | 'birthdate' | 'height_cm' | 'weight_kg' | 'max_hr' | 'resting_hr' | 'lthr' | 'threshold_pace_s_per_km' | 'pace_use_gap'

/** PUT /profile/anchors: only the keys present are written; null clears a field. */
export type AnchorsPatch = Partial<Pick<Anchors, AnchorField>> & { updated_at?: string | null }

/** An inclusive range `[min, max]` the server enforces. */
export type Range = [number, number]

/** GET /api/v1/profile/training (and the answer of every write to anchors and zones). */
export interface TrainingProfilePayload {
  /** today in the user's time zone */
  today: string
  timezone: string
  anchors: Anchors
  /** the last weight logged in a check-in or the journal; a series of its own, never the profile weight */
  logged_weight: { kg: number; date: string; source: 'checkin' | 'journal' } | null
  /**
   * 220 minus the age today, from the birth date or the birth year; null without either, or when
   * it is outside `limits.max_hr`. Something to offer while no maximum is on file, never a stored value.
   */
  max_hr_estimate: { bpm: number; age: number } | null
  zones: { hr: ZoneSetsPayload<HrZoneBound> & { scheme: HrZoneScheme }; pace: ZoneSetsPayload<PaceZoneBound> }
  limits: {
    height_cm: Range
    weight_kg: Range
    max_hr: Range
    resting_hr: Range
    lthr: Range
    threshold_pace_s_per_km: Range
    birthdate: [string, string]
    zone_count: Range
    zone_bpm: Range
    zone_pace_s_per_km: Range
  }
  /** after a write: how many activities were marked for a new derive, and whether it was queued */
  rederive?: { activities: number; queued: boolean }
}

/** One zone of a set being written (PUT /profile/zones/{kind}); name and label are optional. */
export type HrZonePut = { name?: string | null; label?: string | null; lo: number; hi: number | null }
export type PaceZonePut = { name?: string | null; label?: string | null; fast_s_per_km: number | null; slow_s_per_km: number | null }
/** `new`: a set valid from today; `replace`: the set in force rewritten in place. */
export type ZoneWriteMode = 'new' | 'replace'

export type MacroMode = 'g_per_kg' | 'percent'
export type TrainingCredit = 'same_day' | 'trailing_7' | 'none'

/** The goal in force: `base_kcal` null means "estimate it from my profile". */
export interface NutritionGoalSettings {
  valid_from: string
  base_kcal: number | null
  activity_factor: number
  /** negative = a deficit */
  adjustment_kcal: number
  held_until: string | null
  macro_mode: MacroMode
  protein_g_per_kg: number | null
  fat_g_per_kg: number | null
  protein_pct: number | null
  fat_pct: number | null
  carb_pct: number | null
  training_credit: TrainingCredit
  updated_at: string | null
}

export type NutritionGoalField = Exclude<keyof NutritionGoalSettings, 'valid_from' | 'activity_factor' | 'updated_at'>

/** PUT /profile/nutrition-goal: only the keys present are written. */
export type NutritionGoalPatch = Partial<Pick<NutritionGoalSettings, NutritionGoalField>> & { updated_at?: string | null }

/** One of the speeds of losing or gaining weight: what the day's goal is under or over the spending, and about how much that is a week */
export interface GoalPace {
  key: 'easy' | 'moderate' | 'fast'
  kcal: number
  kg_per_week: number
}

/** GET/PUT /api/v1/profile/nutrition-goal */
export interface NutritionGoalPayload {
  today: string
  /** null before the first goal */
  goal: NutritionGoalSettings | null
  /** what the base would be when estimated from the profile, or what the estimate lacks */
  estimate: {
    kcal: number | null
    low: number | null
    high: number | null
    bmr_kcal: number | null
    activity_factor: number
    formula: string
    missing: Array<'weight_kg' | 'height_cm' | 'birth_date'>
    reason: 'profile_incomplete' | null
    basis: { weight_kg: number | null; height_cm: number | null; age: number | null; sex: string | null }
    caveats: Array<'sex_unknown_computed_as_male' | 'sex_other_computed_as_female'>
  }
  /** today's goal as it stands */
  day: {
    kcal: number | null
    not_computable: string | null
    base_kcal: number | null
    base_source: 'athlete' | 'estimate'
    training_kcal: number | null
    adjustment_kcal: number
    macros: { protein_g: number | null; carb_g: number | null; fat_g: number | null; reason: string | null }
  }
  /** slowest first */
  paces: GoalPace[]
  /** the energy of a gram, for the grams of a goal still being typed */
  kcal_per_g: { protein_g: number; carb_g: number; fat_g: number }
  limits: {
    base_kcal: Range
    adjustment_kcal: Range
    protein_g_per_kg: Range
    fat_g_per_kg: Range
    protein_pct: Range
    fat_pct: Range
    carb_pct: Range
    held_until: [string, null]
  }
}
