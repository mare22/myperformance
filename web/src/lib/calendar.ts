import { isoDay, toDate } from './format'

/**
 * Month grids for the date pickers and the training calendar: whole weeks that start on the user's
 * `week_start` (1 = Monday ... 7 = Sunday, ISO), with the days of the neighbouring months marked
 * `outside`. Dates are local 'YYYY-MM-DD' strings.
 */
export interface GridDay {
  iso: string
  day: number
  outside: boolean
  /** 0 = Monday ... 6 = Sunday */
  weekday: number
}

export const WEEK_START_ISO: Record<string, number> = {
  monday: 1,
  tuesday: 2,
  wednesday: 3,
  thursday: 4,
  friday: 5,
  saturday: 6,
  sunday: 7,
}

/** 'YYYY-MM' of a date (or of today). */
export function monthOf(value?: string | null): string {
  const d = toDate(value ?? null) ?? new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

export function shiftMonth(month: string, by: number): string {
  const [y, m] = month.split('-').map(Number) as [number, number]
  const d = new Date(y, m - 1 + by, 1)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

export function monthGrid(month: string, weekStart = 1): GridDay[] {
  const [y, m] = month.split('-').map(Number) as [number, number]
  const first = new Date(y, m - 1, 1)
  const isoWeekday = ((first.getDay() + 6) % 7) + 1 // 1..7, Monday = 1
  const lead = (isoWeekday - weekStart + 7) % 7
  const start = new Date(y, m - 1, 1 - lead)
  const last = new Date(y, m, 0).getDate()
  const cells = Math.ceil((lead + last) / 7) * 7
  return Array.from({ length: cells }, (_, i) => {
    const d = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i)
    return { iso: isoDay(d), day: d.getDate(), outside: d.getMonth() !== m - 1, weekday: (d.getDay() + 6) % 7 }
  })
}

/** The seven weekday dates of the first grid row (for the column heads). */
export function weekHeads(weekStart = 1): Date[] {
  // 2024-01-01 was a Monday
  return Array.from({ length: 7 }, (_, i) => new Date(2024, 0, 1 + ((weekStart - 1 + i) % 7)))
}

export function todayIso(): string {
  return isoDay(new Date())
}

/** Whole days from a to b (local dates). */
export function daysBetween(a: string, b: string): number {
  const x = toDate(a)
  const y = toDate(b)
  if (!x || !y) return 0
  return Math.round((Date.UTC(y.getFullYear(), y.getMonth(), y.getDate()) - Date.UTC(x.getFullYear(), x.getMonth(), x.getDate())) / 86_400_000)
}

export function addDays(iso: string, days: number): string {
  const d = toDate(iso) ?? new Date()
  return isoDay(new Date(d.getFullYear(), d.getMonth(), d.getDate() + days))
}
