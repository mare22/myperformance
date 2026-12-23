import { useRouter, type RouteLocationRaw } from 'vue-router'
import { toast, type Toast } from '../../../lib/toast'

/**
 * Telo's forms are full pages, and a form ends on the screen it was opened from: the Body page,
 * a record's page, the closed list. That screen is one step back in the history, or two when the
 * chooser stood in between; the count travels in the history entry's state (`steps`), so it
 * survives a reload. A form opened directly (a pasted link) has nothing behind it and ends on
 * `fallback`. The toast that confirms a save is queued before leaving: a form has no place to draw
 * it, the screen it returns to does.
 */
const STEPS = 'bodySteps'

type Message = Omit<Toast, 'id' | 'duration'> & { duration?: number }

/** Whether this history entry was reached from another screen of the app. */
export function cameFromApp(): boolean {
  return typeof (history.state as { back?: unknown } | null)?.back === 'string'
}

/** How many entries back the form on screen ends: what the link that opened it said. */
export function formSteps(): number {
  return Number((history.state as Record<string, unknown> | null)?.[STEPS]) || 1
}

/** A link to a form that ends `steps` entries back (2: the chooser stands between it and the origin). */
export function formLink(to: Exclude<RouteLocationRaw, string>, steps = 1): RouteLocationRaw {
  return { ...to, state: { [STEPS]: steps } } as RouteLocationRaw
}

export function useLeave(fallback: RouteLocationRaw) {
  const router = useRouter()

  /** The back arrow: one step, whatever the form was opened from. */
  function back(): void {
    if (cameFromApp()) router.back()
    else void router.replace(fallback)
  }

  /** After a save or a delete: the screen the form was opened from, with the toast shown there. */
  function done(message?: Message): void {
    if (message) toast(message)
    if (cameFromApp()) router.go(-formSteps())
    else void router.replace(fallback)
  }

  return { back, done }
}
