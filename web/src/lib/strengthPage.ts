/**
 * The Strength page's rules that need no screen: how a search reads a name, which list an exercise
 * belongs to, what a chart's range holds and which point of it is the best real set, how a row
 * says its age, what a set is counted in, and what a star tap makes of the pinned muscles.
 * Pure: "today", every bound and every word are handed in (the bounds come from the API), and
 * nothing here formats a number.
 */

import type { IsoDate, LiftSet, LiftUnit, Muscle, MuscleRow, OverviewExercise, ProgressPoint } from '../api/strength/types'

// ------------------------------------------------------------------------------- search

/**
 * A name as a search compares it: lower case, "đ" written "dj", every other diacritic dropped,
 * anything that is neither a letter nor a digit read as a space ("Čučanj" and "cucanj" are one
 * word, "Farmer's Walk" is "farmer s walk").
 */
export function foldText(text: string): string {
  return text
    .toLowerCase()
    .replace(/đ/g, 'dj')
    .normalize('NFD')
    .replace(/\p{M}+/gu, '')
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim()
}

/**
 * What a row is found by: each of its names folded, one per line. A name with "đ" is kept in
 * both spellings people type without the letter ("ledja" and "leda" both find "leđa").
 */
export function searchKey(names: ReadonlyArray<string | null | undefined>): string {
  const lines: string[] = []
  for (const name of names) {
    if (!name) continue
    lines.push(foldText(name))
    if (/đ/i.test(name)) lines.push(foldText(name.replace(/đ/gi, 'd')))
  }
  return lines.filter(Boolean).join('\n')
}

/** Every word of the query is somewhere in the key; an empty query finds nothing. */
export function matchesSearch(key: string, query: string): boolean {
  const words = foldText(query).split(' ').filter(Boolean)
  return words.length > 0 && words.every((word) => key.includes(word))
}

type Named = Pick<OverviewExercise, 'name' | 'name_sr' | 'aliases' | 'primary_muscles' | 'secondary_muscles'>

/**
 * The exercises a search finds, in the order they came in: by the English name, the Serbian
 * gloss, the user's own words for it, and the names of its muscles as the screen prints them.
 */
export function searchExercises<T extends Named>(exercises: ReadonlyArray<T>, query: string, muscleName: (muscle: Muscle) => string): T[] {
  if (!foldText(query)) return []
  return exercises.filter((e) => matchesSearch(searchKey([e.name, e.name_sr, ...e.aliases, ...e.primary_muscles.map(muscleName), ...e.secondary_muscles.map(muscleName)]), query))
}

// ------------------------------------------------------------------------------- the lists

export interface PageLists<T> {
  /** the last session's exercises, in the order they were done */
  last: T[]
  /** the other regular ones, in the order they came in (the most recently trained first) */
  regular: T[]
  /** the rest: what the closed row at the end of the list opens */
  other: T[]
}

/** The page's three lists. An exercise is in one of them only; an id the list does not hold is skipped. */
export function pageLists<T extends Pick<OverviewExercise, 'user_exercise_id' | 'regular'>>(exercises: ReadonlyArray<T>, lastIds: ReadonlyArray<number>): PageLists<T> {
  const byId = new Map(exercises.map((e) => [e.user_exercise_id, e]))
  const last: T[] = []
  const seen = new Set<number>()
  for (const id of lastIds) {
    const row = byId.get(id)
    if (!row || seen.has(id)) continue
    seen.add(id)
    last.push(row)
  }
  const rest = exercises.filter((e) => !seen.has(e.user_exercise_id))
  return { last, regular: rest.filter((e) => e.regular), other: rest.filter((e) => !e.regular) }
}

/** A muscle's exercises: the ones it is a primary muscle of, then the ones it only helps in. */
export function muscleLists<T extends Pick<OverviewExercise, 'primary_muscles' | 'secondary_muscles'>>(exercises: ReadonlyArray<T>, muscle: Muscle): { primary: T[]; secondary: T[] } {
  const primary = exercises.filter((e) => e.primary_muscles.includes(muscle))
  const secondary = exercises.filter((e) => !e.primary_muscles.includes(muscle) && e.secondary_muscles.includes(muscle))
  return { primary, secondary }
}

// ------------------------------------------------------------------------------- muscles

/** A ring's arc and a meter's fill: the hard sets against what fills it; null = never trained. */
export function arcOf(hardSets: number | null, fullSets: number): number | null {
  if (hardSets === null) return null
  return fullSets > 0 ? Math.min(1, Math.max(0, hardSets / fullSets)) : 1
}

/**
 * The pinned muscles after a star tap, in the page's order. Null when the tap changes nothing:
 * the muscle is already so, or one more would be over `max`. Before the user has chosen, the
 * pinned ones are the page's own five, so the first tap starts from what is on screen.
 */
export function pinsAfter(muscles: ReadonlyArray<Pick<MuscleRow, 'muscle' | 'pinned'>>, muscle: Muscle, pinned: boolean, max: number): Muscle[] | null {
  const row = muscles.find((m) => m.muscle === muscle)
  if (!row || row.pinned === pinned) return null
  if (pinned && muscles.filter((m) => m.pinned).length >= max) return null
  return muscles.filter((m) => (m.muscle === muscle ? pinned : m.pinned)).map((m) => m.muscle)
}

// ------------------------------------------------------------------------------- a row's age

export interface AgeWords {
  today: string
  yesterday: string
  days: (days: number) => string
  date: (day: IsoDate) => string
}

/** How long ago a row was trained: in days up to `dateAfterDays`, its date after that. */
export function ageText(days: number, lastDate: IsoDate, dateAfterDays: number, words: AgeWords): string {
  if (days > dateAfterDays) return words.date(lastDate)
  if (days <= 0) return words.today
  return days === 1 ? words.yesterday : words.days(days)
}

// ------------------------------------------------------------------------------- sets

/** What a set holds, in the order a screen reads it: its weight, then what it was done for. */
export type SetShape = 'weight_reps' | 'weight_time' | 'weight_distance' | 'weight' | 'reps' | 'time' | 'distance' | 'none'

export function setShape(set: LiftSet | null | undefined): SetShape {
  if (!set) return 'none'
  const weighed = set.weight_kg !== null
  if (set.reps !== null) return weighed ? 'weight_reps' : 'reps'
  if (set.seconds !== null) return weighed ? 'weight_time' : 'time'
  if (set.distance_m !== null) return weighed ? 'weight_distance' : 'distance'
  return weighed ? 'weight' : 'none'
}

/** A set's number in a chart's unit (a bar's height); null when the set has none. */
export function setValue(set: LiftSet, unit: LiftUnit): number | null {
  return unit === 'kg' ? set.weight_kg : unit === 'reps' ? set.reps : unit === 's' ? set.seconds : set.distance_m
}

// ------------------------------------------------------------------------------- the chart

const DAY_MS = 86_400_000

function dayNumber(day: IsoDate): number {
  const [y, m, d] = day.split('-').map(Number) as [number, number, number]
  return Date.UTC(y, m - 1, d) / DAY_MS
}

/** The first day of a range of `days` days that ends today (today is day 1). */
export function rangeStart(today: IsoDate, days: number): IsoDate {
  return new Date((dayNumber(today) - Math.max(1, days) + 1) * DAY_MS).toISOString().slice(0, 10)
}

/** The points a range shows: the last `days` days, today included. */
export function pointsInRange<T extends { local_date: IsoDate }>(points: ReadonlyArray<T>, today: IsoDate, days: number): T[] {
  const from = rangeStart(today, days)
  return points.filter((p) => p.local_date >= from && p.local_date <= today)
}

/**
 * The gold mark of a chart: the best real set among the points shown. In kilograms that is the
 * heaviest set really lifted (never the estimate the line draws), in any other unit the highest
 * value. Of equals the earliest: the day it was first done.
 */
export function bestPoint(points: ReadonlyArray<ProgressPoint>, unit: LiftUnit): { local_date: IsoDate; value: number } | null {
  let best: { local_date: IsoDate; value: number } | null = null
  for (const point of points) {
    const value = unit === 'kg' ? point.top.weight_kg : point.value
    if (value === null || !Number.isFinite(value)) continue
    if (!best || value > best.value) best = { local_date: point.local_date, value }
  }
  return best
}
