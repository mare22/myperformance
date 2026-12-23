import { toApiError } from '../../api/errors'
import type { StravaRunView, StravaStatus } from '../../api/strava'
import { at } from './when'

type Translate = (key: string, values?: Record<string, unknown>) => string
type Exists = (key: string) => boolean

/** What the screen is about to draw: the one state the status puts this account in. */
export type StravaView = 'not_configured' | 'connect' | 'connected'

export function stravaView(s: StravaStatus): StravaView {
  if (!s.available) return 'not_configured'
  return s.connected ? 'connected' : 'connect'
}

/** A refusal or an account's last_error in words; a 429 says when to retry. */
export function stravaError(error: unknown, t: Translate, te: Exists): string {
  const e = toApiError(error)
  if (e.status === null) return t('common.network')
  if (e.status === 429) return e.retryAfter ? t('common.throttled', { seconds: e.retryAfter }) : t('common.throttledShort')
  return stravaCode(e.code, t, te)
}

export function stravaCode(code: string | null | undefined, t: Translate, te: Exists): string {
  return code && te(`stravaSettings.errors.${code}`) ? t(`stravaSettings.errors.${code}`) : t('stravaSettings.errors.other')
}

/**
 * A run's note in words: "run_cap" (stopped at its share, resumes by itself), "rate_limited
 * (short|daily) until <ISO>", or an error code. Null when there is nothing to say.
 */
export function runNote(run: StravaRunView, t: Translate, te: Exists): string | null {
  const note = run.note?.trim()
  if (!note) return run.status === 'partial' ? t('stravaSettings.run.note.partial') : null
  if (note === 'run_cap') return t('stravaSettings.run.note.run_cap')
  const limited = /^rate_limited\s*\((short|daily)\)\s*until\s+(\S+)/.exec(note)
  if (limited) return t(`stravaSettings.run.note.rate_limited_${limited[1]}`, { at: at(limited[2], t) ?? '' })
  return stravaCode(note, t, te)
}

/** What the backfill has done of what it owes: details and streams, each done of total. */
export function backfill(s: StravaStatus): { details: { done: number; total: number }; streams: { done: number; total: number }; pending: number } | null {
  if (!s.pending || !s.backfill) return null
  const details = { total: s.backfill.activities, done: Math.max(0, s.backfill.activities - s.pending.details) }
  const streams = { total: s.backfill.streams, done: Math.max(0, s.backfill.streams - s.pending.streams) }
  return { details, streams, pending: s.pending.details + s.pending.streams }
}

/** Callback states posted in this page's lifetime: a re-mount never posts a consumed state again. */
export const postedStates = new Set<string>()
