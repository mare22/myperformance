import { QueryClient } from '@tanstack/vue-query'

/**
 * The one query cache. Cleared on sign-out, so one user's data never shows to the next.
 *
 * Mutations run whatever `navigator.onLine` says (`networkMode: 'always'`): the writes that must
 * survive being offline go through the outbox (lib/useOutbox.ts), which keeps them in IndexedDB and
 * resolves `{ status: 'queued' }`. Under TanStack's default ('online') a mutation is PAUSED while
 * the browser is offline, so its mutationFn - and with it the outbox - never runs, the write lives
 * only in this tab's memory and is lost when the tab closes. A write that does not use the outbox
 * simply fails with a network error instead of hanging.
 */
export const queryClient = new QueryClient({
  defaultOptions: {
    queries: { retry: 1, refetchOnWindowFocus: false, staleTime: 30_000 },
    mutations: { networkMode: 'always' },
  },
})
