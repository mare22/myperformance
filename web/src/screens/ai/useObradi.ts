import { useQueryClient } from '@tanstack/vue-query'
import { computed, inject, provide, ref, watch, type InjectionKey, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  aiKeys,
  invalidateAfterObradi,
  useAiSettingsQuery,
  useCancelRunMutation,
  useObradiAllMutation,
  useObradiMealMutation,
  useObradiRunsQuery,
  useObradiStrengthMutation,
  type AiRun,
} from '../../api/ai'
import { toApiError } from '../../api/errors'
import { toast } from '../../lib/toast'

/**
 * "Obradi" on any screen: the coach costs a waiting meal or parses a
 * waiting gym sentence where it stands. One instance per screen (provideObradi), shared by its
 * rows (useObradi):
 *  - what each item's strip says: `idle` (Obradi), `queued` (its place in line), `running`,
 *    `needs_input` (the item's own question, from its payload), `failed` (the last run's reason);
 *    a parsed item has no strip - its numbers stand where the sentence was;
 *  - the runs come from one list (GET /ai/obradi), polled while any is active - no stream per
 *    row (php-fpm holds few); when a run ends the diary and the gym log are refetched, a short
 *    toast says how it went, and the meal's new rows glow once (`fresh`);
 *  - without AI set up (no provider or no credential) the button opens the sheet that says how
 *    to turn it on (`setupOpen`), and a run the server refuses for that reason does the same.
 */

export type ObradiKind = 'meal' | 'strength'
export type ObradiState = 'idle' | 'queued' | 'running' | 'needs_input' | 'failed'

/** The few fields of a meal or a gym session the strip reads. */
export interface ObradiItem {
  id: number
  status: 'pending' | 'needs_input' | 'parsed' | string
  question: string | null
  sentence?: string | null
  updated_at?: string | null
}

export interface ObradiView {
  state: ObradiState | null
  run: AiRun | null
  /** the run is being asked for (the tap is on its way) */
  busy: boolean
}

interface ObradiContext {
  viewOf(kind: ObradiKind, item: ObradiItem | null | undefined): ObradiView
  start(kind: ObradiKind, item: ObradiItem): Promise<void>
  answer(kind: ObradiKind, item: ObradiItem, text: string): Promise<void>
  cancel(run: AiRun): Promise<void>
  all(date: string | null, kinds: ('meals' | 'strength')[]): Promise<void>
  /** an item processed in this session: its rows glow once */
  fresh(kind: ObradiKind, id: number): boolean
  ready: Ref<boolean | null>
  setupOpen: Ref<boolean>
  allBusy: Ref<boolean>
}

const KEY: InjectionKey<ObradiContext> = Symbol('obradi')

export function provideObradi(): ObradiContext {
  const ctx = createObradi()
  provide(KEY, ctx)
  return ctx
}

export function useObradi(): ObradiContext {
  const ctx = inject(KEY, null)
  if (!ctx) throw new Error('useObradi() outside a screen that called provideObradi()')
  return ctx
}

function createObradi(): ObradiContext {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const settings = useAiSettingsQuery()
  const runs = useObradiRunsQuery()
  const meal = useObradiMealMutation()
  const strength = useObradiStrengthMutation()
  const cancelRun = useCancelRunMutation()
  const everything = useObradiAllMutation()

  const ready = computed<boolean | null>(() => (settings.data.value ? settings.data.value.ready : settings.isError.value ? true : null))
  const setupOpen = ref(false)
  const asking = ref(new Set<string>())
  const fresh = ref(new Set<string>())
  /** runs started (or seen active) on this screen: their end is said in a toast */
  const watched = new Map<number, AiRun>()
  /** runs started here that the list has not caught up with yet */
  const local = ref(new Map<string, AiRun>())

  const key = (kind: ObradiKind, id: number) => `${kind}:${id}`

  /** the latest run of each item, from the list (and the answers to this screen's own taps) */
  const latest = computed(() => {
    const out = new Map<string, AiRun>()
    for (const run of runs.data.value?.runs ?? []) {
      if (!run.subject) continue
      const k = `${run.subject.type === 'meal' ? 'meal' : 'strength'}:${run.subject.id}`
      const had = out.get(k)
      if (!had || had.id < run.id) out.set(k, run)
    }
    for (const [k, run] of local.value) {
      const had = out.get(k)
      if (!had || had.id < run.id) out.set(k, run)
    }
    return out
  })

  // a run that was active and has ended: refetch what it changed, say how it went
  watch(
    () => runs.data.value?.runs,
    (list) => {
      const done: AiRun[] = []
      for (const run of list ?? []) {
        if (run.active) {
          if (!watched.has(run.id)) watched.set(run.id, run)
          continue
        }
        if (!watched.has(run.id)) continue
        watched.delete(run.id)
        done.push(run)
      }
      if (done.length) ended(done)
      // a run of this screen that the list dropped (cancelled while queued, old): forget it
      for (const [k, run] of local.value) if (list?.some((r) => r.id === run.id)) local.value.delete(k)
    },
  )

  /** Runs that ended since the last look: one toast per outcome (Obradi sve ends many at once). */
  function ended(done: AiRun[]): void {
    invalidateAfterObradi(qc)
    const kindOf = (run: AiRun): ObradiKind => (run.kind === 'obradi_meal' ? 'meal' : 'strength')
    const outcomeOf = (run: AiRun) => run.obradi?.outcome ?? (run.status === 'succeeded' ? 'parsed' : 'failed')
    const parsed = done.filter((r) => outcomeOf(r) === 'parsed')
    const asked = done.filter((r) => outcomeOf(r) === 'needs_input')
    const failed = done.filter((r) => outcomeOf(r) === 'failed' && r.obradi?.reason !== 'cancelled' && r.status !== 'cancelled')
    const glow = parsed.filter((r) => r.subject).map((r) => key(kindOf(r), r.subject!.id))
    if (glow.length) {
      fresh.value = new Set([...fresh.value, ...glow])
      setTimeout(() => {
        const next = new Set(fresh.value)
        for (const k of glow) next.delete(k)
        fresh.value = next
      }, 4000)
    }
    const one = (list: AiRun[]) => (list.length === 1 ? kindOf(list[0]!) : list.every((r) => kindOf(r) === 'meal') ? 'meal' : 'strength')
    if (parsed.length === 1) {
      toast({ title: t(`obradi.toast.parsed.${one(parsed)}`), text: parsed[0]!.obradi?.question ? t('obradi.toast.withQuestion') : undefined, tone: 'ok' })
    } else if (parsed.length > 1) {
      toast({ title: t('obradi.toast.parsedMany', { n: parsed.length }, parsed.length), tone: 'ok' })
    }
    if (asked.length === 1) toast({ title: t(`obradi.toast.question.${one(asked)}`), tone: 'coach' })
    else if (asked.length > 1) toast({ title: t('obradi.toast.questionMany', { n: asked.length }, asked.length), tone: 'coach' })
    if (failed.length === 1) toast({ title: t(`obradi.toast.failed.${one(failed)}`), text: reasonText(failed[0]!), tone: 'watch' })
    else if (failed.length > 1) toast({ title: t('obradi.toast.failedMany', { n: failed.length }, failed.length), tone: 'watch' })
  }

  /** why it failed, as a sentence of its own (the reasons are written to follow "Nije obrađeno:") */
  function reasonText(run: AiRun | null): string {
    const reason = run?.obradi?.reason ?? run?.error?.kind ?? 'internal'
    const text = te(`obradi.reason.${reason}`) ? t(`obradi.reason.${reason}`) : t('obradi.reason.internal')
    return text.charAt(0).toUpperCase() + text.slice(1)
  }

  function viewOf(kind: ObradiKind, item: ObradiItem | null | undefined): ObradiView {
    if (!item || item.id <= 0) return { state: null, run: null, busy: false }
    const k = key(kind, item.id)
    const run = latest.value.get(k) ?? null
    const busy = asking.value.has(k)
    if (run?.active) return { state: run.status === 'queued' ? 'queued' : 'running', run, busy }
    if (item.status === 'parsed') return { state: null, run, busy }
    // the run wrote the item and the screen has not refetched it yet: no button flashing back
    if (run?.finished_at && (run.obradi?.outcome === 'parsed' || run.obradi?.outcome === 'needs_input') && (!item.updated_at || Date.parse(item.updated_at) < Date.parse(run.finished_at) - 1000)) {
      return { state: item.status === 'needs_input' && item.question ? 'needs_input' : null, run, busy }
    }
    if (item.status === 'needs_input' && item.question) return { state: 'needs_input', run, busy }
    // the last run failed and the item has not changed since: say why (a cancel is no failure)
    if (run && run.obradi?.outcome === 'failed' && run.obradi.reason !== 'cancelled' && run.status !== 'cancelled') {
      const after = !item.updated_at || !run.finished_at || Date.parse(item.updated_at) <= Date.parse(run.finished_at) + 1000
      if (after) return { state: 'failed', run, busy }
    }
    return { state: 'idle', run, busy }
  }

  function refused(error: unknown, kind: ObradiKind): void {
    const e = toApiError(error)
    if (e.code === 'ai_not_configured') {
      setupOpen.value = true
      return
    }
    const code = e.code === 'not_processable' ? 'not_processable' : e.code
    const text = code && te(`obradi.refused.${code}`) ? t(`obradi.refused.${code}`, { s: e.retryAfter ?? 60 }) : t('obradi.refused.other')
    toast({ title: t(`obradi.toast.notStarted.${kind}`), text, tone: 'watch' })
  }

  /** AI not set up as far as this screen knows: ask again (it may have been set up elsewhere since) */
  async function notReady(): Promise<boolean> {
    if (ready.value !== false) return false
    const fresh = await settings.refetch()
    if (fresh.data?.ready) return false
    setupOpen.value = true
    return true
  }

  async function send(kind: ObradiKind, item: ObradiItem, answer?: string): Promise<void> {
    if (await notReady()) return
    const k = key(kind, item.id)
    if (asking.value.has(k)) return
    asking.value = new Set([...asking.value, k])
    try {
      const result = await (kind === 'meal' ? meal : strength).mutateAsync({ id: item.id, ...(answer ? { answer } : {}) })
      local.value = new Map([...local.value, [k, result.run]])
      watched.set(result.run.id, result.run)
      void qc.invalidateQueries({ queryKey: aiKeys.obradi() })
    } catch (error) {
      refused(error, kind)
    } finally {
      const next = new Set(asking.value)
      next.delete(k)
      asking.value = next
    }
  }

  async function cancel(run: AiRun): Promise<void> {
    try {
      const after = await cancelRun.mutateAsync(run.id)
      if (run.subject) local.value = new Map([...local.value, [`${run.subject.type === 'meal' ? 'meal' : 'strength'}:${run.subject.id}`, after]])
      void qc.invalidateQueries({ queryKey: aiKeys.obradi() })
    } catch {
      toast({ title: t('obradi.toast.cancelFailed'), tone: 'watch' })
    }
  }

  const allBusy = ref(false)
  async function all(date: string | null, kinds: ('meals' | 'strength')[]): Promise<void> {
    if (await notReady()) return
    allBusy.value = true
    try {
      const result = await everything.mutateAsync({ ...(date ? { date } : {}), kinds })
      for (const run of [...result.runs, ...result.existing]) watched.set(run.id, run)
      const n = result.runs.length + result.existing.length
      toast({ title: n ? t('obradi.toast.allQueued', { n }, n) : t('obradi.toast.allNothing'), tone: 'coach' })
    } catch (error) {
      refused(error, kinds[0] === 'strength' ? 'strength' : 'meal')
    } finally {
      allBusy.value = false
    }
  }

  return {
    viewOf,
    start: (kind, item) => send(kind, item),
    answer: (kind, item, text) => send(kind, item, text),
    cancel,
    all,
    fresh: (kind, id) => fresh.value.has(key(kind, id)),
    ready,
    setupOpen,
    allBusy,
  }
}

/** What a strip says, in words (shared by every screen's strip). */
export function useObradiWords() {
  const { t, te } = useI18n()
  return {
    text(kind: ObradiKind, view: ObradiView): string {
      const run = view.run
      switch (view.state) {
        case 'queued':
          return run?.queue_position && run.queue_position > 1 ? t('obradi.queued', { n: run.queue_position }) : t('obradi.next')
        case 'running':
          return run?.cancel_requested ? t('obradi.stopping') : t(`obradi.running.${kind}`)
        case 'failed': {
          const reason = run?.obradi?.reason ?? run?.error?.kind ?? 'internal'
          return t('obradi.failed', { why: te(`obradi.reason.${reason}`) ? t(`obradi.reason.${reason}`) : t('obradi.reason.internal') })
        }
        case 'idle':
          return t(`obradi.idle.${kind}`)
        default:
          return ''
      }
    },
    action(view: ObradiView): string | undefined {
      switch (view.state) {
        case 'queued':
          return t('obradi.cancel')
        case 'running':
          return view.run?.cancel_requested ? undefined : t('obradi.stop')
        case 'failed':
          return t('obradi.retry')
        case 'idle':
          return t('obradi.action')
        default:
          return undefined
      }
    },
  }
}

/** A gym session the coach may parse: a typed sentence, still waiting, not entered set by set. */
export function strengthObradiable(
  s: { id: number; status: string; source: string | null; sentence: string | null } | null | undefined,
): boolean {
  return !!s && s.id > 0 && s.status !== 'parsed' && s.source !== 'manual' && !!s.sentence?.trim()
}
