import type { DistanceBests, EffortHistoryRow, Prediction, RaceRow } from '../../api/training'
import { bestEffortName, effortKey } from '../../lib/sport'

export { bestEffortName }

type T = (key: string, named?: Record<string, unknown>) => string
type Te = (key: string) => boolean

/* Records helpers: the distance shown first, the monthly bests, prediction lines for the "i". */

/** Critical speed's "from" ('1/2 mile + 5K') in the user's words. */
export function effortList(t: T, te: Te, from: string): string {
  return from
    .split('+')
    .map((s) => bestEffortName(t, te, s.trim()))
    .join(' + ')
}

/** The best effort at a race's distance (within 1 %), for "from the personal best". */
export function bestForDistance(bests: DistanceBests[], meters: number | null): DistanceBests | null {
  if (!meters) return null
  return bests.find((b) => b.best && Math.abs(b.distance_m - meters) / meters <= 0.01) ?? null
}

/** The distance shown first: 5K when there is one, else the distance with the most efforts. */
export function defaultDistance(bests: DistanceBests[]): string | null {
  const withBest = bests.filter((b) => b.best)
  if (!withBest.length) return null
  return (withBest.find((b) => effortKey(b.name) === '5k') ?? [...withBest].sort((a, b) => b.efforts - a.efforts)[0]!).name
}

/**
 * The fastest effort of each calendar month from the first effort's month to today's: one point
 * per month, null in a month without an effort (a gap, never a zero).
 */
export function monthlyBest(efforts: EffortHistoryRow[], today: string): { months: string[]; dates: string[]; y: Array<number | null> } {
  if (!efforts.length) return { months: [], dates: [], y: [] }
  const best = new Map<string, number>()
  for (const e of efforts) {
    const m = e.local_date.slice(0, 7)
    const cur = best.get(m)
    if (cur === undefined || e.elapsed_time_s < cur) best.set(m, e.elapsed_time_s)
  }
  const first = efforts.reduce((a, e) => (e.local_date < a ? e.local_date : a), efforts[0]!.local_date).slice(0, 7)
  const last = today.slice(0, 7)
  const months: string[] = []
  let [y, m] = first.split('-').map(Number) as [number, number]
  for (let guard = 0; guard < 600; guard++) {
    const key = `${y}-${String(m).padStart(2, '0')}`
    months.push(key)
    if (key >= last) break
    m += 1
    if (m > 12) {
      m = 1
      y += 1
    }
  }
  return { months, dates: months.map((k) => `${k}-01`), y: months.map((k) => best.get(k) ?? null) }
}

/** Why a race has no prediction, in the user's words (the API's sentence is English, for an agent). */
export function noPredictionReason(t: T, race: RaceRow): string {
  if (race.format === 'backyard') return t('screens.records.race.backyard')
  if (!race.distance_m) return t('screens.records.race.noDistance')
  return t('screens.records.race.generic')
}

/** One line per model estimate for the "i" sheet: "Riegel from 10 km: 1:42:19 (probably ...)". */
export function estimateLines(t: T, te: Te, p: Prediction, dur: (s: number) => string): string[] {
  return p.estimates.map((e) => {
    const from = e.model === 'threshold_pace' ? String(e.from).replace(/^threshold\s*/i, '') : effortList(t, te, String(e.from))
    const label = te(`screens.records.race.model.${e.model}`) ? t(`screens.records.race.model.${e.model}`, { from }) : `${e.model} ${from}`
    const sub = e['likely_submaximal'] === true ? ` (${t('screens.records.race.submaximal')})` : ''
    return `${label}: ${dur(e.predicted_s)}${sub}`
  })
}
