import { date, time, toDate, type DateInput } from '../../lib/format'

type Translate = (key: string, values?: Record<string, unknown>) => string

/**
 * A past moment in words for the settings screens ("12 min ago", "today at 7:42", "yesterday at 22:10",
 * "12 Nov at 7:42"); null in, null out (the caller draws its own "never"). Numbers go through
 * lib/format.ts like everywhere else.
 */
export function ago(value: DateInput, t: Translate, now: Date = new Date()): string | null {
  const d = toDate(value)
  if (!d) return null
  const minutes = Math.round((now.getTime() - d.getTime()) / 60_000)
  if (minutes < 1) return t('when.justNow')
  if (minutes < 60) return t('when.minutes', { n: minutes })
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const days = Math.round((day(now) - day(d)) / 86_400_000)
  if (days === 0) return minutes < 6 * 60 ? t('when.hours', { n: Math.floor(minutes / 60) }) : t('when.todayAt', { time: time(d) })
  if (days === 1) return t('when.yesterdayAt', { time: time(d) })
  return t('when.dateAt', { date: date(d), time: time(d) })
}

/** A coming moment ("at 14:45", "tomorrow at 1:00"): when a Strava window resets. */
export function at(value: DateInput, t: Translate, now: Date = new Date()): string | null {
  const d = toDate(value)
  if (!d) return null
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const days = Math.round((day(d) - day(now)) / 86_400_000)
  if (days <= 0) return t('when.at', { time: time(d) })
  if (days === 1) return t('when.tomorrowAt', { time: time(d) })
  return t('when.dateAt', { date: date(d), time: time(d) })
}
