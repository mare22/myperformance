import axios from 'axios'
import { computed, readonly, ref, watch } from 'vue'
import { http } from '../api/http'
import { queryClient } from '../api/queryClient'
import { isStrengthWrite } from '../api/strength/writes'
import { useAuthStore } from '../stores/auth'
import {
  createOutbox,
  idbAvailable,
  idbStore,
  isRetryable,
  memoryStore,
  type Outbox,
  type OutboxEntry,
  type OutboxRequest,
  type OutboxState,
  type OutboxStore,
  type SendResult,
  type SubmitResult,
} from './outbox'

/**
 * The app's outbox (lib/outbox.ts is the core): IndexedDB when the browser has it (memory
 * otherwise: the writes then live as long as the tab), sent through the one HTTP client, entries
 * owned by the signed-in user, every landed write refetching the query keys it names, and rounds
 * started on `online`, on `visibilitychange` (back to the front) and at launch. A kept strength
 * write the app no longer makes is deleted at launch (`known`).
 *
 *   import { submitWrite, useOutbox } from '@/lib/useOutbox'
 *   const r = await submitWrite({ method: 'POST', url: '/nutrition/meals', scope: 'nutrition',
 *     body: { client_id, kind: 'quick', kcal: 420 }, invalidate: [['nutrition', 'diary']] })
 *   if (r.status === 'sent') use(r.data) else showWaiting()   // OutboxRejected on a 4xx
 *
 *   const { pending, failed } = useOutbox()   // "N waiting to be sent", per scope in byScope
 *
 * Mutations in api/nutrition (and the strength module's) go through submitWrite; nothing writes
 * food, sets or a check-in past it.
 */

const stateRef = ref<OutboxState>({ pending: 0, failed: 0, sending: false, byScope: {} })
let instance: Outbox | null = null
let started = false

/** A store that becomes IndexedDB or memory once the probe has answered. */
function deferredStore(): OutboxStore {
  const ready: Promise<OutboxStore> = idbAvailable().then((ok) => (ok ? idbStore() : memoryStore()))
  return {
    all: () => ready.then((s) => s.all()),
    put: (e) => ready.then((s) => s.put(e)),
    delete: (id) => ready.then((s) => s.delete(id)),
  }
}

async function send(entry: OutboxEntry): Promise<SendResult> {
  try {
    const res = await http.request({ method: entry.method, url: entry.url, data: entry.body ?? undefined })
    return { ok: true, status: res.status, data: res.data }
  } catch (error) {
    if (axios.isAxiosError(error)) {
      const status = error.response?.status ?? null
      const raw = (error.response?.data as { code?: unknown } | undefined)?.code
      const code = typeof raw === 'string' ? raw : null
      return { ok: false, status, code, retry: isRetryable(status, code), data: error.response?.data }
    }
    return { ok: false, status: null, code: null, retry: true }
  }
}

function currentOwner(): number | null {
  try {
    return useAuthStore().user?.id ?? null
  } catch {
    return null // no Pinia yet (outside the app)
  }
}

/**
 * Whether the app still makes such a write. The strength module lists every write it sends
 * (api/strength/writes.ts); the other scopes are not checked.
 */
function known(entry: OutboxEntry): boolean {
  return entry.scope !== 'strength' || isStrengthWrite(entry.method, entry.url, entry.body)
}

/** The app's one outbox (made on first use). */
export function outbox(): Outbox {
  if (instance) return instance
  instance = createOutbox({
    store: deferredStore(),
    send,
    currentOwner,
    known,
    onSent(entry) {
      for (const key of entry.invalidate ?? []) void queryClient.invalidateQueries({ queryKey: key })
    },
  })
  instance.subscribe((s) => {
    stateRef.value = s
  })
  return instance
}

/** Start the rounds: at launch, back online, back to the front. Idempotent. */
export function startOutbox(): void {
  if (started || typeof window === 'undefined') return
  started = true
  const box = outbox()
  void box.load().then(() => box.flush())
  window.addEventListener('online', () => void box.flush(true))
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') void box.flush()
  })
  try {
    // counts and rounds are per signed-in user: a sign-in sends what that user left waiting
    watch(
      () => useAuthStore().user?.id ?? null,
      () => {
        box.refresh()
        void box.flush(true)
      },
    )
  } catch {
    // no Pinia yet: the next start-up watches
  }
}

/** Keep a write and send it now if the network allows (see Outbox.submit). */
export function submitWrite(request: OutboxRequest): Promise<SubmitResult> {
  startOutbox()
  return outbox().submit(request)
}

/** Pending / failed counts (for "N waiting to be sent"), per scope, and the entries themselves. */
export function useOutbox() {
  startOutbox()
  const box = outbox()
  const state = readonly(stateRef)
  return {
    state,
    pending: computed(() => stateRef.value.pending),
    failed: computed(() => stateRef.value.failed),
    sending: computed(() => stateRef.value.sending),
    scope: (name: string) => computed(() => stateRef.value.byScope[name] ?? { pending: 0, failed: 0 }),
    entries: () => box.entries(),
    discard: (id: string) => box.discard(id),
    flush: () => box.flush(true),
    /** after a sign-in or sign-out: counts are per user */
    refresh: () => box.refresh(),
  }
}
