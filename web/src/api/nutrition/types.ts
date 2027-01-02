/**
 * The nutrition API's payloads, mirrored field for field from
 * api/app/Domain/Nutrition. A field added to a payload is added here in the same change.
 *
 * Units are SI and per 100 g where the name says so; dates are the user's local `YYYY-MM-DD`.
 * `null` is "unknown" (an em-dash), never zero: an unlogged day, a macro an item does not state,
 * a slot with nothing costed. Codes (`caveats`, `reason`, `not_computable`, validation errors)
 * are words for the screen to translate, never sentences.
 */

export type MealSlot = 'breakfast' | 'lunch' | 'snack' | 'dinner'
/** The four slots in the day's order (the API's MealShape::SLOTS); every list of slots on a screen is this one. */
export const MEAL_SLOTS: readonly MealSlot[] = ['breakfast', 'lunch', 'snack', 'dinner'] as const

export type FoodSource = 'athlete' | 'label' | 'web' | 'estimate'
export type ParseStatus = 'pending' | 'parsed' | 'needs_input'
/** How a meal was logged: a food in an amount, kcal without a food, a frozen recipe serving, words waiting, a costed sentence. */
export type MealKind = 'food' | 'quick' | 'recipe' | 'sentence' | 'parsed'
export type ItemKind = 'food' | 'quick' | 'recipe' | 'line'
export type Confidence = 'high' | 'medium' | 'low'

/** Sums over items; a figure is null when an item does not state it (missing is not zero). */
export interface Totals {
  kcal: number | null
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
  fiber_g: number | null
  sugar_g: number | null
  /** tracked beside the macros, never inside them; null on a day without alcohol */
  ethanol_g: number | null
}

export interface MacroFigures {
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
}

// ------------------------------------------------------------------------------- meals

export interface MealItem {
  id: number
  meal_id: number
  kind: ItemKind
  /** '' for a quick add without a label (the screen words it) */
  name: string
  food_id: number | null
  recipe_id: number | null
  amount: number | null
  unit: string | null
  grams: number | null
  servings: number | null
  kcal: number
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
  fiber_g: number | null
  sugar_g: number | null
  ethanol_g: number | null
  basis: string | null
  confidence: Confidence | null
  /** a costed sentence (processing): the words of the sentence this item answers, verbatim */
  line: string | null
  /** what the costing assumed, in the user's language ("a piece ~45 g, not weighed") */
  assumption: string | null
  updated_at: string | null
}

export interface LoggedRecipe {
  id: number | null
  name: string | null
  servings: number | null
  version: number | null
  /** the per-serving figures frozen when it was logged */
  per_serving: Partial<Totals> | null
  current_version: number | null
  /** the recipe's per-serving kcal moved since this serving was logged */
  stale: boolean
  /** the recipe was retired or deleted */
  gone: boolean
}

export interface Meal {
  id: number
  client_id: string | null
  local_date: string
  /** HH:MM, when it was written (not necessarily eaten) */
  time: string | null
  /** what the user chose; never derived from the time; null = "No meal" */
  slot: MealSlot | null
  status: ParseStatus
  kind: MealKind
  /** verbatim for a typed sentence; a server-written description for a structured entry */
  sentence: string
  source: 'app' | 'ai' | 'manual' | 'import' | null
  note: string | null
  question: string | null
  /** all null while the meal waits to be processed */
  totals: Totals
  recipe: LoggedRecipe | null
  plan_entry_id: number | null
  plan_match: boolean | null
  /** empty while the meal waits */
  items: MealItem[]
  /** its pictures (the dish, a nutrition label), in order; absent on a row drawn before the server answered */
  photos?: PhotoView[]
  created_at: string | null
  updated_at: string | null
  /** client only: drawn before the server answered (mutations.ts) */
  optimistic?: boolean
  /** client only: kept in the outbox, not on the server yet ("waiting to be sent") */
  queued?: boolean
}

export interface DaySlot {
  slot: MealSlot | null
  logged: boolean
  /** the slot's costed meals; all null when none is costed */
  totals: Totals
  /** meals still waiting in this slot */
  unparsed: number
  /** a meal waits: kcal is a floor, printed "≥" */
  floor: boolean
  meal_ids: number[]
  meals: Meal[]
  /** client only: a meal was added or removed here and the sums wait for the server (never summed on the client) */
  optimistic?: boolean
}

// ------------------------------------------------------------------------------- the goal

export interface BmrBlock {
  kcal: number | null
  low: number | null
  high: number | null
  formula: 'mifflin_st_jeor'
  missing: string[]
}

export interface BaseEnergy {
  kcal: number | null
  /** 'athlete' = the user's own base_kcal (no range); 'estimate' = BMR x activity factor */
  source: 'athlete' | 'estimate'
  low: number | null
  high: number | null
  estimate_kcal: number | null
  estimate_low: number | null
  estimate_high: number | null
  activity_factor: number
  bmr: BmrBlock
}

export interface TrainingCredit {
  kcal: number | null
  gross_kcal?: number | null
  mode: 'same_day' | 'trailing_7' | 'none' | null
  pct?: number
  scale?: 'day' | 'trailing_7_mean' | 'none'
  days_with_training?: number
  activities?: number
  missing_energy?: number
  by_sport?: Record<string, number>
}

export interface GoalRow {
  id: number
  valid_from: string
  base_kcal: number | null
  activity_factor: number
  adjustment_kcal: number
  macro_mode: 'g_per_kg' | 'percent' | null
  protein_g_per_kg: number | null
  fat_g_per_kg: number | null
  protein_pct: number | null
  fat_pct: number | null
  carb_pct: number | null
  training_credit: 'same_day' | 'trailing_7' | 'none' | null
  training_credit_pct: number
  held_until: string | null
}

/** Goal caveat codes (Energy::dailyTarget plus the nutrition layer's own). */
export type GoalCaveat =
  | 'training_is_device_estimate'
  | 'training_netted'
  | 'training_missing_energy'
  | 'carbs_clamped'
  | 'base_is_estimate'
  | 'meals_not_costed'
  | 'alcohol_outside_macros'
  | 'future_training_unknown'
  | 'no_goal_row'

/** The goal's makings, for the "i". */
export interface DiaryGoal {
  kcal: number | null
  not_computable: 'no_base' | 'no_training' | null
  source: 'athlete' | 'estimate'
  is_future: boolean
  base: BaseEnergy
  training: TrainingCredit
  adjustment_kcal: number
  goal_row: GoalRow | null
  basis: { weight_kg: number | null; weight_source: 'profile' | null; height_cm: number | null; age: number | null; sex: string | null }
  caveats: GoalCaveat[]
}

/** Goal - Food + Exercise = Remaining (MyFitnessPal). */
export interface DiaryEnergy {
  /** the day before training: base + adjustment */
  goal_kcal: number | null
  goal_low: number | null
  goal_high: number | null
  goal_source: 'athlete' | 'estimate'
  /** training the goal credits (netted); null when the goal cannot be computed */
  exercise_kcal: number | null
  exercise_gross_kcal: number | null
  /** null = nothing logged (not 0) */
  food_kcal: number | null
  food_floor: boolean
  total_goal_kcal: number | null
  remaining_kcal: number | null
  /** a meal waits: remaining is an upper bound */
  remaining_floor: boolean
  /** food passed the goal: the same hue hatched, never red */
  over: boolean
  not_computable: 'no_base' | 'no_training' | null
}

export interface MacroLine {
  eaten: number | null
  goal: number | null
  remaining: number | null
  floor: boolean
  over: boolean
}

export interface DiaryMacros {
  mode: 'g_per_kg' | 'percent' | null
  /** 'no_macro_goal' when the goal row sets none; 'no_kcal' / 'no_weight' when it cannot be computed */
  reason: 'no_macro_goal' | 'no_kcal' | 'no_weight' | null
  percent_goal: { protein: number; carb: number; fat: number } | null
  protein_g: MacroLine
  carb_g: MacroLine
  fat_g: MacroLine
  clamped_kcal?: number
  per_kg?: { protein: number; fat: number; weight_kg: number }
}

export interface DiaryWeekDay {
  date: string
  is_today: boolean
  is_future: boolean
  logged: boolean
  kcal: number | null
  floor: boolean
  unparsed: number
  goal_kcal: number | null
  over: boolean
}

export interface EnergyFreshness {
  last_sync_at: string | null
  last_activity_date: string | null
  activities_missing_energy: number
  stale: boolean
  reason: 'activities_missing_energy' | null
}

export type DiaryCaveat = GoalCaveat | 'nothing_logged' | 'macro_not_stated'

export interface DiaryPayload {
  date: string
  today: string
  is_today: boolean
  is_future: boolean
  timezone: string
  week_start: string
  prev_date: string
  next_date: string
  logged: boolean
  energy: DiaryEnergy
  macros: DiaryMacros
  goal: DiaryGoal
  /** null when nothing is logged */
  totals: Totals | null
  unparsed: number
  pending_ids: number[]
  needs_input_ids: number[]
  /** the four slots in the day's order, plus `slot: null` when a meal has none */
  slots: DaySlot[]
  week: { start: string; end: string; days: DiaryWeekDay[] }
  freshness: EnergyFreshness
  caveats: DiaryCaveat[]
}

// ------------------------------------------------------------------------------- foods

export interface Per100g {
  kcal: number | null
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
  saturated_fat_g: number | null
  fiber_g: number | null
  sugar_g: number | null
  salt_g: number | null
  ethanol_g: number | null
}

export interface FoodPortion {
  id: number
  unit: string
  grams: number
  source: FoodSource | null
  own: boolean
  note: string | null
}

export interface LastServing {
  date: string
  slot: MealSlot | null
  amount: number | null
  unit: string | null
  grams: number | null
  kcal: number | null
}

/** An open dataset a shared food came from. */
export type FoodDataset = 'usda_fdc' | 'off'

/** Where a food came from, when it came from an open dataset (a shared row, or one's copy of one). */
export interface FoodProvenance {
  dataset: FoodDataset
  /** the FDC id, the barcode */
  external_id: string
  /** the release or dump date the row was read from */
  version: string | null
  licence: string | null
  attribution: string | null
  /** the record's page in the dataset */
  url: string | null
  /** the dataset no longer has it (it stays because someone uses it) */
  withdrawn: boolean
}

export interface FoodRow {
  id: number
  key: string
  name: string
  /** a short English name (catalogue rows) */
  name_en: string | null
  /** the dataset's own name, verbatim */
  name_original: string | null
  /** language of `name`: sr | en | null (not stated) */
  language: string | null
  brand: string | null
  barcode: string | null
  /** false = the shared catalogue (read-only; editing makes one's own copy) */
  own: boolean
  provenance: FoodProvenance | null
  /** one's own copy: the shared food it was made from */
  copied_from_id: number | null
  source: FoodSource | null
  source_rank: number | null
  source_note: string | null
  per_100g: Per100g
  portions: FoodPortion[]
  /** the portion to count it in (strongest non-mass one), or null */
  countable: FoodPortion | null
  aliases: string[]
  favourite: boolean
  energy_check: { stated_kcal: number; implied_kcal: number; off_by_pct: number } | null
  archived: boolean
  uses_90d: number
  /** the last serving logged (in the asked slot when there is one) */
  last_used: LastServing | null
  created_at: string | null
  updated_at: string | null
}

/** One of a food's latest servings (newest first): where it was used, as logged then. */
export interface FoodUse {
  meal_id: number
  date: string
  slot: MealSlot | null
  amount: number | null
  unit: string | null
  grams: number | null
  /** frozen when logged */
  kcal: number | null
}

export interface FoodDetail extends FoodRow {
  recipes: Array<{ id: number; name: string }>
  client_id: string | null
  /** a shared food: one's own copy of it, when one was made */
  own_copy_id: number | null
  /** the latest five servings, newest first */
  recent_uses: FoodUse[]
}

export interface ActiveFilter {
  key: string
  value: unknown
}

export interface FoodsPayload {
  count: number
  total: number
  offset: number
  limit: number
  has_more: boolean
  sort: FoodSort
  sorts: FoodSort[]
  filters: { active: ActiveFilter[]; unreadable: string[] }
  /** pantry: one's own foods and the catalogue rows one uses (the default without q); all: the whole catalogue (the default with q) */
  scope: FoodScope
  pantry: { foods: number; own: number; catalogue: number }
  foods: FoodRow[]
}

export type FoodScope = 'pantry' | 'all'

/** GET foods/barcode/{code}: own foods first, then the catalogue (404 not_found when nothing has it) */
export interface BarcodePayload {
  barcode: string
  match: 'own' | 'catalogue'
  food: FoodRow
  others: FoodRow[]
}

export type FoodSort = 'name' | 'recent' | 'uses' | 'kcal'

export interface FoodSearchPayload {
  q: string
  folded: string
  slot?: MealSlot | null
  count: number
  foods: FoodRow[]
  recipes: RecipeView[]
}

export interface FoodSuggestionsPayload {
  slot: MealSlot | null
  recent: FoodRow[]
  frequent: FoodRow[]
  favourites: FoodRow[]
  recipes: RecipeView[]
  window: { recent_from: string; frequent_from: string; to: string }
}

/** A weaker source's write that was not applied (it is never dropped silently). */
export interface RefusedWrite {
  field: string
  reason: 'weaker_source'
  current_source: FoodSource | null
}

// ------------------------------------------------------------------------------- recipes

export interface RecipeItem {
  id: number
  position: number
  line: string
  name: string | null
  food_id: number | null
  qty: number | null
  unit: string | null
  grams: number | null
  kcal: number | null
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
  fiber_g: number | null
  sugar_g: number | null
  ethanol_g: number | null
  basis: string | null
  confidence: Confidence | null
}

export type MassBasis =
  | { code: 'no_servings' }
  | { code: 'cooked'; cooked_g: number; servings: number; serving_g: number | null }
  | { code: 'raw'; raw_g: number; servings: number; raw_serving_g: number | null }
  | { code: 'unknown' }

export type RecipeCaveat = 'no_servings' | 'lines_not_costed' | 'waiting_for_answer' | 'needs_input' | 'serving_mass_unknown' | 'low_confidence_line'

export interface RecipeView {
  id: number
  key: string
  name: string
  sentence: string
  servings: number | null
  cooked_g: number | null
  note: string | null
  status: ParseStatus
  version: number
  archived: boolean
  lines: number
  lines_costed: number
  unresolved: Array<Record<string, unknown>>
  /** only for a fully costed recipe */
  totals: Totals | null
  /** what the costed lines add up to when some are not: a floor, never a total */
  lower_bound: Totals | null
  /** exact: the costed total over servings */
  per_serving: Totals | null
  /** only once the cooked dish was weighed */
  per_100g: { kcal: number | null; protein_g: number | null; carb_g: number | null; fat_g: number | null } | null
  raw_g: number | null
  serving_g: number | null
  raw_serving_g: number | null
  mass_basis: MassBasis
  confidence: Confidence | null
  caveats: RecipeCaveat[]
  /** a serving can be logged without inventing anything */
  loggable: boolean
  /** on the wish list for next week (the heart) */
  wished: boolean
  created_at: string | null
  updated_at: string | null
  /** in lists and the detail */
  uses?: number
  last_logged?: string | null
  /** the detail only */
  items?: RecipeItem[]
  client_id?: string | null
}

export interface RecipesPayload {
  count: number
  loggable: number
  archived: boolean
  q: string
  recipes: RecipeView[]
}

// ------------------------------------------------------------------------------- stats

export interface StatsDay {
  date: string
  logged: boolean
  kcal: number | null
  floor: boolean
  unparsed: number
  in_progress: boolean
  /** whole, costed and over: the only days in a mean or the balance */
  complete: boolean
  goal_kcal: number | null
  goal_low: number | null
  goal_high: number | null
  goal_source: 'athlete' | 'estimate'
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
  ethanol_g: number | null
  macro_goals: MacroFigures | null
}

export interface StatsWeek {
  start: string
  end: string
  days: number
  days_logged: number
  days_complete: number
  partial: boolean
  kcal_mean: number | null
  goal_mean: number | null
  balance_mean_kcal: number | null
  weight_mean_kg: number | null
  weights: number
}

export interface StatsBalance {
  days: number
  days_logged: number
  days_not_logged: number
  days_partial: number
  days_in_progress: number
  days_compared: number
  target_kcal: number | null
  target_low_kcal: number | null
  target_high_kcal: number | null
  target_range_source: 'athlete' | 'estimate' | 'mixed' | null
  intake_kcal: number | null
  balance_kcal: number | null
  balance_low_kcal: number | null
  balance_high_kcal: number | null
  mean_intake_kcal: number | null
  mean_target_kcal: number | null
  mass_equivalent_kg: number | null
  kcal_per_kg: number
}

export interface MacroShares {
  days: number
  /** null for a macro one compared day does not state */
  intake: MacroFigures & { ethanol_g: number | null; percent: Record<string, number> | null }
  target: MacroFigures & { percent: Record<string, number> | null }
  /** the same over the compared days that state all three macros (`days_left_out` the others) */
  stated: {
    days: number
    days_left_out: number
    kcal: number | null
    intake: MacroFigures & { ethanol_g: number | null; percent: Record<string, number> | null }
    target: MacroFigures & { percent: Record<string, number> | null }
  }
  basis: 'atwater_macro_energy'
}

export interface WeightPoint {
  date: string
  kg: number
  source: 'journal' | 'checkin'
}

export interface StatsWeight {
  points: WeightPoint[]
  /** one row per day; kg null where no weight was measured in the 7 days up to it (a gap) */
  rolling: Array<{ date: string; kg: number | null; n: number }>
  rolling_days: number
  n: number
  first: WeightPoint | null
  last: WeightPoint | null
  change_kg: number | null
}

export type StatsCaveat =
  | 'unlogged_days_left_out'
  | 'partial_days_left_out'
  | 'today_in_progress'
  | 'goal_is_estimate'
  | 'few_weights'
  | 'kcal_per_kg_is_a_convention'

export interface NutritionStatsPayload {
  window: { start: string; end: string; days: number; range: string; unreadable: string[]; clamped_to_first_meal: boolean; first_meal: string | null }
  window_unavailable: boolean
  days: StatsDay[]
  weeks: StatsWeek[]
  balance: StatsBalance
  macro_shares: MacroShares
  weight: StatsWeight
  caveats: StatsCaveat[]
}

// ------------------------------------------------------------------------------- meal plan

export type PlanStatus = 'eaten' | 'swapped' | 'skipped' | 'open' | 'unlogged'
export type PlanSourceKind = 'cook' | 'staple' | 'recipe' | 'out' | 'free'

export interface PlanEntry {
  id: number
  entry_key: string
  client_id: string | null
  date: string
  slot: MealSlot
  n: number
  title: string
  info: string | null
  sentence: string | null
  source: { kind: PlanSourceKind; key: string | null; name: string | null; cooking_id: number | null; staple_id: number | null; recipe_id: number | null }
  servings: number
  frozen: boolean
  time: string | null
  drinks: number | null
  /** null with a dash: the author declined to cost it */
  kcal: number | null
  /** a range has no point value */
  kcal_range: [number, number] | null
  kcal_estimate: boolean
  macros: MacroFigures | null
  macros_basis: 'recipe' | 'pantry' | null
  unresolved: Array<{ line: string; reason: string }>
  /** "2 of 4" of its cooking */
  portion: { n: number; of: number } | null
  status: PlanStatus
  /** swapped without a link: another meal was logged in that slot on a day that is over */
  inferred: boolean
  skipped_at: string | null
  meal_ids: number[]
  /** the version a PATCH is made against (409 when stale) */
  updated_at: string | null
}

export interface PlanSlotBlock {
  slot: MealSlot | null
  planned: { kcal: number | null; kcal_range: [number, number] | null; macros: MacroFigures | null; macros_missing: number; entries: number[] } | null
  eaten: { kcal: number | null; macros: MacroFigures | null; pending: number; meals: number[] } | null
  /** only when both sides are whole numbers */
  delta: { kcal: number; macros: MacroFigures | null } | null
  delta_kcal_range: [number, number] | null
}

export interface PlanDay {
  date: string
  is_today: boolean
  is_past: boolean
  is_future: boolean
  context: string | null
  training: Array<{ id: number; sport_type: string; name: string | null; calories: number | null; moving_time_s: number | null; distance_m: number | null }>
  /** null on a day still ahead */
  goal_kcal: number | null
  goal_low: number | null
  goal_high: number | null
  goal_note: 'future_base_only' | 'no_base' | 'no_training' | null
  /** the day without training (base + adjustment) */
  base_kcal: number | null
  macro_targets: MacroFigures | null
  logged: boolean
  eaten_kcal: number | null
  eaten_floor: boolean
  eaten_macros: MacroFigures | null
  unparsed: number
  planned_kcal: number | null
  planned_kcal_partial: boolean
  planned_kcal_range: [number, number] | null
  planned_macros: MacroFigures | null
  planned_macros_missing: number
  next_entry: number | null
  entries: PlanEntry[]
  slots: PlanSlotBlock[]
  meals: Meal[]
  drinks_planned: number | null
}

export interface PlanCooking {
  id: number
  key: string
  name: string
  date: string
  servings: number
  fridge_days: number | null
  fridge_until: string | null
  recipe: { id: number | null; key: string | null; name: string | null; per_serving?: Totals | null } | null
  labels: string[]
  portions: Array<{ entry_id: number; date: string; slot: MealSlot; servings: number; frozen: boolean; status: PlanStatus; n: number; of: number }>
  allocated: number
  unallocated: number
  warnings: Array<{ code: 'before_cooking' | 'past_fridge_days' | 'over_allocated'; entry_id?: number; fridge_until?: string; allocated?: number; servings?: number }>
}

export interface PlanStaple {
  id: number
  key: string
  name: string
  sentence: string | null
  kcal: number | null
  kcal_range: [number, number] | null
  kcal_estimate: boolean
  macros: MacroFigures | null
  unresolved: Array<{ line: string; reason: string }>
}

export interface Wish {
  id: number
  client_id: string | null
  text: string
  servings: number
  recipe: { id: number; name: string | null } | null
  kcal: number | null
  macros: MacroFigures | null
  basis: 'recipe' | 'pantry' | null
  /** why it could not be costed: recipe_missing | recipe_not_costed | no_food | no_unit | no_quantity */
  unresolved: Array<{ line: string; reason: string }>
  used_in_week: string | null
  created_at: string | null
}

export type PlanCaveat =
  | 'no_plan'
  | 'plan_lines_unread'
  | 'range_counts_midpoint'
  | 'planned_kcal_floor'
  | 'planned_macros_partial'
  | 'meals_without_slot'
  | 'future_goal_unknown'
  | 'unlogged_is_not_missed'
  | 'swap_inferred'
  | 'wishes_uncosted'

export interface MealPlanPayload {
  today: string
  date: string
  week_start: string
  week_end: string
  prev_week: string
  next_week: string
  is_current_week: boolean
  /** false: the week is the plain food log (never an error) */
  has_plan: boolean
  plan: {
    id: number
    title: string | null
    lede: string | null
    status: 'active' | null
    /** where the week came from: file = an imported plan file (provenance only) */
    source: 'file' | 'app'
    sections: Array<{ title: string | null; md: string }>
    parse_errors: number
    parse_warnings: number
    updated_at: string | null
  } | null
  slots: MealSlot[]
  days: PlanDay[]
  cookings: PlanCooking[]
  staples: PlanStaple[]
  /** counts only - never a percentage */
  counts: Record<PlanStatus, number>
  drinks_planned: number | null
  notes: Array<{ id: number; text: string; used_in_week: string | null; created_at: string | null }>
  wishes: Wish[]
  freshness: EnergyFreshness
  caveats: PlanCaveat[]
}

// ------------------------------------------------------------------------------- shopping

export interface ShoppingItem {
  id: number
  client_id: string | null
  source: 'plan' | 'manual'
  name: string
  food_id: number | null
  quantity: number | null
  unit: string | null
  grams: number | null
  /** counted in the food's portion where the pantry knows one ("≈ 6 kom") */
  portions: { unit: string; count: number; grams_each: number } | null
  /** the dishes that need it */
  for: string[]
  note: string | null
  checked: boolean
  checked_at: string | null
  updated_at: string | null
}

export interface ShoppingGroup {
  /** cook:<id> | recipe:<id> | staple:<id> | shared | free | other | manual */
  key: string
  kind: 'cook' | 'recipe' | 'staple' | 'shared' | 'free' | 'other' | 'manual'
  /** the dish's name; null for shared/free/other/manual (the screen words those) */
  label: string | null
  items: ShoppingItem[]
}

export interface ShoppingPayload {
  week_start: string
  week_end: string
  prev_week: string
  next_week: string
  has_plan: boolean
  plan_id: number | null
  generated: boolean
  /** the plan changed since the list was made: offer "Refresh" (regenerate) */
  stale: boolean
  counts: { items: number; checked: number; open: number }
  groups: ShoppingGroup[]
  caveats: Array<'no_plan' | 'lines_without_quantity'>
}

// ------------------------------------------------------------------------------- writes

/** Every create carries a client_id (uuid) so the outbox can repeat it safely. */
interface CreateBase {
  client_id: string
}

/** What every meal create may carry: the day, slot, time, a note and photos already uploaded. */
interface MealCreateBase extends CreateBase {
  date?: string
  slot?: MealSlot | null
  time?: string
  note?: string
  /** uploaded photos to attach (at most 6; POST /photos first); the kind given here is the one kept */
  photos?: PhotoRef[]
}

export type AddMealBody =
  | (MealCreateBase & { kind: 'food'; food_id: number; amount: number; unit?: string; portion_id?: number })
  | (MealCreateBase & { kind: 'quick'; kcal: number; protein_g?: number | null; carb_g?: number | null; fat_g?: number | null; label?: string })
  | (MealCreateBase & { kind: 'recipe'; recipe_id: number; servings?: number; grams?: number })
  /** the sentence may be '' when photos are given (a photo of the plate, a label and "half of this") */
  | (MealCreateBase & { kind: 'sentence'; sentence: string })

// ------------------------------------------------------------------------------- photos

/** What a picture is of: the dish (portions are judged from it) or a nutrition label (its figures are read). */
export type PhotoKind = 'meal' | 'food_label' | 'recipe' | 'strength'

/** A stored picture. The URLs are same-origin paths behind the session. */
export interface PhotoView {
  id: number
  kind: PhotoKind
  mime: string
  bytes: number | null
  width: number | null
  height: number | null
  position: number
  taken_on: string | null
  attached: boolean
  /** the picture: GET /api/v1/photos/{id} */
  url: string
  /** a small copy for a square (the same bytes until the server makes thumbnails) */
  thumb_url: string
  created_at: string | null
}

/** A photo named in a meal create or attach: its id and, when set here, its kind. */
export interface PhotoRef {
  id: number
  kind?: 'meal' | 'food_label'
}

/** POST /photos: 201 a new one, 200 `deduped` (the same bytes were uploaded and are still unattached). */
export interface PhotoUploadResult {
  photo: PhotoView
  deduped: boolean
}

/** PATCH / DELETE /photos/{id}: the meal and its day when the photo is on a meal. */
export interface PhotoWriteResult {
  photo?: PhotoView
  deleted?: number
  meal: Meal | null
  day: DiaryPayload | null
}

/** POST /nutrition/meals/{id}/photos */
export interface MealPhotosResult {
  meal: Meal
  day: DiaryPayload
}

export interface MealWriteResult {
  meal: Meal
  day: DiaryPayload
  replayed: boolean
}

/** Only the fields that changed; `updated_at` = the row's version this edit was made against (409 when stale). */
export interface MealPatch {
  slot?: MealSlot | null
  time?: string | null
  local_date?: string
  note?: string | null
  updated_at?: string
}

export interface MealItemPatch {
  amount?: number
  unit?: string
  portion_id?: number
  servings?: number
  /** a recipe serving by weight (its servings follow from the serving's mass) */
  grams?: number
  kcal?: number
  protein_g?: number | null
  carb_g?: number | null
  fat_g?: number | null
  name?: string
  updated_at?: string
}

export interface CopySlotBody extends CreateBase {
  from_date: string
  /** a slot, null = "No meal", 'all' = the whole day (slots kept) */
  from_slot: MealSlot | null | 'all'
  to_date?: string
  to_slot?: MealSlot | null
  /** only these items of the slot (a costed meal's; an id not there is a 422 and nothing is copied) */
  item_ids?: number[]
}

export interface FoodBody {
  client_id?: string
  name?: string
  brand?: string | null
  barcode?: string | null
  /** 'athlete' by default (the user typed it) */
  source?: FoodSource
  source_note?: string | null
  aliases?: string[]
  kcal?: number | null
  protein_g?: number | null
  carb_g?: number | null
  fat_g?: number | null
  saturated_fat_g?: number | null
  fiber_g?: number | null
  sugar_g?: number | null
  salt_g?: number | null
  ethanol_g?: number | null
  /** merged by unit; grams null removes one's own portion */
  portions?: Array<{ unit: string; grams: number | null; source?: FoodSource; note?: string | null }>
  updated_at?: string
}

export interface FoodWriteResult {
  food: FoodDetail
  refused: RefusedWrite[]
  replayed?: boolean
}

export interface RecipeBody {
  client_id?: string
  name?: string
  servings?: number
  cooked_g?: number | null
  note?: string | null
  archived?: boolean
  /** replaces the ingredient list: each a pantry food in grams, or an amount in a unit the pantry knows */
  items?: Array<{ id?: number; food_id: number; grams?: number; amount?: number; unit?: string; line?: string }>
  updated_at?: string
}

export interface PlanEntryBody extends CreateBase {
  date: string
  slot: MealSlot
  recipe_id?: number
  sentence?: string
  title?: string
  servings?: number
  time?: string
}

export interface WishBody extends CreateBase {
  text?: string
  recipe_id?: number
  servings?: number
}

export interface ShoppingItemBody extends CreateBase {
  week?: string
  name: string
  quantity?: number | null
  unit?: string | null
  food_id?: number | null
  note?: string | null
}

export interface ShoppingItemPatch {
  checked?: boolean
  name?: string
  quantity?: number | null
  unit?: string | null
  note?: string | null
  updated_at?: string
}
