import { inject, onBeforeUnmount, provide, toValue, type InjectionKey, type MaybeRefOrGetter } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { toast, type Toast } from '../../../lib/toast'

/**
 * The Body page's forms are full pages, and a form ends on the screen it was opened from: the Body page,
 * a record's page, the closed list. That screen is one step back in the history, or two when the
 * chooser stood in between; the count travels in the history entry's state (`steps`), so it
 * survives a reload. A form opened directly (a pasted link) has nothing behind it and ends on
 * `fallback`. The toast that confirms a save is queued before leaving: a form has no place to draw
 * it, the screen it returns to does.
 *
 * A form is left once. Whatever asks again (a second tap, the back arrow while a save is still on
 * its way, the answer of that save after the arrow) only shows its toast: a second step back
 * would leave the screen the form was opened from. The page of a form and the form inside it
 * share one `useLeave`, so the page's arrow and the form's save count as the same leaving. A page
 * that goes away by another way (the phone's back gesture, the browser's Back) has been left too:
 * a save that answers afterwards must not step back from the screen the athlete is on by then.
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

export interface Leave {
  /** The back arrow: one step, whatever the form was opened from. */
  back: () => void
  /** After a save or a delete: the screen the form was opened from, with the toast shown there. */
  done: (message?: Message) => void
}

const LEAVE: InjectionKey<Leave> = Symbol('body-leave')

/** `fallback`: where a form with nothing behind it ends. Inside a page that has its own `useLeave`, the page's is used. */
export function useLeave(fallback: MaybeRefOrGetter<RouteLocationRaw>): Leave {
  const shared = inject(LEAVE, null)
  if (shared) return shared
  const router = useRouter()
  let left = false

  function back(): void {
    if (left) return
    left = true
    if (cameFromApp()) router.back()
    else void router.replace(toValue(fallback))
  }

  function done(message?: Message): void {
    if (message) toast(message)
    if (left) return
    left = true
    if (cameFromApp()) router.go(-formSteps())
    else void router.replace(toValue(fallback))
  }

  onBeforeUnmount(() => {
    left = true
  })

  const leave: Leave = { back, done }
  provide(LEAVE, leave)
  return leave
}
