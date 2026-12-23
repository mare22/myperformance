import { computed, onBeforeUnmount, reactive, ref } from 'vue'

/**
 * The rest timer between sets (theme `.mp-sets__rest`): it starts when a set is logged and counts
 * the time since, against the rest the athlete picked for that movement (this device only: a
 * convenience, not data - localStorage, wrapped, with a default when it is missing).
 */
export const REST_CHOICES = [60, 90, 120, 180, 300] as const
const DEFAULT_REST = 120
const SHOW_FOR = 15 * 60

export function restTarget(ref: string | null): number {
  if (!ref) return DEFAULT_REST
  try {
    const v = Number(localStorage.getItem(`mp.strength.rest.${ref}`))
    return (REST_CHOICES as readonly number[]).includes(v) ? v : DEFAULT_REST
  } catch {
    return DEFAULT_REST
  }
}
export function setRestTarget(ref: string | null, seconds: number): void {
  if (!ref) return
  try {
    localStorage.setItem(`mp.strength.rest.${ref}`, String(seconds))
  } catch {
    // private window: the default stays
  }
}

/** the last logged set per session: which movement, when (survives leaving the screen) */
const started = reactive(new Map<string, { exercise: string; ref: string | null; at: number }>())

function clock(s: number): string {
  const m = Math.floor(s / 60)
  return `${m}:${String(s % 60).padStart(2, '0')}`
}

export function useRestTimer(session: () => string | null) {
  const now = ref(Date.now())
  const tick = window.setInterval(() => (now.value = Date.now()), 1000)
  onBeforeUnmount(() => window.clearInterval(tick))

  function start(exercise: string, movementRef: string | null): void {
    const key = session()
    if (key) started.set(key, { exercise, ref: movementRef, at: Date.now() })
  }

  /** The rest row for one exercise card, or null (another movement is resting, or it is over). */
  function restFor(exercise: string, of: (target: string) => string) {
    const key = session()
    const s = key ? started.get(key) : undefined
    if (!s || s.exercise !== exercise) return null
    const elapsed = Math.max(0, Math.floor((now.value - s.at) / 1000))
    if (elapsed > SHOW_FOR) return null
    const target = restTarget(s.ref)
    return { progress: Math.min(1, elapsed / target), time: clock(elapsed), of: of(clock(target)) }
  }

  return { start, restFor, active: computed(() => !!session() && started.has(session()!)) }
}
