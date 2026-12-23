import { useI18n } from 'vue-i18n'
import type { ZoneBound } from '../../api/training/types'
import type { MedalTone, Tone } from '../../components/ui'
import { DASH, dateLong, dateWeekday, num, pace, time, toDate } from '../../lib/format'
import { sportName } from '../../lib/sport'

/**
 * Words the feed and the activity screen share: a session's title and when, its workout-type
 * badge, a best effort's name, a medal's tone. Display only - nothing here is a value.
 */
export function useTrainingWords() {
  const { t, te } = useI18n()

  const sport = (s: string | null | undefined) => sportName(t, te, s)

  /** "Jutarnje trčanje", else the sport's name. */
  function title(row: { name: string | null; sport_type: string }): string {
    return row.name?.trim() || sport(row.sport_type)
  }

  /** "sre 11. nov · 12:10" (with the year when it is not this year). */
  function when(row: { local_date: string; start_local: string | null }): string {
    const d = toDate(row.local_date)
    const thisYear = d !== null && d.getFullYear() === new Date().getFullYear()
    const day = thisYear ? dateWeekday(row.local_date) : dateLong(row.local_date)
    const clock = row.start_local ? time(row.start_local) : DASH
    return clock === DASH ? day : `${day} · ${clock}`
  }

  /** Strava's workout_type as a badge: race, long run, workout (rides: 11 race, 12 workout). */
  function workoutBadge(type: number | null | undefined): { text: string; tone: Tone } | undefined {
    if (type === 1 || type === 11) return { text: t('screens.feed.workout.1'), tone: 'prediction' }
    if (type === 2) return { text: t('screens.feed.workout.2'), tone: 'volume' }
    if (type === 3 || type === 12) return { text: t('screens.feed.workout.3'), tone: 'fatigue' }
    return undefined
  }

  /** Strava's effort name ("5K", "Half-Marathon") in the user's words (the shared `bestEffort.*` catalog). */
  function effortName(name: string): string {
    const key = `bestEffort.${name.trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '')}`
    return te(key) ? t(key) : name
  }

  return { sport, title, when, workoutBadge, effortName }
}

export function medalTone(rank: number | null | undefined): MedalTone | undefined {
  return rank === 1 ? 'gold' : rank === 2 ? 'silver' : rank === 3 ? 'bronze' : undefined
}

/**
 * A zone's bounds as text, the one way every screen prints them (unit separate): heart rate
 * "130–149" (the API's upper bound is exclusive, so a zone ends one beat below the next) and
 * "≥ 176" for the open top zone; pace "4:30–4:50", "< 4:20" for the zone with no fast limit (faster
 * than its slow edge) and "> 6:00" for the one with no slow limit.
 */
export function zoneBoundText(b: ZoneBound | undefined): string | undefined {
  if (!b) return undefined
  const nb = '\u00a0'
  if (b.unit === 'bpm') return b.hi === null ? `≥${nb}${num(b.lo)}` : `${num(b.lo)}–${num(b.hi - 1)}`
  if (b.fast_s_per_km === null && b.slow_s_per_km !== null) return `<${nb}${pace(b.slow_s_per_km)}`
  if (b.slow_s_per_km === null && b.fast_s_per_km !== null) return `>${nb}${pace(b.fast_s_per_km)}`
  if (b.fast_s_per_km !== null && b.slow_s_per_km !== null) return `${pace(b.fast_s_per_km)}–${pace(b.slow_s_per_km)}`
  return undefined
}

/** Zone index (0-based, from the API) to the theme's zone tone; past the fifth stays zone-5. */
export function zoneTone(index: number): 'zone-1' | 'zone-2' | 'zone-3' | 'zone-4' | 'zone-5' {
  const z = Math.min(Math.max(index, 0), 4) + 1
  return `zone-${z}` as 'zone-1' | 'zone-2' | 'zone-3' | 'zone-4' | 'zone-5'
}
