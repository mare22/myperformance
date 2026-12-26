import { useQueryClient } from '@tanstack/vue-query'
import { computed, inject, provide, ref, watch, type InjectionKey, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  aiKeys,
  invalidateAfterProcessing,
  useAiSettingsQuery,
  useCancelRunMutation,
  useProcessAllMutation,
  useProcessMealMutation,
  useProcessingRunsQuery,
  useProcessStrengthMutation,
  type AiRun,
} from '../../api/ai'
import { toApiError } from '../../api/errors'
import { toast } from '../../lib/toast'

/**
 * "Process" on any screen: the coach costs a waiting meal or parses a
 * waiting gym sentence where it stands. One instance per screen (provideProcessing), shared by its
 * rows (useProcessing):
 *  - what each item's strip says: `idle` ("Process"), `queued` (its place in line), `running`,
 *    `needs_input` (the item's own question, from its payload), `failed` (the last run's reason);
 *    a parsed item has no strip - its numbers stand where the sentence was;
 *  - the runs come from one list (GET /ai/processing), polled while any is active - no stream per
 *    row (php-fpm holds few); when a run ends the diary and the gym log are refetched, a short
 *    toast says how it went, and the meal's new rows glow once (`fresh`);
 *  - without AI set up (no provider or no credential) the button opens the sheet that says how
 *    to turn it on (`setupOpen`), and a run the server refuses for that reason does the same.
 */

export type ProcessingKind = 'meal' | 'strength'
export type ProcessingState = 'idle' | 'queued' | 'running' | 'needs_input' | 'failed'

/** The few fields of a meal or a gym session the strip reads. */
export interface ProcessingItem {
  id: number
  status: 'pending' | 'needs_input' | 'parsed' | string
  question: string | null
  sentence?: string | null
  updated_at?: string | null
}

export interface ProcessingView {
  state: ProcessingState | null
  run: AiRun | null
  /** the run is being asked for (the tap is on its way) */
  busy: boolean
}

interface ProcessingContext {
  viewOf(kind: ProcessingKind, item: ProcessingItem | null | undefined): ProcessingView
  start(kind: ProcessingKind, item: ProcessingItem): Promise<void>
  answer(kind: ProcessingKind, item: ProcessingItem, text: string): Promise<void>
  cancel(run: AiRun): Promise<void>
  all(date: string | null, kinds: ('meals' | 'strength')[]): Promise<void>
  /** an item processed in this session: its rows glow once */
  fresh(kind: ProcessingKind, id: number): boolean
  ready: Ref<boolean | null>
  setupOpen: Ref<boolean>
  allBusy: Ref<boolean>
}

const KEY: InjectionKey<ProcessingContext> = Symbol('processing')

export function provideProcessing(): ProcessingContext {
  const ctx = createProcessing()
  provide(KEY, ctx)
  return ctx
}

export function useProcessing(): ProcessingContext {
  const ctx = inject(KEY, null)
  if (!ctx) throw new Error('useProcessing() outside a screen that called provideProcessing()')
  return ctx
}

function createProcessing(): ProcessingContext {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const settings = useAiSettingsQuery()
  const runs = useProcessingRunsQuery()
  const meal = useProcessMealMutation()
  const strength = useProcessStrengthMutation()
  const cancelRun = useCancelRunMutation()
  const everything = useProcessAllMutation()

  const ready = computed<boolean | null>(() => (settings.data.value ? settings.data.value.ready : settings.isError.value ? true : null))
  const setupOpen = ref(false)
  const asking = ref(new Set<string>())
  const fresh = ref(new Set<string>())
  /** runs started (or seen active) on this screen: their end is said in a toast */
  const watched = new Map<number, AiRun>()
  /** runs started here that the list has not caught up with yet */
  const local = ref(new Map<string, AiRun>())

  const key = (kind: ProcessingKind, id: number) => `${kind}:${id}`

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

  /** Runs that ended since the last look: one toast per outcome ("Process all" ends many at once). */
  function ended(done: AiRun[]): void {
    invalidateAfterProcessing(qc)
    const kindOf = (run: AiRun): ProcessingKind => (run.subject?.type === 'meal' ? 'meal' : 'strength')
    const outcomeOf = (run: AiRun) => run.processing?.outcome ?? (run.status === 'succeeded' ? 'parsed' : 'failed')
    const parsed = done.filter((r) => outcomeOf(r) === 'parsed')
    const asked = done.filter((r) => outcomeOf(r) === 'needs_input')
    const failed = done.filter((r) => outcomeOf(r) === 'failed' && r.processing?.reason !== 'cancelled' && r.status !== 'cancelled')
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
      toast({ title: t(`processing.toast.parsed.${one(parsed)}`), text: parsed[0]!.processing?.question ? t('processing.toast.withQuestion') : undefined, tone: 'ok' })
    } else if (parsed.length > 1) {
      toast({ title: t('processing.toast.parsedMany', { n: parsed.length }, parsed.length), tone: 'ok' })
    }
    if (asked.length === 1) toast({ title: t(`processing.toast.question.${one(asked)}`), tone: 'coach' })
    else if (asked.length > 1) toast({ title: t('processing.toast.questionMany', { n: asked.length }, asked.length), tone: 'coach' })
    if (failed.length === 1) toast({ title: t(`processing.toast.failed.${one(failed)}`), text: reasonText(failed[0]!), tone: 'watch' })
    else if (failed.length > 1) toast({ title: t('processing.toast.failedMany', { n: failed.length }, failed.length), tone: 'watch' })
  }

  /** why it failed, as a sentence of its own (the reasons are written to follow "Nije obrađeno:") */
  function reasonText(run: AiRun | null): string {
    const reason = run?.processing?.reason ?? run?.error?.kind ?? 'internal'
    const text = te(`processing.reason.${reason}`) ? t(`processing.reason.${reason}`) : t('processing.reason.internal')
    return text.charAt(0).toUpperCase() + text.slice(1)
  }

  function viewOf(kind: ProcessingKind, item: ProcessingItem | null | undefined): ProcessingView {
    if (!item || item.id <= 0) return { state: null, run: null, busy: false }
    const k = key(kind, item.id)
    const run = latest.value.get(k) ?? null
    const busy = asking.value.has(k)
    if (run?.active) return { state: run.status === 'queued' ? 'queued' : 'running', run, busy }
    if (item.status === 'parsed') return { state: null, run, busy }
    // the run wrote the item and the screen has not refetched it yet: no button flashing back
    if (run?.finished_at && (run.processing?.outcome === 'parsed' || run.processing?.outcome === 'needs_input') && (!item.updated_at || Date.parse(item.updated_at) < Date.parse(run.finished_at) - 1000)) {
      return { state: item.status === 'needs_input' && item.question ? 'needs_input' : null, run, busy }
    }
    if (item.status === 'needs_input' && item.question) return { state: 'needs_input', run, busy }
    // the last run failed and the item has not changed since: say why (a cancel is no failure)
    if (run && run.processing?.outcome === 'failed' && run.processing.reason !== 'cancelled' && run.status !== 'cancelled') {
      const after = !item.updated_at || !run.finished_at || Date.parse(item.updated_at) <= Date.parse(run.finished_at) + 1000
      if (after) return { state: 'failed', run, busy }
    }
    return { state: 'idle', run, busy }
  }

  function refused(error: unknown, kind: ProcessingKind): void {
    const e = toApiError(error)
    if (e.code === 'ai_not_configured') {
      setupOpen.value = true
      return
    }
    const code = e.code === 'not_processable' ? 'not_processable' : e.code
    const text = code && te(`processing.refused.${code}`) ? t(`processing.refused.${code}`, { s: e.retryAfter ?? 60 }) : t('processing.refused.other')
    toast({ title: t(`processing.toast.notStarted.${kind}`), text, tone: 'watch' })
  }

  /** AI not set up as far as this screen knows: ask again (it may have been set up elsewhere since) */
  async function notReady(): Promise<boolean> {
    if (ready.value !== false) return false
    const fresh = await settings.refetch()
    if (fresh.data?.ready) return false
    setupOpen.value = true
    return true
  }

  async function send(kind: ProcessingKind, item: ProcessingItem, answer?: string): Promise<void> {
    if (await notReady()) return
    const k = key(kind, item.id)
    if (asking.value.has(k)) return
    asking.value = new Set([...asking.value, k])
    try {
      const result = await (kind === 'meal' ? meal : strength).mutateAsync({ id: item.id, ...(answer ? { answer } : {}) })
      local.value = new Map([...local.value, [k, result.run]])
      watched.set(result.run.id, result.run)
      void qc.invalidateQueries({ queryKey: aiKeys.processing() })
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
      void qc.invalidateQueries({ queryKey: aiKeys.processing() })
    } catch {
      toast({ title: t('processing.toast.cancelFailed'), tone: 'watch' })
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
      toast({ title: n ? t('processing.toast.allQueued', { n }, n) : t('processing.toast.allNothing'), tone: 'coach' })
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
export function useProcessingWords() {
  const { t, te } = useI18n()
  return {
    text(kind: ProcessingKind, view: ProcessingView): string {
      const run = view.run
      switch (view.state) {
        case 'queued':
          return run?.queue_position && run.queue_position > 1 ? t('processing.queued', { n: run.queue_position }) : t('processing.next')
        case 'running':
          return run?.cancel_requested ? t('processing.stopping') : t(`processing.running.${kind}`)
        case 'failed': {
          const reason = run?.processing?.reason ?? run?.error?.kind ?? 'internal'
          return t('processing.failed', { why: te(`processing.reason.${reason}`) ? t(`processing.reason.${reason}`) : t('processing.reason.internal') })
        }
        case 'idle':
          return t(`processing.idle.${kind}`)
        default:
          return ''
      }
    },
    action(view: ProcessingView): string | undefined {
      switch (view.state) {
        case 'queued':
          return t('processing.cancel')
        case 'running':
          return view.run?.cancel_requested ? undefined : t('processing.stop')
        case 'failed':
          return t('processing.retry')
        case 'idle':
          return t('processing.action')
        default:
          return undefined
      }
    },
  }
}

/** A gym session the coach may parse: a typed sentence, still waiting, not entered set by set. */
export function strengthProcessable(
  s: { id: number; status: string; source: string | null; sentence: string | null } | null | undefined,
): boolean {
  return !!s && s.id > 0 && s.status !== 'parsed' && s.source !== 'manual' && !!s.sentence?.trim()
}
