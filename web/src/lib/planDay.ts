import type { SessionStatus } from '../api/plans/types'
import type { WeekDay } from '../components/ui'
import { distance, num } from './format'
import { isFoot, isGym } from './sport'

/**
 * One day of a week strip from the plan's own statuses - the one mapping the Plan strip
 * (screens/plan/plan.ts stripDays) and the strip on Today (screens/today/today.ts stripDay) share, so
 * the two home screens never contradict each other. The statuses come from PlanMatcher on the
 * server (PlanPayload; TodayPayload.week_strip), never from "a past day with no activity":
 *
 * - The day's planned work decides the dot: done (a check), skipped, unknown (not synced yet: a
 *   "?", never missed), moved (an arrow to the day it happened or now stands on), missed only
 *   when the server says so, else today / planned. A session whose flex window is still open is
 *   pending, so it reads as planned.
 * - An activity that counted for no session (a walk on a skipped day) never becomes the
 *   session's check: the dot keeps the session's state and the value says what was done as an
 *   extra ("+3.1").
 * - A day with no planned work shows what was done (done / gym), else an arrow when a session
 *   first planned on it now stands elsewhere, else rest.
 */

export interface DaySession {
  status: SessionStatus | null
  /** days from the session's planned day to the day it happened, flex and a move by hand together */
  dayOffset: number
  /** the part of dayOffset that is a move by hand */
  byHandDays: number | null
}

export interface DayActivity {
  sport_type: string
  distance_m: number | null
  moving_time_s: number | null
  /** it counted for a planned session (not outside the plan) */
  planned: boolean
}

export interface DayInput {
  date: string
  isToday: boolean
  /** the day's planned sessions that are not rest */
  work: DaySession[]
  /** what happened on the day */
  acts: DayActivity[]
  /** a session first planned on this day now stands on this date (moved by hand) */
  movedTo: string | null
  /** the planned dose for the dot ("8", "45′"), null when the plan gives none */
  plannedDose: string | null
}

type DayLook = Pick<WeekDay, 'state' | 'dotIcon' | 'dotText' | 'value'>

/** km on foot ("6.2"), else minutes ("52′"); null when nothing was measured. */
function dayFigure(acts: DayActivity[]): string | null {
  let m: number | null = null
  let s: number | null = null
  for (const a of acts) {
    if (isFoot(a.sport_type) && a.distance_m !== null && a.distance_m > 0) m = (m ?? 0) + a.distance_m
    if (a.moving_time_s !== null) s = (s ?? 0) + a.moving_time_s
  }
  if (m !== null) return distance(m)
  return s !== null ? `${num(s / 60, 0)}′` : null
}

function shift(iso: string, days: number): string {
  const d = new Date(`${iso}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

export function planDayLook(day: DayInput, shortDay: (iso: string) => string): DayLook {
  const done = (acts: DayActivity[]): DayLook =>
    acts.length && acts.every((a) => isGym(a.sport_type))
      ? { state: 'gym', dotIcon: 'bold-barbell', value: dayFigure(acts) }
      : { state: 'done', dotIcon: 'bold-check', value: dayFigure(acts) }
  const extra = day.acts.filter((a) => !a.planned)
  const extraValue = extra.length ? (dayFigure(extra) ? `+${dayFigure(extra)}` : '+') : null
  const dose = day.plannedDose

  if (!day.work.length) {
    if (day.acts.length) return done(day.acts)
    if (day.isToday) return { state: 'today', dotText: '—', value: null }
    if (day.movedTo) return { state: 'moved', dotIcon: 'bold-arrow-right', value: `→ ${shortDay(day.movedTo)}` }
    return { state: 'rest', dotText: '—', value: null }
  }

  // each session's state on THIS day: one done a day later by flex has moved away from it
  let away: string | null = null
  const states = day.work.map((s) => {
    switch (s.status) {
      case 'done':
        return 'done'
      case 'moved': {
        const flex = s.dayOffset - (s.byHandDays ?? 0)
        if (flex === 0) return 'done' // moved by hand onto this day and done here
        away ??= shift(day.date, flex)
        return 'away'
      }
      case 'skipped':
      case 'missed':
      case 'unknown':
        return s.status
      default:
        return 'pending'
    }
  })
  const has = (k: (typeof states)[number]) => states.includes(k)

  if (has('done') && states.every((k) => k === 'done' || k === 'skipped')) return done(day.acts)
  if (states.every((k) => k === 'skipped')) return { state: 'skipped', dotIcon: 'bold-minus', value: extraValue ?? dose }
  if (has('unknown')) return { state: 'unknown', dotText: '?', value: dose }
  if (has('away')) return { state: 'moved', dotIcon: 'bold-arrow-right', value: away ? `→ ${shortDay(away)}` : dose }
  if (has('missed')) return { state: 'missed', dotText: dose ?? '·', value: extraValue ?? dose }
  if (has('done')) return done(day.acts) // one done, another still ahead today
  if (day.isToday) return { state: 'today', dotText: dose ?? '·', value: extraValue ?? dose }
  return { state: 'planned', dotText: dose ?? '·', value: dose }
}
