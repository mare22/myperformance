/** TanStack Query hooks for the Web Push API. Keys: ['push', ...]. */

import { useQuery } from '@tanstack/vue-query'
import { http } from '../http'
import type { MorningPreview, PushPayload } from './types'

export const pushKeys = {
  settings: () => ['push', 'settings'] as const,
  preview: () => ['push', 'preview'] as const,
}

async function fetchPush(signal?: AbortSignal): Promise<PushPayload> {
  return (await http.get<PushPayload>('/push', { signal })).data
}

/** Settings -> Notifications: the server key, this account's devices and the morning settings. */
export function usePushQuery() {
  return useQuery({ queryKey: pushKeys.settings(), queryFn: ({ signal }) => fetchPush(signal) })
}

/** What the morning notification would say now (the caller's To log items and today's session). */
export function useMorningPreviewQuery(enabled: () => boolean = () => true) {
  return useQuery({
    queryKey: pushKeys.preview(),
    queryFn: async ({ signal }) => (await http.get<MorningPreview>('/push/morning/preview', { signal })).data,
    enabled,
    staleTime: 60_000,
  })
}
