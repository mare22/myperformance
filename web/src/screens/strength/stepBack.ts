import { onBeforeUnmount, toValue, type MaybeRefOrGetter } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { cameFromApp } from '../wellness/body/leave'

/**
 * A back arrow that returns to where its screen was opened from: one step back in the history
 * when the entry was reached from another screen of the app, `fallback` when it was opened
 * directly (a pasted link, a bookmark), where there is nothing behind it.
 * One tap is one step: until the router has answered it a second tap does nothing, or it would
 * step past the screen the first one returns to.
 */
export function useStepBack(fallback: MaybeRefOrGetter<RouteLocationRaw>): () => void {
  const router = useRouter()
  let stepping = false
  onBeforeUnmount(
    router.afterEach(() => {
      stepping = false
    }),
  )
  return () => {
    if (stepping) return
    stepping = true
    if (cameFromApp()) router.back()
    else void router.replace(toValue(fallback))
  }
}
