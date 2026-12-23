/**
 * Garmin's writes. Straight to the server, never through the offline outbox:
 * connecting needs Garmin itself, and a refusal is shown at once - 409 `source_in_use` /
 * `garmin_account_in_use` / `not_enabled` / `not_connected`, 422 `key_invalid` /
 * `key_other_account`, 429 `rate_limited` (Garmin asked to wait) or throttled, 502
 * `garmin_unavailable` (toApiError() reads `code`). The key is sent once and never kept here.
 */
import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { http } from '../http'
import { stravaKeys } from '../strava/queries'
import { sourcesKeys } from './queries'
import type { GarminConnectBody, GarminConnectResult, SourcesStatus } from './types'

function useRefresh() {
  const qc = useQueryClient()
  return (data?: SourcesStatus) => {
    if (data) qc.setQueryData(sourcesKeys.status(), data)
    else void qc.invalidateQueries({ queryKey: sourcesKeys.status() })
    void qc.invalidateQueries({ queryKey: stravaKeys.all })
  }
}

/** POST /sources/garmin: check the key with Garmin and connect it (replace: switch from Strava). */
export function useConnectGarminMutation() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async (body: GarminConnectBody) => (await http.post<GarminConnectResult>('/sources/garmin', body)).data,
    onSuccess: (data) => refresh(data),
  })
}

/** PUT /sources/garmin/key: a new key for the same Garmin account (the old one expires). */
export function useReplaceGarminKeyMutation() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async (body: Omit<GarminConnectBody, 'replace'>) => (await http.put<SourcesStatus>('/sources/garmin/key', body)).data,
    onSuccess: (data) => refresh(data),
  })
}

/** POST /sources/garmin/sync: 202, a run is queued; at most 12 an hour. */
export function useGarminSyncMutation() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async () => (await http.post<{ queued: boolean }>('/sources/garmin/sync')).data,
    onSuccess: () => refresh(),
  })
}

/** DELETE /sources/garmin: forget the key; the activities stay. */
export function useDisconnectGarminMutation() {
  const refresh = useRefresh()
  return useMutation({
    mutationFn: async () => (await http.delete<SourcesStatus>('/sources/garmin')).data,
    onSuccess: (data) => refresh(data),
  })
}
