import { computed, inject, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, watch, type ComputedRef, type InjectionKey } from 'vue'
import { useI18n } from 'vue-i18n'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import {
  keptSession,
  namesSession,
  refusedWrites,
  stillStands,
  useActivityStrengthQuery,
  useCreateSessionMutation,
  useDeleteSessionMutation,
  useReplaceExercisesMutation,
  type CardCount,
  type ExerciseCard,
  type ExerciseOption,
  type RowRef,
  type StrengthView,
} from '../../../api/strength'
import {
  addSet,
  cardOf,
  changeCard,
  changeMovement,
  editCards,
  exercisesBody,
  firstEmpty,
  isChanged,
  keysAfter,
  leaveField,
  moveCard,
  newCard,
  onLines,
  placeOf,
  removeCard,
  removeSet,
  restore,
  sameExercises,
  setCount,
  setSide,
  typeInto,
  type EditCard,
  type Removed,
  type SetField,
} from '../../../lib/exerciseCards'
import { OutboxRejected, type OutboxEntry } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import { useOutbox } from '../../../lib/useOutbox'
import { liftName } from '../../strength/strength'
import { DESKTOP, useMedia } from '../useMedia'

/**
 * The exercises of one gym activity, shared by the section on its page (ExercisesSection), the
 * editor that takes the whole phone screen (ExerciseEditorScreen) and the editor's dialogs. Made
 * once by the activity screen (`provideExercises`), so an edit survives a turn of the phone past
 * the width where the two layouts change places.
 *
 * - **What is drawn** is the session as the server has it, or what was written here offline and
 *   still waits in the outbox over it.
 * - **Editing** is the address `?edit=exercises`, one step in the history: Back leaves it, and so
 *   do Cancel, Escape and a save. Leaving with changes asks first. Nothing is written before Save,
 *   which is one write of all the exercises.
 * - **While a write is on its way** the editor can be neither changed nor left: Cancel and Escape
 *   wait, and Back goes on by itself once the answer is here.
 * - **A session that changed meanwhile** (the coach answered, another device saved) refuses the
 *   save: the numbers typed here stay, and the next Save writes them over the new session. When only
 *   this device's own earlier write stood in between, the save goes out again without a word.
 * - **Which cards are open** is kept in the history entry of the page, so Back from an exercise's
 *   history finds the page as it was left.
 */

/** Why the last save did not go through while the numbers stay in the editor. */
export type Conflict = 'changed' | 'deleted'

export interface EditorHost {
  /** give a field of a card the focus, or without a field the card's "..." button; null = the way to add an exercise */
  focus: (key: string | null, row?: number, field?: SetField) => void
  /** bring a card into view: at the top of the screen, or only as far as needed */
  show: (key: string, block: 'start' | 'nearest') => void
  /** the section only: a place for the focus when the button that opened the editor is gone */
  home?: () => void
}

const OPEN = 'openExercises'
const UNDO_MS = 6000

function createExercises(activityId: () => number, enabled: () => boolean) {
  const { t, te } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const desktop = useMedia(DESKTOP)

  // ------------------------------------------------------------------ what there is
  const query = useActivityStrengthQuery(() => (enabled() ? activityId() : null))
  const box = useOutbox()
  const block = computed(() => query.data.value ?? null)
  /** the outbox's entries are not reactive, their counts are */
  const entries = computed<OutboxEntry[]>(() => (void box.state.value, box.entries()))
  const waiting = computed(() => keptSession(entries.value, activityId(), block.value?.session?.session ?? null))
  const refused = computed(() => refusedWrites(entries.value, activityId(), block.value?.session?.session ?? null))
  const refusals = computed(() => refused.value.length)
  /** what has just gone out: shown until the server's own answer is here, so the old numbers do not come back for a moment */
  const sent = shallowRef<typeof waiting.value>(null)
  watch(
    () => [activityId(), waiting.value, refusals.value] as const,
    ([id, now, n], [was, before, m]) => {
      // one that was refused has not gone out
      if (id !== was || now || n > m) sent.value = null
      else if (before) sent.value = before
    },
    { flush: 'sync' },
  )
  watch(query.dataUpdatedAt, () => (sent.value = null))
  const kept = computed(() => waiting.value ?? sent.value)
  // a write refused after it waited: the session is not what this screen thinks
  watch(refusals, (n, was) => n > was && void query.refetch({ cancelRefetch: false }))
  /** the server's session, unless it was deleted here and the delete still waits */
  const session = computed(() => {
    const own = block.value?.session ?? null
    return own && stillStands(kept.value, own.session) ? own : null
  })
  const cards = computed<ExerciseCard[]>(() => kept.value?.cards ?? (session.value?.session.status === 'parsed' ? session.value.cards : []))
  /** the athlete's own sentence, to be read beside the cards; a session written by hand has none */
  const words = computed(() => {
    const own = session.value?.session
    return kept.value?.sentence ?? (own && !own.manual ? own.sentence.trim() || null : null)
  })
  /** the exercises on file: a session the coach has only half read may have some already */
  const filed = computed<ExerciseCard[]>(() => kept.value?.cards ?? session.value?.cards ?? [])
  /**
   * What the section shows: `write` = nothing is written yet, `words` = a sentence without its sets
   * yet, `cards`, `empty` = processed, and no exercise came out of it.
   */
  const stage = computed<'write' | 'words' | 'cards' | 'empty'>(() => {
    if (kept.value?.cards) return 'cards'
    if (kept.value?.sentence) return 'words'
    if (!session.value) return 'write'
    if (session.value.session.status !== 'parsed') return 'words'
    return cards.value.length ? 'cards' : 'empty'
  })

  // ------------------------------------------------------------------ reading: which cards are open
  const open = ref<ReadonlySet<string>>(new Set())
  const picked = ref<string | null>(null)
  const wordsOpen = ref(false)
  /** the exercise that stands open beside the list: the chosen one, else the first */
  const current = computed(() => cards.value.find((card) => card.key === picked.value) ?? cards.value[0] ?? null)
  const allOpen = computed(() => cards.value.length > 0 && cards.value.every((card) => open.value.has(card.key)))

  function setOpen(key: string, on: boolean): void {
    const next = new Set(open.value)
    if (on) next.add(key)
    else next.delete(key)
    open.value = next
  }
  function toggleAll(): void {
    open.value = new Set(allOpen.value ? [] : cards.value.map((card) => card.key))
  }

  const editing = computed(() => enabled() && route.query.edit === 'exercises')
  watch(
    activityId,
    () => {
      const left = (window.history.state as Record<string, unknown> | null)?.[OPEN] as { open?: string[]; picked?: string | null } | undefined
      open.value = new Set(left?.open ?? [])
      picked.value = left?.picked ?? null
      wordsOpen.value = false
    },
    { immediate: true },
  )
  watch([open, picked, editing], () => {
    // the editor is an entry of its own: what is open belongs to the page behind it
    if (!editing.value) window.history.replaceState({ ...window.history.state, [OPEN]: { open: [...open.value], picked: picked.value } }, '')
  })

  // ------------------------------------------------------------------ the editor
  const edits = shallowRef<EditCard[]>([])
  const before = shallowRef<EditCard[]>([])
  /** the session a save writes to: null = there is none yet, the save makes it */
  const target = shallowRef<{ row: RowRef; version: number } | null>(null)
  const started = ref(false)
  const chosen = ref<string | null>(null)
  const invalid = ref<{ key: string; row: number; field: SetField } | null>(null)
  const conflict = ref<Conflict | null>(null)
  const picker = ref<{ open: boolean; change: string | null; search: string }>({ open: false, change: null, search: '' })
  const discardOpen = ref(false)
  const deleteOpen = ref(false)
  const saving = ref(false)
  const deleting = ref(false)
  /** a write is on its way: until its answer is here nothing can be changed, and the editor cannot be left */
  const busy = computed(() => saving.value || deleting.value)

  const dirty = computed(() => started.value && isChanged(edits.value, before.value))
  const drawn: ComputedRef<ExerciseCard[]> = computed(() => edits.value.map(cardOf))
  const edited = computed(() => edits.value.find((card) => card.key === chosen.value) ?? edits.value[0] ?? null)

  /** the layouts on the page, the one on top last: the section first, the phone's editor over it */
  const hosts: EditorHost[] = []
  const host = (): EditorHost | undefined => hosts[hosts.length - 1]
  let opener: HTMLElement | null = null
  /** what the editor opens with, when that is not the session as it stands */
  let draft: { cards: ExerciseCard[]; entry: OutboxEntry } | null = null
  let startAt: { key: string | null; pick: boolean } = { key: null, pick: false }
  let undo: (() => void) | null = null
  /** the write on its way: whether it went through */
  let writing: Promise<boolean> | null = null
  /** says why it was refused, once the editor can be touched again */
  let refusal: () => void = () => {}
  /** a navigation is leaving the editor already (Back, a link): nothing else has to close it */
  let leaving = false
  let asked: { promise: Promise<boolean>; answer: (leave: boolean) => void } | null = null

  function currentTarget(): { row: RowRef; version: number } | null {
    const own = session.value?.session
    // a session made here and not on the server yet starts at version 1
    if (kept.value?.row) return { row: kept.value.row, version: own?.version ?? 1 }
    return own ? { row: own.id, version: own.version } : null
  }
  const lineIds = () => new Set((session.value?.exercises ?? []).map((line) => line.id))

  /** Take the session as it stands now for what a save is compared with and written to. */
  function rebase(): void {
    before.value = editCards(filed.value)
    target.value = currentTarget()
  }

  watch(
    () => editing.value && block.value !== null,
    async (on) => {
      if (!on) {
        if (started.value) end()
        return
      }
      rebase()
      edits.value = draft ? onLines(editCards(draft.cards), lineIds()) : before.value
      chosen.value = startAt.key ?? edits.value[0]?.key ?? null
      started.value = true
      await nextTick()
      const key = startAt.key
      if (key !== null && edits.value.some((card) => card.key === key)) {
        host()?.show(key, 'start')
        host()?.focus(key)
      } else if (!desktop.value) window.scrollTo(0, 0)
      if (startAt.pick) addExercise()
    },
    { immediate: true },
  )

  /** Open the editor: at an exercise, with the picker for a session that has none, or with sets that were refused earlier. */
  function edit(at: { key?: string; pick?: boolean; from?: OutboxEntry } = {}): void {
    opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    startAt = { key: at.key ?? (desktop.value ? (current.value?.key ?? null) : null), pick: at.pick ?? false }
    const saved = (at.from?.view as StrengthView | undefined)?.cards
    draft = at.from && saved ? { cards: saved, entry: at.from } : null
    void router.push({ query: { ...route.query, edit: 'exercises' } })
  }

  function dropUndo(): void {
    undo?.()
    undo = null
  }

  function end(): void {
    started.value = false
    dropUndo()
    answerDiscard(true)
    draft = null
    startAt = { key: null, pick: false }
    invalid.value = null
    conflict.value = null
    picker.value = { open: false, change: null, search: '' }
    deleteOpen.value = false
    leaving = false
    edits.value = []
    before.value = []
    const back = opener
    opener = null
    void nextTick(() => (back?.isConnected ? back.focus({ preventScroll: true }) : hosts[0]?.home?.()))
  }

  /** One step back in the history, to the page the editor was opened from; a pasted address has none. */
  function close(): void {
    // saved, dropped or never changed: nothing is left to ask about
    before.value = edits.value
    const back = (window.history.state as { back?: unknown } | null)?.back
    const from = typeof back === 'string' ? router.resolve(back) : null
    if (from && from.path === route.path && from.query.edit === undefined) router.back()
    else void router.replace({ query: { ...route.query, edit: undefined } })
  }

  /** Whether the editor may be left: at once without changes, after a write that goes through, else as the athlete answers. */
  function mayLeave(): boolean | Promise<boolean> {
    if (writing) return writing.then((done) => done || mayLeave())
    if (!dirty.value) return true
    if (!asked) {
      let answer: (leave: boolean) => void = () => {}
      const promise = new Promise<boolean>((resolve) => (answer = resolve))
      asked = { promise, answer }
      discardOpen.value = true
    }
    return asked.promise
  }
  function answerDiscard(leave: boolean): void {
    discardOpen.value = false
    asked?.answer(leave)
    asked = null
  }
  async function cancel(): Promise<void> {
    if (busy.value) return
    leaving = false
    if ((await mayLeave()) && !leaving && started.value) close()
  }
  function guard(to: { path: string; query: Record<string, unknown> }): boolean | Promise<boolean> {
    if (!started.value || (to.path === route.path && to.query.edit === 'exercises')) return true
    leaving = true
    return mayLeave()
  }
  onBeforeRouteUpdate(guard)
  onBeforeRouteLeave(guard)

  /** Escape leaves the editor; a menu, a sheet and a question over it take the key for themselves. */
  function onKey(event: KeyboardEvent): void {
    if (event.key === 'Escape' && !event.defaultPrevented && started.value && !picker.value.open && !discardOpen.value && !deleteOpen.value) void cancel()
  }
  onMounted(() => window.addEventListener('keydown', onKey))
  onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey)
    dropUndo()
  })

  // ------------------------------------------------------------------ edits
  const change = (key: string, to: (card: EditCard) => EditCard) => {
    edits.value = changeCard(edits.value, key, to)
    if (invalid.value?.key === key) invalid.value = null
  }
  const setCountOf = (key: string, count: CardCount) => change(key, (card) => setCount(card, count))
  const setSideOf = (key: string, on: boolean) => change(key, (card) => setSide(card, on))
  const type = (key: string, row: number, field: SetField, text: string) => change(key, (card) => typeInto(card, row, field, text))
  const leaveCell = (key: string, row: number, field: SetField) => {
    edits.value = changeCard(edits.value, key, (card) => leaveField(card, row, field))
  }
  const addSetTo = (key: string) => change(key, addSet)

  async function move(key: string, by: -1 | 1): Promise<void> {
    edits.value = moveCard(edits.value, key, by)
    await nextTick()
    host()?.focus(key)
    host()?.show(key, 'nearest')
  }

  /** Say what is gone and offer it back; one thing at a time, the last one. */
  function offerUndo(title: string, removed: Removed): void {
    dropUndo()
    undo = toast({
      title,
      duration: UNDO_MS,
      action: {
        label: t('strength.card.undo'),
        run: () => {
          edits.value = restore(edits.value, removed)
          const key = 'card' in removed ? removed.card.key : removed.from
          chosen.value = key
          void nextTick(() => {
            host()?.focus(key)
            host()?.show(key, 'nearest')
          })
        },
      },
    })
  }
  async function remove(key: string): Promise<void> {
    const at = edits.value.findIndex((card) => card.key === key)
    const { cards: rest, removed } = removeCard(edits.value, key)
    if (!removed || !('card' in removed)) return
    edits.value = rest
    // the one that took its place stands open and has the focus
    const next = rest[Math.min(at, rest.length - 1)]?.key ?? null
    if (chosen.value === key) chosen.value = next
    offerUndo(t('strength.card.removed', { name: liftName(removed.card.movement) }), removed)
    await nextTick()
    host()?.focus(next)
  }
  async function removeRow(key: string, row: number): Promise<void> {
    if (edits.value.find((card) => card.key === key)?.sets.length === 1) return remove(key)
    const { cards: rest, removed } = removeSet(edits.value, key, row)
    if (!removed) return
    edits.value = rest
    if (invalid.value?.key === key) invalid.value = null
    offerUndo(t('strength.card.setDeleted', { n: row + 1 }), removed)
  }

  // ------------------------------------------------------------------ the picker
  function addExercise(): void {
    picker.value = { open: true, change: null, search: '' }
  }
  function changeExercise(key: string, search = ''): void {
    picker.value = { open: true, change: key, search }
  }
  /** The picker left without a choice, over an editor that has nothing else to show: back to the page. */
  function leavePicker(): void {
    picker.value = { ...picker.value, open: false }
    if (!edits.value.length && !dirty.value) close()
  }
  async function pick(option: ExerciseOption | string): Promise<void> {
    const at = picker.value.change
    picker.value = { ...picker.value, open: false }
    if (at !== null) {
      change(at, (card) => changeMovement(card, option))
      return
    }
    const card = newCard(option)
    edits.value = [...edits.value, card]
    chosen.value = card.key
    await nextTick()
    // after the sheet has given the focus back
    await nextTick()
    host()?.show(card.key, 'nearest')
    host()?.focus(card.key, 0, 'count')
  }

  // ------------------------------------------------------------------ writing
  const create = useCreateSessionMutation()
  const replace = useReplaceExercisesMutation()
  const destroy = useDeleteSessionMutation()

  const say = (code: string) => toast({ title: code && te(`strength.errors.${code}`) ? t(`strength.errors.${code}`) : t('strength.errors.failed'), tone: 'watch', icon: 'fill-warning-circle' })

  /** Whether a write went through (or waits on this device for a signal), sent once more when only this device's own earlier one stood in its way. */
  async function delivered(write: () => Promise<void>): Promise<boolean> {
    for (let again = false; ; again = true) {
      try {
        await write()
        before.value = edits.value
        return true
      } catch (error) {
        if (!(await onlyOwnBetween(error, again))) return false
      }
    }
  }

  /** The write on its way is known to `mayLeave` until its answer is here; then the editor closes, unless a navigation does it. */
  async function send(write: () => Promise<void>, on: typeof saving): Promise<void> {
    on.value = true
    conflict.value = null
    leaving = false
    dropUndo()
    writing = delivered(write).finally(() => {
      writing = null
      on.value = false
    })
    const done = await writing
    deleteOpen.value = false
    if (!done) refusal()
    else if (!leaving && started.value) close()
  }

  async function save(): Promise<void> {
    if (busy.value) return
    if (!edits.value.length) {
      // every exercise removed: what is left to save is no session at all
      if (target.value) deleteOpen.value = true
      return
    }
    const empty = firstEmpty(edits.value)
    if (empty) {
      await point(empty.key, empty.row, 'count')
      say('set_empty')
      return
    }
    await send(writeExercises, saving)
  }

  async function writeExercises(): Promise<void> {
    const list = edits.value
    const view = list.map(cardOf)
    const to = target.value
    const answer = to
      ? await replace.mutateAsync({ id: to.row, input: { version: to.version, exercises: exercisesBody(list) }, activityId: activityId(), cards: view })
      : await create.mutateAsync({ input: { activity_id: activityId(), exercises: exercisesBody(onLines(list, new Set())) }, cards: view })
    if (draft) await box.discard(draft.entry.id)
    // the same cards stand open afterwards, whatever their key has become
    const keys = keysAfter(list, answer?.cards ?? view)
    open.value = new Set([...open.value].flatMap((key) => keys.get(key) ?? []))
    picked.value = (chosen.value && keys.get(chosen.value)) ?? null
  }

  /** Mark a field that cannot be saved and take the athlete to it. */
  async function point(key: string, row: number, field: SetField): Promise<void> {
    invalid.value = { key, row, field }
    chosen.value = key
    await nextTick()
    host()?.show(key, 'nearest')
    host()?.focus(key, row, field)
  }

  /** The session asked for again. False: no answer, also without a connection, where the query would only wait for one. */
  function reread(): Promise<boolean> {
    return new Promise((resolve) => {
      const stop = watch(query.fetchStatus, (status) => status === 'paused' && resolve(false))
      void query.refetch().then(({ isSuccess }) => resolve(isSuccess)).finally(stop)
    })
  }

  /**
   * What to make of a refused write. True = send it once more: the session still says what the
   * editor started from, so only an earlier write of this device stood in between (it landed while
   * the editor was open, or its answer was lost). Otherwise `refusal` says why, over the numbers as they are.
   */
  async function onlyOwnBetween(error: unknown, again: boolean): Promise<boolean> {
    refusal = () => say('')
    if (!(error instanceof OutboxRejected)) return false
    // it is said here, with the numbers still on the screen: nothing is left behind for later
    await box.discard(error.entry.id)
    const { status, data } = error.error
    if (status === 409 || status === 404) {
      // what the session is now is not known: the editor stays as it is, and so does Save
      if (!(await reread())) return false
      const same = target.value !== null && namesSession(String(target.value.row), session.value?.session ?? null) && sameExercises(editCards(filed.value), before.value)
      rebase()
      edits.value = onLines(edits.value, lineIds())
      if (same && !again) return true
      refusal = () => (conflict.value = target.value ? 'changed' : 'deleted')
      return false
    }
    const errors = Object.entries((data as { errors?: Record<string, string[]> } | undefined)?.errors ?? {})
    const [path, codes] = errors[0] ?? ['', []]
    refusal = () => {
      say(codes[0] ?? '')
      void showRefused(path)
    }
    return false
  }

  /** Take the athlete to what a refusal speaks of: a field, the card, or the choice of another exercise for it. */
  async function showRefused(path: string): Promise<void> {
    const place = placeOf(path)
    const card = place ? edits.value[place.card] : undefined
    if (!place || !card) return
    if (place.row !== null) return point(card.key, place.row, place.field)
    chosen.value = card.key
    if (place.named) return changeExercise(card.key, card.movement.name)
    await nextTick()
    host()?.show(card.key, 'start')
    host()?.focus(card.key)
  }

  /** The session as it is now, in place of what was typed over the old one. */
  function takeTheirs(): void {
    // what the last removal offers back belongs to the exercises that go
    dropUndo()
    edits.value = before.value
    chosen.value = edits.value[0]?.key ?? null
    conflict.value = null
    if (!edits.value.length) close()
    else void nextTick(() => chosen.value && host()?.focus(chosen.value))
  }

  async function deleteSession(): Promise<void> {
    if (!target.value || busy.value) return
    await send(async () => {
      const to = target.value
      if (to) await destroy.mutateAsync({ id: to.row, version: to.version, activityId: activityId() })
    }, deleting)
  }

  return {
    activityId,
    desktop,
    query,
    block,
    session,
    /** a write still waits to be sent */
    waiting: computed(() => waiting.value !== null),
    kept,
    refused,
    discardWrite: (entry: OutboxEntry) => box.discard(entry.id),
    cards,
    words,
    stage,
    // reading
    open,
    setOpen,
    allOpen,
    toggleAll,
    current,
    choose: (key: string) => (picked.value = key),
    wordsOpen,
    // the editor
    editing: started,
    edit,
    cancel,
    save,
    saving,
    busy,
    dirty,
    edits,
    drawn,
    edited,
    chooseEdit: (key: string) => (chosen.value = key),
    invalid,
    conflict,
    takeTheirs,
    filed,
    /** there is a session to delete */
    exists: computed(() => target.value !== null),
    setCount: setCountOf,
    setSide: setSideOf,
    type,
    leaveCell,
    addSet: addSetTo,
    removeRow,
    move,
    remove,
    picker,
    addExercise,
    changeExercise,
    pick,
    leavePicker,
    discardOpen,
    answerDiscard,
    deleteOpen,
    deleting,
    deleteSession,
    say,
    /** the layout on screen says how it shows and focuses its cards */
    attach(to: EditorHost): () => void {
      if (to.home) hosts.unshift(to)
      else hosts.push(to)
      return () => void hosts.splice(hosts.indexOf(to), 1)
    },
  }
}

export type ExercisesContext = ReturnType<typeof createExercises>

const KEY: InjectionKey<ExercisesContext> = Symbol('exercises')

/** Once, in the setup of the activity screen: the route guards of the editor belong to it. */
export function provideExercises(activityId: () => number, enabled: () => boolean): ExercisesContext {
  const context = createExercises(activityId, enabled)
  provide(KEY, context)
  return context
}

export function useExercises(): ExercisesContext {
  const context = inject(KEY, null)
  if (!context) throw new Error('useExercises() outside a screen that called provideExercises()')
  return context
}
