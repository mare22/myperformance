/** TanStack Query hooks for the activity sources. Keys: ['sources', ...]. */
import { useQuery } from '@tanstack/vue-query'
import { http } from '../http'
import type { SourcesStatus } from './types'

export const sourcesKeys = {
  status: () => ['sources', 'status'] as const,
}

async function fetchSourcesStatus(signal?: AbortSignal): Promise<SourcesStatus> {
  return (await http.get<SourcesStatus>('/sources', { signal })).data
}

/**
 * Settings -> the activity source. While Garmin's run is going or its backfill is pending the
 * status is polled every 20 s, like Strava's.
 */
export function useSourcesQuery() {
  return useQuery({
    queryKey: sourcesKeys.status(),
    queryFn: ({ signal }) => fetchSourcesStatus(signal),
    refetchInterval: (query) => {
      const g = query.state.data?.providers.garmin
      if (!g?.connected) return false
      const busy = g.last_run?.status === 'running' || (g.pending !== null && g.pending.details + g.pending.streams > 0)
      return busy ? 20_000 : false
    },
  })
}
