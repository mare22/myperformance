import type { PlannedSession, StripDay, TodayPayload, WeekCard, WeekCardKey, WeekCards } from '../../api/training'
import type { WeekDay } from '../../components/ui'
import { num, weekday } from '../../lib/format'
import { planDayLook } from '../../lib/planDay'
import { isFoot, isRun } from '../../lib/sport'

/**
 * Pure helpers of the Danas screen: what a day of the week strip shows, how a planned session's
 * dose reads, which week card is which. No numbers are made up here: a day without a value is
 * null (the dash), and a planned day is "missed" only when the plan screen says so.
 */

export function card(week: WeekCards | undefined, key: WeekCardKey): WeekCard | undefined {
  return week?.cards.find((c) => c.key === key)
}

export function capital(text: string): string {
  return text ? text.charAt(0).toLocaleUpperCase() + text.slice(1) : text
}

/** The planned sessions of a day that are not rest. */
export function work(day: StripDay): PlannedSession[] {
  return day.planned.filter((p) => !p.is_rest && p.sport_type !== 'Rest')
}

/** The session's short name from the server ("Tempo 3 × 12 min"), else its title without Markdown or the closing full stop. */
export function planTitle(p: PlannedSession, fallback: string): string {
  const title = (p.name ?? p.title?.replace(/\*\*|__|`/g, '') ?? p.dose_text ?? '').trim().replace(/\.$/, '')
  return title || fallback
}

/** "18 km", "8–10 km", "do 8 km" (a ceiling) - null when the plan gives no distance. */
export function plannedKm(p: PlannedSession, ceiling: (v: string) => string): string | null {
  const lo = p.distance_min_m
  const hi = p.distance_max_m
  if (lo === null && hi === null) return null
  const d = (m: number) => num(m / 1000, m % 1000 === 0 ? 0 : 1)
  if (p.is_ceiling || lo === null) return ceiling(`${d((hi ?? lo)!)}\u00a0km`)
  if (hi === null || hi === lo) return `${d(lo)}\u00a0km`
  return `${d(lo)}–${d(hi)}\u00a0km`
}

/** "60–90 min" / "45 min" - null without a planned duration. */
export function plannedMinutes(p: PlannedSession): string | null {
  const lo = p.duration_min_s
  const hi = p.duration_max_s
  if (lo === null && hi === null) return null
  const m = (s: number) => num(s / 60, 0)
  if (lo === null || hi === null || lo === hi) return `${m((lo ?? hi)!)}\u00a0min`
  return `${m(lo)}–${m(hi)}\u00a0min`
}

/** The planned kilometres of a day's running, for the strip's dot (max of a range). */
function plannedRunKm(day: StripDay): number | null {
  let km: number | null = null
  for (const p of work(day)) {
    if (!isFoot(p.sport_type)) continue
    const m = p.distance_max_m ?? p.distance_min_m
    if (m !== null) km = (km ?? 0) + m / 1000
  }
  return km
}

/** The week's planned running kilometres (the strip head's goal); null without a plan that gives any. */
export function plannedWeekKm(days: StripDay[]): number | null {
  let total: number | null = null
  for (const day of days) {
    for (const p of work(day)) {
      if (!isRun(p.sport_type)) continue
      const m = p.distance_max_m ?? p.distance_min_m
      if (m !== null) total = (total ?? 0) + m
    }
  }
  return total
}

function shortKm(km: number): string {
  return num(km, Number.isInteger(km) ? 0 : 1)
}

/**
 * One day of the strip, from the plan screen's own statuses (`week_strip` is matched with
 * PlanMatcher on the server; lib/planDay.ts is the mapping the Plan strip uses too): skipped,
 * moved (by flex or by hand, with the arrow), pending while a flex window is open, unknown while
 * the watch has not synced, missed only when the plan says so. An activity outside the plan never
 * becomes a planned session's check. Without a plan that is matched, a past planned day stays
 * "planned" - never missed.
 */
export function stripDay(day: StripDay, selected: string): WeekDay {
  const name = capital(weekday(day.date)).replace(/\.$/, '')
  const planned = work(day)
  const km = plannedRunKm(day)
  const minutes = planned.reduce<number | null>((s, p) => {
    const v = p.duration_max_s ?? p.duration_min_s
    return v === null ? s : (s ?? 0) + v
  }, null)
  const dose = km !== null ? shortKm(km) : minutes !== null ? `${num(minutes / 60, 0)}′` : null
  const moved = day.moved_out?.[0]?.to_date ?? null
  const look = planDayLook(
    {
      date: day.date,
      isToday: day.is_today,
      work: planned.map((p) => ({ status: p.status ?? null, dayOffset: p.day_offset ?? 0, byHandDays: p.moved_by_hand_days ?? null })),
      acts: day.activities.map((a) => ({ sport_type: a.sport_type, distance_m: a.distance_m, moving_time_s: a.moving_time_s, planned: a.session_id !== null && a.session_id !== undefined })),
      movedTo: moved,
      plannedDose: dose,
    },
    (iso) => capital(weekday(iso)).replace(/\.$/, ''),
  )
  return { key: day.date, name, selected: day.date === selected, ...look }
}

/** A planned session's look in the day's list (`.mp-session`): the plan screen's status, never a guess. */
export function sessionLook(p: PlannedSession, day: StripDay): 'planned' | 'today' | 'done' | 'missed' | 'moved' | 'skipped' | 'unknown' | 'rest' {
  if (p.is_rest || p.sport_type === 'Rest') return 'rest'
  switch (p.status) {
    case 'done':
      return 'done'
    case 'moved':
      return p.day_offset - (p.moved_by_hand_days ?? 0) === 0 ? 'done' : 'moved'
    case 'skipped':
      return 'skipped'
    case 'missed':
      return 'missed'
    case 'unknown':
      return 'unknown'
    default:
      return day.is_today ? 'today' : 'planned'
  }
}

/** The newest session on foot this week whose distance is in a band of the studied rule. */
export function firedSpike(today: TodayPayload) {
  return today.spikes.sessions.find((s) => s.distance?.band) ?? null
}
