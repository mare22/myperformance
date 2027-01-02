import type { IconName } from './icons'

/**
 * The theme's vocabulary as types: every wrapper prop that maps to a `data-*` attribute takes one of
 * these (theme/src/tokens.css §4). A value that is not here does not exist in
 * the theme - add the variant there first.
 */

/** Metric families: one light per metric, the same on every screen (chart line, icon tile, number). */
export type MetricTone =
  | 'volume'
  | 'pace'
  | 'hr'
  | 'climb'
  | 'time'
  | 'fitness'
  | 'fatigue'
  | 'form'
  | 'prediction'
  | 'recovery'
  | 'kcal'
  | 'weight'
  | 'strength'
  | 'protein'
  | 'carbs'
  | 'fat'
  | 'coach'

export type ZoneTone = 'zone-1' | 'zone-2' | 'zone-3' | 'zone-4' | 'zone-5'
export type SportTone = 'run' | 'ride' | 'hike' | 'walk' | 'other' | 'strength'
export type StatusTone = 'ok' | 'watch' | 'info'
export type DirectionTone = 'better' | 'worse' | 'neutral'
export type MedalTone = 'gold' | 'silver' | 'bronze'

/** Every `data-tone` the theme defines. */
export type Tone = 'accent' | MetricTone | ZoneTone | SportTone | StatusTone | DirectionTone | MedalTone | 'danger'

export type Direction = 'up' | 'down' | 'flat'

/** An ARIA state that must say "false" too (aria-pressed, aria-selected, aria-expanded). */
export function bool(value: boolean | undefined | null): 'true' | 'false' {
  return value ? 'true' : 'false'
}

/** `true` -> the bare attribute (`data-block=""`), anything falsy -> no attribute at all. */
export function flag(value: boolean | undefined): '' | undefined {
  return value ? '' : undefined
}

/** One suggestion of `MpSearch`. */
export interface SearchItem {
  id: string | number
  name: string
  /** caption: serving, sport, date */
  meta?: string
  /** trailing number, already formatted (e.g. "124") */
  value?: string
  unit?: string
  icon?: IconName
  tone?: Tone
  recent?: boolean
  /** group header the item sits under ("Recent") - items of a group must be adjacent */
  group?: string
}

/** One set of an exercise, a line of `MpExerciseSets`: texts as they are shown or being typed; null = not logged. */
export interface ExerciseSet {
  /** identity of the line while sets are added and removed; without it the position */
  key?: string | number
  /** what was counted: "10", "0:45", "40" */
  count: string | null
  weight: string | null
  /** the record of the day: a medal beside the number (reading only) */
  record?: boolean
  /** the field that cannot be saved as it stands */
  invalid?: 'count' | 'weight'
}

/** An icon that exists in both weights the tab bar and the sidebar draw (regular at rest, bold when current). */
type WeightBase<T, W extends string> = T extends `${W}-${infer B}` ? B : never
export type NavIcon = Extract<WeightBase<IconName, 'regular'>, WeightBase<IconName, 'bold'>>

/** One destination of the tab bar / sidebar. */
export interface NavItem {
  to: import('vue-router').RouteLocationRaw
  label: string
  icon: NavIcon
  /** aria-current="page" */
  current?: boolean
  /** desktop keyboard shortcut shown in the sidebar */
  kbd?: string
}

/** A secondary destination under the sidebar's group label ("More"): one regular icon. */
export interface NavLink {
  to: import('vue-router').RouteLocationRaw
  label: string
  icon: IconName
  current?: boolean
}

/** The pieces of an `MpDelta`, for wrappers that carry one (KPI tile, readiness tile, bignum). */
export interface DeltaProps {
  base: string
  dir?: Direction
  tone?: 'better' | 'worse' | 'neutral'
  value?: string
  change?: number | null
  better?: import('../../lib/format').Better
  format?: (abs: number) => string
  baseParent?: boolean
}

/** One column of `MpTable`. */
export interface TableColumn<R> {
  key: string
  label: string
  /** right-aligned, display font, tabular */
  num?: boolean
  /** the first cell of a collapsed card (`data-role="title"`) */
  title?: boolean
  sortable?: boolean
  /** the cell's text (already formatted); null = the dash. Default: String(row[key]) */
  format?: (row: R) => string | null
  unit?: string
  /** colours the value (a zone colour on a heart-rate cell) */
  tone?: (row: R) => Tone | undefined
  /** `previous` (the Hevy-style column, text-3) or `muted` (dates) */
  variant?: 'previous' | 'muted'
  /** a caption line under the cell's text (`.mp-table__sub`): fold a column away in a narrow card */
  sub?: (row: R) => string | undefined
  /** a mini bar 0-1 under the value (`.mp-table__bar`) */
  bar?: (row: R) => { value: number; tone?: Tone } | undefined
}

export interface TableSort {
  key: string
  dir: 'ascending' | 'descending'
}

/** One day of `MpDaybars`. */
export interface DayBar {
  key: string
  /** a whole number on the scale; null = nothing recorded that day, which is not a 0 */
  value: number | null
  /** under the slot, already formatted ("4."); leave it out to label only some days */
  label?: string
  /** a day still to be written (drawn only while it has no value) */
  pending?: boolean
}

/** One day of `MpWeekstrip`. */
export interface WeekDay {
  key: string
  /** "Mon" */
  name: string
  state?: 'done' | 'gym' | 'today' | 'planned' | 'rest' | 'missed' | 'moved' | 'skipped' | 'unknown'
  /** inside the dot: an icon (done = check, gym = barbell, moved = arrow) or a short text (planned km) */
  dotIcon?: IconName
  dotText?: string
  /** under the dot: km or minutes, already formatted; null = the dash */
  value?: string | null
  selected?: boolean
}

/** A route drawn as a normalised shape (not a map): SVG path data in its own viewBox. */
export interface RouteShape {
  /** path data, e.g. from the API's `shape` */
  d: string
  /** default "0 0 200 120" (feed card) */
  viewBox?: string
  start?: [number, number]
  end?: [number, number]
}

/** One item of `MpMeal` (values already formatted; kcal null = the dash). */
export interface MealItemProps {
  key: string | number
  name: string
  serving?: string
  kcal: string | null
  macros?: { p: string; c: string; f: string }
  state?: 'pending' | 'planned' | 'skipped' | 'queued'
  action?: string
  to?: import('vue-router').RouteLocationRaw
  /** the row is a button (opens an edit sheet): MpMeal emits `select` with its key */
  select?: boolean
  /** accessible name of a selectable row ("Edit: Rolled oats") */
  label?: string
  /** the action button's look: a planned item's is soft; "Process" on a waiting sentence is soft in the coach's tone */
  actionTone?: Tone
  actionIcon?: import('./icons').IconName
  actionLoading?: boolean
  /** just arrived (costed by the coach, or copied here): the row glows once */
  fresh?: boolean
  /** swiped left, the row shows "Copy" (MpMeal emits `copy` with its key) */
  copyable?: boolean
  /** swiped left, the row shows "Delete" (MpMeal emits `remove` with its key) */
  removable?: boolean
}

/** One tool call of a coach answer in `MpToolChips` (label already in words). */
export interface ToolChip {
  key: string | number
  /** "Reading your sessions…" while it runs, "Sessions" once done */
  label: string
  state: 'running' | 'ok' | 'error' | 'refused'
  /** how long it took, formatted ("0.2 s"), or a short word on an error */
  meta?: string
}

/** One change of an `MpProposal` (values already formatted). */
export interface ProposalChange {
  key: string | number
  /** the operation in words ("Move") */
  op: string
  /** what it is about, unchanged ("Sat 13 Jun · Long") */
  subject?: string
  /** the value that goes away (struck through) */
  from?: string
  /** the value it becomes */
  to?: string
  /** why it no longer applies (the plan moved since) */
  problem?: string
}

/** One square of `MpPhotos`. */
export interface PhotoTile {
  key: string | number
  /** the picture (a thumbnail URL, or an object URL while it is still on the device) */
  src: string
  /** `food_label` draws the label mark (a nutrition label: its figures are read) */
  kind?: string
  /** on its way up (`progress` 0-1), or it did not get there (the square sends it again) */
  state?: 'uploading' | 'failed'
  progress?: number
}

/** One picture of `MpPhotoViewer`. */
export interface ViewerPhoto {
  key: string | number
  src: string
  /** what a screen reader says for it ("Photo 2 of 3: nutrition label") */
  alt: string
  /** the line in the bar (the kind, the meal) */
  caption?: string
  kind?: string
}

/** One part of `MpWorkout`, already on the plot's scale. */
export interface WorkoutPart {
  /** Minutes: the bar's width (the shortest of a range). */
  share: number
  /** The hatched rest of a range ("110–120 min" = 110 + 10). */
  rangeShare?: number
  /** The target on the plot's scale, 0-1. */
  progress: number
  tone: ZoneTone
  /** A length the plan does not state (dashed). */
  open?: boolean
  label: string
}
/** A pill under `MpWorkout`: the chosen part's time, zone, speed, grade. */
export interface WorkoutTarget {
  tone?: Tone
  icon: IconName
  main: string
  small?: string | null
}

/** How old a muscle's last work is: the tone, half of it, grey. The API decides which (its `state`). */
export type MuscleFade = 'fresh' | 'fading' | 'stale'

/** One cell of `MpMuscles`: a ring and a name. */
export interface MuscleRing {
  key: string
  name: string
  /** the arc, 0-1 (how hard the muscle worked); null = never trained, the dash */
  value: number | null
  /** the days since, already formatted */
  display?: string
  fade?: MuscleFade
  /** the whole reading for assistive technology ("Quadriceps, 2 days ago, hard sets: 8") */
  label: string
}

/** One row of `MpMuscleList`. `sets` and `days` are formatted; null = never trained, a dash each. */
export interface MuscleRow {
  key: string
  name: string
  pinned: boolean
  sets: string | null
  days: string | null
  /** the meter, 0-1 */
  progress?: number | null
  fade?: MuscleFade
  /** the star's accessible name ("Quadriceps on the page") */
  starLabel: string
  /** the whole reading of the row, said for its name button */
  label?: string
}

/** A group of `MpMuscleList` ("Legs") with its rows. */
export interface MuscleGroup {
  key: string
  title: string
  rows: ReadonlyArray<MuscleRow>
}

/** One tile of `MpSetTiles`: the value formatted (null = the dash), what it was done for under it. */
export interface SetTile {
  value: string | null
  unit?: string
  sub?: string
  /** `top`: the heaviest set of the session; `warmup`: a set that does not count */
  state?: 'top' | 'warmup'
}
