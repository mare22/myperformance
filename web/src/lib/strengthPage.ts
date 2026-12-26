/**
 * The Strength page's rules that need no screen: how a search reads a name, which list an exercise
 * belongs to, what a chart's range holds and which point of it is the best real set, how a row
 * says its age, what a set is counted in and how it is written, how the pages of earlier sessions
 * make one list, and what a star tap makes of the pinned muscles.
 * Pure: "today", every bound, every word and the way a number is written are handed in (the
 * bounds come from the API), and nothing here formats a number itself.
 */

import type { IsoDate, LiftSet, LiftUnit, Limb, Muscle, MuscleRow, OverviewExercise, ProgressPoint } from '../api/strength/types'

// ------------------------------------------------------------------------------- search

/**
 * A name as a search compares it: lower case, "đ" written "dj", every other diacritic dropped,
 * an apostrophe inside a word dropped with nothing in its place, anything else that is neither a
 * letter nor a digit read as a space ("Čučanj" and "cucanj" are one word, "Farmer's Walk" is
 * "farmers walk", so "farmers" and "farmer" both find it).
 */
export function foldText(text: string): string {
  return text
    .toLowerCase()
    .replace(/đ/g, 'dj')
    .normalize('NFD')
    .replace(/\p{M}+/gu, '')
    .replace(/(?<=[\p{L}\p{N}])['’‘ʼ`´](?=[\p{L}\p{N}])/gu, '')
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

/** A set as a screen draws it: the number large, its unit, and what it was done for beside or under it. */
export interface SetParts {
  value: string | null
  unit?: string
  sub?: string
}

export interface SetStyle {
  /** the weight sits on top of body mass: "+10" */
  added?: boolean
  /** how a set done on each side says so: by the exercise's limb, in words (a list row), or as "8/8" (a tile among others); left out where the card says it once */
  side?: Limb | 'slash'
  /** the short word for repetitions (a narrow tile, a pill) */
  shortReps?: boolean
}

/** The interface's words and its way of writing a number, handed in by the screen. */
export interface SetWords {
  /** a count, seconds or metres */
  num: (value: number) => string
  /** kilograms as a lifter writes them ("87.5") */
  kg: (value: number) => string
  /** "kg", "s", "m", and for repetitions their short word ("reps", in Serbian "pon.") */
  unit: (unit: LiftUnit) => string
  /** the whole word for that many repetitions ("rep", "reps"; in Serbian "ponavljanje", "ponavljanja") */
  reps: (count: number) => string
  /** "per leg", "per arm", and "per side" for the trunk */
  per: (limb: Limb) => string
}

/** Kilograms, with a "+" when they sit on top of body mass (and there are any). */
export function kgText(value: number, added: boolean | undefined, words: Pick<SetWords, 'kg'>): string {
  return added && value > 0 ? `+${words.kg(value)}` : words.kg(value)
}

/**
 * A set in the parts a screen draws. The weight is the large number whenever there is one and the
 * set is counted in repetitions or metres; a hold is its seconds with the weight beside them;
 * without a weight the count, the seconds or the metres stand alone.
 * Done on each side: "× 8/8" or "8/8" where there is no room for words, "× 8 per leg" where
 * there is; a count that stands alone says it with the short word ("reps per leg", in Serbian
 * "pon. po nozi"), so that the line under the number is no wider than a row's value column and a
 * list's trend lines stay in one column.
 */
export function setParts(set: LiftSet | null | undefined, style: SetStyle, words: SetWords): SetParts {
  if (!set) return { value: null }
  const kg = () => kgText(set.weight_kg!, style.added, words)
  const each = set.per_side ? style.side : undefined
  switch (setShape(set)) {
    case 'weight_reps': {
      const reps = words.num(set.reps!)
      return { value: kg(), unit: words.unit('kg'), sub: each === 'slash' ? `× ${reps}/${reps}` : each ? `× ${reps} ${words.per(each)}` : `× ${reps}` }
    }
    case 'weight_distance':
      return { value: kg(), unit: words.unit('kg'), sub: `${words.num(set.distance_m!)} ${words.unit('m')}` }
    case 'weight_time':
      return { value: words.num(set.seconds!), unit: words.unit('s'), sub: `${kg()} ${words.unit('kg')}` }
    case 'weight':
      return { value: kg(), unit: words.unit('kg') }
    case 'reps': {
      const reps = words.num(set.reps!)
      if (each === 'slash') return { value: `${reps}/${reps}`, sub: style.shortReps ? words.unit('reps') : words.reps(set.reps!) }
      if (each) return { value: reps, sub: `${words.unit('reps')} ${words.per(each)}` }
      return { value: reps, sub: style.shortReps ? words.unit('reps') : words.reps(set.reps!) }
    }
    case 'time':
      return { value: words.num(set.seconds!), unit: words.unit('s') }
    case 'distance':
      return { value: words.num(set.distance_m!), unit: words.unit('m') }
    default:
      return { value: null }
  }
}

// ------------------------------------------------------------------------------- earlier sessions

/** What a page of an exercise's earlier sessions says about itself. */
export interface SessionPage<S extends { session_id: number } = { session_id: number }> {
  sessions: S[]
  /** how many earlier sessions the exercise had when the page was answered */
  total: number
  has_more: boolean
}

/**
 * Where the next page starts: after every session loaded so far. Undefined when the last page
 * says there are no more, or brought none (asking again would ask for the same page for ever).
 */
export function nextOffset(pages: ReadonlyArray<SessionPage>): number | undefined {
  const last = pages[pages.length - 1]
  if (!last || !last.has_more || last.sessions.length === 0) return undefined
  return pages.reduce((n, page) => n + page.sessions.length, 0)
}

/** The loaded pages as one list, newest first, each session once. */
export function sessionsOf<S extends { session_id: number }>(pages: ReadonlyArray<SessionPage<S>>): S[] {
  const seen = new Set<number>()
  const out: S[] = []
  for (const page of pages) {
    for (const session of page.sessions) {
      if (seen.has(session.session_id)) continue
      seen.add(session.session_id)
      out.push(session)
    }
  }
  return out
}

/**
 * Whether the pages are pages of one history: all of them count the same earlier sessions. A page
 * answered after a session was added or deleted elsewhere does not, and the pages before it no
 * longer meet it: every page is then asked for again.
 */
export function samePaging(pages: ReadonlyArray<SessionPage>): boolean {
  return pages.every((page) => page.total === pages[0]!.total)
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
