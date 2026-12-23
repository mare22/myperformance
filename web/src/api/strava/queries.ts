/** TanStack Query hooks for the Strava API. Keys: ['strava', ...]. */

import { useQuery } from '@tanstack/vue-query'
import { http } from '../http'
import type { StravaStatus } from './types'

export const stravaKeys = {
  all: ['strava'] as const,
  status: () => ['strava', 'status'] as const,
}

async function fetchStravaStatus(signal?: AbortSignal): Promise<StravaStatus> {
  return (await http.get<StravaStatus>('/strava', { signal })).data
}

/**
 * Podešavanja -> Strava. While a run is going or a backfill is pending the status is polled
 * every 20 s, so "Sinhronizujem..." and the pending counts move without a reload.
 */
export function useStravaStatusQuery() {
  return useQuery({
    queryKey: stravaKeys.status(),
    queryFn: ({ signal }) => fetchStravaStatus(signal),
    refetchInterval: (query) => {
      const s = query.state.data
      if (!s?.connected) return false
      const busy = s.last_run?.status === 'running' || (s.pending !== null && s.pending.details + s.pending.streams > 0)
      return busy ? 20_000 : false
    },
  })
}
