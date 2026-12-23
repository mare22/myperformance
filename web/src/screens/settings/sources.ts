import { toApiError } from '../../api/errors'
import type { StravaRunView } from '../../api/strava'
import { stravaCode } from './strava'
import { at } from './when'

type Translate = (key: string, values?: Record<string, unknown>) => string
type Exists = (key: string) => boolean

/**
 * A refusal in words: Garmin's and the switch's own codes, else Strava's
 * (a switch back to Strava answers in Strava's codes); a 429 says when to retry.
 */
export function garminError(error: unknown, t: Translate, te: Exists): string {
  const e = toApiError(error)
  if (e.status === null) return t('common.network')
  if (e.status === 429 && e.code !== 'rate_limited') return e.retryAfter ? t('common.throttled', { seconds: e.retryAfter }) : t('common.throttledShort')
  return garminCode(e.code, t, te)
}

export function garminCode(code: string | null | undefined, t: Translate, te: Exists): string {
  if (code && te(`garminSettings.errors.${code}`)) return t(`garminSettings.errors.${code}`)
  return stravaCode(code, t, te)
}

/** A Garmin run's note in words: its share used, Garmin's pause and until when, or a code. */
export function garminRunNote(run: StravaRunView, t: Translate, te: Exists): string | null {
  const note = run.note?.trim()
  if (!note) return run.status === 'partial' ? t('stravaSettings.run.note.partial') : null
  if (note === 'run_cap') return t('garminSettings.run.run_cap')
  const paused = /^rate_limited\s*\(paused\)\s*until\s+(\S+)/.exec(note)
  if (paused) return t('garminSettings.run.paused', { at: at(paused[1], t) ?? '' })
  return garminCode(note, t, te)
}

/** A key's validity as Garmin offers it: "30 dana" ... "1 godina". */
export function keyDaysLabel(days: number, t: Translate): string {
  return days >= 365 ? t('garminSettings.key.year') : t('garminSettings.key.days', { n: days })
}
