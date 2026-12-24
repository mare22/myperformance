import type { QueryClient, QueryKey } from '@tanstack/vue-query'

/**
 * Puts a write's answer in the cache as the state of `key`. A read of the same key that is still
 * under way was asked before the write and may answer after it, with the state from before: it is
 * dropped first, so it cannot put that back.
 */
export async function writeAnswer<T>(qc: QueryClient, key: QueryKey, data: T): Promise<void> {
  await qc.cancelQueries({ queryKey: key, exact: true })
  qc.setQueryData<T>(key, data)
}
