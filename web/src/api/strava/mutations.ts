/**
 * The Strava writes. They go straight to the server, not through the offline
 * outbox: connecting needs Strava itself, and a refusal is shown at once - 409 `not_configured`
 * / `not_connected` / `strava_account_in_use`, 422 `state_mismatch` /
 * `access_denied` / `scope_missing` / `code_rejected`, 429 throttled (toApiError() reads `code`).
 *
 * Connecting is two steps: useStartStravaConnect() answers the authorize URL and the browser goes
 * there (window.location.assign); Strava sends it back to the SPA route
 * /settings/strava/callback?code=&state=&scope= (or ?error=access_denied&state=), whose screen
 * posts that query with useCompleteStravaConnect() and then shows the status.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { http } from '../http'
import { sourcesKeys } from '../sources/queries'
import { stravaKeys } from './queries'
import type { StravaCallbackQuery, StravaDisconnectResult, StravaStatus } from './types'

/**
 * POST /strava/connect -> the URL to send the browser to (same tab: the callback is ours).
 * `replace`: the user confirmed a switch from Garmin; without it a live Garmin
 * source answers 409 `source_in_use`.
 */
export function useStartStravaConnect() {
  return useMutation({
    mutationFn: async (replace?: boolean) =>
      (await http.post<{ authorize_url: string }>('/strava/connect', replace ? { replace: true } : undefined)).data.authorize_url,
  })
}

/** Read Strava's callback query (anything else in it is dropped). */
export function stravaCallbackQuery(query: Record<string, unknown>): StravaCallbackQuery | null {
  const str = (v: unknown) => (typeof v === 'string' && v !== '' ? v : undefined)
  const state = str(query.state)
  if (!state) return null
  return { state, code: str(query.code), scope: str(query.scope), error: str(query.error) }
}

/** POST /strava/connect/complete: 201 with the status; the first sync is queued on the server. */
export function useCompleteStravaConnect() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (callback: StravaCallbackQuery) => (await http.post<StravaStatus>('/strava/connect/complete', callback)).data,
    onSuccess: (data) => {
      qc.setQueryData(stravaKeys.status(), data)
      // the source that brings activities changed too (GET /sources)
      void qc.invalidateQueries({ queryKey: sourcesKeys.status() })
    },
  })
}

/** POST /strava/sync: 202, a run is queued ("Sinhronizuj sada"); at most 12 an hour. */
export function useStravaSyncMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => (await http.post<{ queued: boolean }>('/strava/sync')).data,
    onSuccess: () => void qc.invalidateQueries({ queryKey: stravaKeys.status() }),
  })
}

/** DELETE /strava: revoke at Strava and forget the tokens; the activities stay. */
export function useDisconnectStravaMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => (await http.delete<StravaDisconnectResult>('/strava')).data,
    onSuccess: (data) => qc.setQueryData(stravaKeys.status(), data),
  })
}
