import { useQueryClient } from '@tanstack/vue-query'
import { computed, reactive, toValue, watch, type MaybeRefOrGetter } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  newClientId,
  strengthKeys,
  useAddExerciseMutation,
  useAddSetMutation,
  useCreateSessionMutation,
  useDeleteExerciseMutation,
  useDeleteSessionMutation,
  useDeleteSetMutation,
  useReorderExercisesMutation,
  useReorderSetsMutation,
  useStrengthSessionQuery,
  useUpdateExerciseMutation,
  useUpdateSessionMutation,
  useUpdateSetMutation,
  type ExerciseInput,
  type ExercisePatch,
  type LastSet,
  type Movement,
  type MovementHit,
  type SessionCreateInput,
  type SessionExercise,
  type SessionPatch,
  type SessionPayload,
  type SetInput,
  type SetPatch,
  type StrengthSet,
} from '../../../api/strength'
import { OutboxRejected } from '../../../lib/outbox'
import { outbox, useOutbox } from '../../../lib/useOutbox'
import { toast } from '../../../lib/toast'
import { liftName } from '../strength'

/**
 * The logger's writes, instant and optimistic.
 *
 * What the screen draws is the server's session (the query, refreshed by every write's answer)
 * with the writes still on their way laid over it: each write is an op whose `apply` is
 * idempotent by client id (a set already in the answer is not added twice), so an answer that
 * lands before a later op never makes that op's row blink out. Ops live in a module-level store
 * keyed by the session's route id (server id or client id): leaving the screen and coming back
 * (offline, in the gym's basement) still shows what waits in the outbox. A write the outbox keeps
 * for later stays drawn until the strength outbox is empty again, then the session refetches.
 * A refusal (422, 409) drops its op, says why in a toast and refetches: the screen is the
 * server's again.
 *
 * Rows are addressed by client id when they have one (a row made here: works before the server
 * id is known), else by id. An edit carries the row's `version` only once the server has the
 * row; a 409 stale refetches.
 */

interface Op {
  id: string
  apply: (p: SessionPayload) => SessionPayload
  state: 'sending' | 'queued'
}

const ops = reactive(new Map<string, Op[]>())
/** the empty session a create on this device starts from, until the server has it */
const drafts = reactive(new Map<string, SessionPayload>())
/** sessions whose create has not landed: the server would answer 404, so nobody asks it yet */
const creating = reactive(new Set<string>())
let temp = -1

export type RowRef = string | number
export const rowRef = (row: { id: number; client_id: string | null }): RowRef => row.client_id ?? row.id
/** a row the server has answered for (an optimistic one has a negative id) */
const confirmed = (row: { id: number }) => row.id > 0
export const rowKey = (row: { id: number; client_id: string | null }) => row.client_id ?? `id:${row.id}`
const same = (row: { id: number; client_id: string | null }, ref: RowRef) => row.client_id === ref || String(row.id) === String(ref)

function emptySession(input: SessionCreateInput): SessionPayload {
  const pending = typeof input.sentence === 'string'
  return {
    session: {
      id: temp--,
      client_id: input.client_id ?? null,
      version: 1,
      local_date: input.local_date ?? null,
      time: input.time ?? null,
      status: pending ? 'pending' : 'parsed',
      source: pending ? 'app' : 'manual',
      sentence: input.sentence ?? '',
      note: input.note ?? null,
      question: null,
      activity_id: input.activity_id ?? null,
      corrected_by_athlete: false,
      parsed_at: null,
      created_at: null,
      updated_at: null,
      manual: !pending,
      editable: { exercises: !pending, sets: !pending, sentence: pending, details: true, delete: true },
    },
    activity: null,
    link: { state: input.activity_id ? 'linked' : 'unlinked', candidates: [] },
    exercises: [],
    totals: { exercises: 0, sets: 0, working_sets: 0, reps: null, tonnage_kg: null, tonnage_partial: false, seconds: null, distance_m: null },
    muscles: null,
    caveats: [],
    basis: {},
  }
}

function toSet(input: SetInput | LastSet, index: number, clientId?: string): StrengthSet {
  return {
    id: temp--,
    client_id: clientId ?? ('client_id' in input ? (input.client_id ?? null) : null),
    version: 1,
    set_index: index,
    kind: input.kind ?? 'normal',
    reps: input.reps ?? null,
    weight_kg: input.weight_kg ?? null,
    seconds: input.seconds ?? null,
    distance_m: input.distance_m ?? null,
    per_side: input.per_side ?? false,
    rpe: 'rpe' in input ? (input.rpe ?? null) : null,
  }
}

/** The optimistic line of a movement picked in the logger (its previous sets prefill the drafts). */
function optimisticExercise(movement: Movement | MovementHit, input: ExerciseInput, position: number): SessionExercise {
  const last = 'last' in movement ? movement.last : null
  return {
    id: temp--,
    client_id: input.client_id ?? null,
    version: 1,
    position,
    ref: movement.ref,
    user_exercise_id: movement.user_exercise_id,
    exercise_id: movement.exercise_id,
    name: movement.name,
    name_sr: movement.name_sr,
    metric: input.metric ?? movement.metric,
    pattern: movement.pattern,
    equipment: movement.equipment,
    key_lift: movement.key_lift,
    primary_muscles: movement.primary_muscles,
    secondary_muscles: movement.secondary_muscles,
    line: '',
    note: input.note ?? null,
    basis: 'athlete',
    sets: (input.sets ?? []).map((s, i) => toSet(s, i)),
    top_set: null,
    working_sets: 0,
    tonnage_kg: null,
    tonnage_partial: false,
    previous: last ? { session_id: last.session_id, local_date: last.local_date, sets: last.sets.map((s, i) => toSet(s, i)), top_set: null } : null,
  }
}

/** How a movement is named in a write: its book entry, else its catalogue id, else its name. */
export function movementInput(m: Pick<Movement, 'user_exercise_id' | 'exercise_id' | 'name'>): Pick<ExerciseInput, 'user_exercise_id' | 'exercise' | 'name'> {
  if (m.user_exercise_id) return { user_exercise_id: m.user_exercise_id }
  if (m.exercise_id) return { exercise: m.exercise_id }
  return { name: m.name }
}

function mapExercise(p: SessionPayload, ref: RowRef, fn: (e: SessionExercise) => SessionExercise): SessionPayload {
  return { ...p, exercises: p.exercises.map((e) => (same(e, ref) ? fn(e) : e)) }
}

export function useSessionEditor(key: MaybeRefOrGetter<string | null>) {
  const { t, te } = useI18n()
  const qc = useQueryClient()
  const query = useStrengthSessionQuery(() => {
    const k = toValue(key)
    return k && !creating.has(k) ? k : null
  })
  const strengthBox = useOutbox().scope('strength')

  const create = useCreateSessionMutation()
  const updateSession = useUpdateSessionMutation()
  const deleteSession = useDeleteSessionMutation()
  const addExercise = useAddExerciseMutation()
  const updateExercise = useUpdateExerciseMutation()
  const deleteExercise = useDeleteExerciseMutation()
  const reorderExercises = useReorderExercisesMutation()
  const addSet = useAddSetMutation()
  const updateSet = useUpdateSetMutation()
  const deleteSet = useDeleteSetMutation()
  const reorderSets = useReorderSetsMutation()

  const list = computed(() => ops.get(toValue(key) ?? '') ?? [])
  const base = computed<SessionPayload | null>(() => (creating.has(toValue(key) ?? '') ? null : query.data.value) ?? drafts.get(toValue(key) ?? '') ?? null)
  /** the session as the screen draws it: the server's, with the writes on their way laid over */
  const view = computed<SessionPayload | null>(() => {
    const b = base.value
    if (!b) return null
    return list.value.reduce((p, op) => op.apply(p), b)
  })
  const waiting = computed(() => list.value.filter((o) => o.state === 'queued').length)
  /** the session was started on this device (in this app session): it opens as the logger */
  const local = computed(() => drafts.has(toValue(key) ?? ''))

  function errorText(err: unknown): string {
    if (err instanceof OutboxRejected) {
      const data = err.error.data as { code?: string; errors?: Record<string, string[]> } | undefined
      const field = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
      const code = field ?? data?.code ?? err.error.code ?? ''
      if (code && te(`strength.errors.${code}`)) return t(`strength.errors.${code}`)
    }
    return t('strength.logger.writeFailed')
  }

  /** Run one write: draw it now, send it, then let the answer (or the refusal) take over. */
  async function run<T>(sessionKey: string, apply: Op['apply'], send: () => Promise<T | null>): Promise<T | null | undefined> {
    const op: Op = { id: newClientId(), apply, state: 'sending' }
    ops.set(sessionKey, [...(ops.get(sessionKey) ?? []), op])
    const drop = () => ops.set(sessionKey, (ops.get(sessionKey) ?? []).filter((o) => o.id !== op.id))
    try {
      const answer = await send()
      if (answer === null) {
        // waits in the outbox: keep drawing it until the strength outbox is empty again
        ops.set(sessionKey, (ops.get(sessionKey) ?? []).map((o) => (o.id === op.id ? { ...o, state: 'queued' } : o)))
      } else drop()
      return answer
    } catch (err) {
      drop()
      toast({ title: errorText(err), tone: 'watch' })
      if (err instanceof OutboxRejected) void outbox().discard(err.entry.id)
      void qc.invalidateQueries({ queryKey: strengthKeys.session(sessionKey) })
      return undefined
    }
  }

  // writes kept for later landed: the session refetches, then their ops step aside
  watch(
    () => strengthBox.value.pending,
    async (n) => {
      if (n > 0) return
      for (const k of [...creating]) if (!(ops.get(k) ?? []).some((o) => o.state === 'sending')) creating.delete(k)
      for (const [k, list] of ops) {
        if (!list.some((o) => o.state === 'queued')) continue
        await qc.refetchQueries({ queryKey: strengthKeys.session(k) })
        ops.set(k, (ops.get(k) ?? []).filter((o) => o.state !== 'queued'))
      }
    },
    // also on arrival: writes that landed while this screen was closed step aside at once
    { immediate: true },
  )

  const k = () => toValue(key) ?? ''
  const current = () => view.value

  // ------------------------------------------------------------------ the session

  /**
   * A new session (the logger's first exercise, a repeat of an earlier session, or a typed
   * sentence), drawn at once under its client id. `movements[i]` describes `input.exercises[i]`.
   */
  function start(input: SessionCreateInput, movements: Array<Movement | MovementHit> = []) {
    input.client_id ??= newClientId()
    input.exercises?.forEach((e) => (e.client_id ??= newClientId()))
    const id = input.client_id
    drafts.set(id, emptySession(input))
    const lines = (input.exercises ?? []).map((e, i) => (movements[i] ? optimisticExercise(movements[i]!, e, i) : null))
    const apply = (p: SessionPayload): SessionPayload => {
      const add = lines.filter((l): l is SessionExercise => !!l && !p.exercises.some((x) => x.client_id === l.client_id))
      return add.length ? { ...p, exercises: [...p.exercises, ...add] } : p
    }
    creating.add(id)
    void run(id, apply, () => create.mutateAsync(input)).then((answer) => {
      // landed: the server is asked from now on; kept for later: when the outbox empties;
      // refused: there is no such session (the screen says so)
      if (answer !== null) creating.delete(id)
      if (answer === undefined) drafts.delete(id)
    })
    return id
  }

  function patchSession(patch: SessionPatch) {
    const s = current()?.session
    if (!s) return
    const body: SessionPatch = { ...patch }
    if (confirmed(s)) body.version = s.version
    return run(k(), (p) => ({ ...p, session: { ...p.session, ...patch } as SessionPayload['session'] }), () => updateSession.mutateAsync({ id: rowRef(s), patch: body }))
  }

  async function remove(): Promise<boolean> {
    const s = current()?.session
    if (!s) return false
    try {
      await deleteSession.mutateAsync({ id: rowRef(s) })
      ops.delete(k())
      drafts.delete(k())
      return true
    } catch (err) {
      toast({ title: errorText(err), tone: 'watch' })
      if (err instanceof OutboxRejected) void outbox().discard(err.entry.id)
      return false
    }
  }

  // ------------------------------------------------------------------ exercises

  function addMovement(movement: Movement | MovementHit, extra: Partial<ExerciseInput> = {}) {
    const p = current()
    if (!p) return
    const input: ExerciseInput = { client_id: newClientId(), ...movementInput(movement), ...extra }
    const position = extra.position ?? p.exercises.length
    const line = optimisticExercise(movement, input, position)
    const apply = (q: SessionPayload): SessionPayload => {
      if (q.exercises.some((e) => e.client_id === input.client_id)) return q
      const exercises = [...q.exercises]
      exercises.splice(Math.min(position, exercises.length), 0, line)
      return { ...q, exercises }
    }
    void run(k(), apply, () => addExercise.mutateAsync({ session: rowRef(p.session), exercise: input }))
    return input.client_id
  }

  function patchExercise(ex: SessionExercise, patch: ExercisePatch) {
    const body: ExercisePatch = { ...patch }
    if (confirmed(ex)) body.version = ex.version
    const shown: Partial<SessionExercise> = {}
    if ('metric' in patch && patch.metric) shown.metric = patch.metric
    if ('note' in patch) shown.note = patch.note ?? null
    return run(k(), (p) => mapExercise(p, rowRef(ex), (e) => ({ ...e, ...shown })), () => updateExercise.mutateAsync({ id: rowRef(ex), patch: body }))
  }

  /** Remove a movement with its sets; the toast's undo writes it back where it was. */
  function removeExercise(ex: SessionExercise) {
    const p = current()
    if (!p) return
    const position = p.exercises.findIndex((e) => same(e, rowRef(ex)))
    const ref = rowRef(ex)
    void run(k(), (q) => ({ ...q, exercises: q.exercises.filter((e) => !same(e, ref)) }), () => deleteExercise.mutateAsync({ id: ref }))
    toast({
      title: t('strength.logger.exerciseRemoved', { name: liftName(ex) }),
      action: {
        label: t('strength.logger.undo'),
        run: () =>
          addMovement(
            { ...ex, aliases: [], in_book: true, sessions: 0, last_date: null, has_tested_max: false, ref: ex.ref ?? '', last: null },
            { metric: ex.metric, note: ex.note, position, sets: ex.sets.map(({ reps, weight_kg, seconds, distance_m, per_side, kind, rpe }) => ({ client_id: newClientId(), reps, weight_kg, seconds, distance_m, per_side, kind, rpe })) },
          ),
      },
    })
  }

  function moveExercise(ex: SessionExercise, by: -1 | 1) {
    const p = current()
    if (!p) return
    const order = p.exercises.map(rowRef)
    const i = order.findIndex((r) => String(r) === String(rowRef(ex)))
    const j = i + by
    if (i < 0 || j < 0 || j >= order.length) return
    ;[order[i], order[j]] = [order[j]!, order[i]!]
    const apply = (q: SessionPayload): SessionPayload => {
      const pos = (e: SessionExercise) => {
        const n = order.findIndex((r) => same(e, r))
        return n < 0 ? Number.MAX_SAFE_INTEGER : n
      }
      return { ...q, exercises: [...q.exercises].sort((a, b) => pos(a) - pos(b)) }
    }
    void run(k(), apply, () => reorderExercises.mutateAsync({ session: rowRef(p.session), exercises: order }))
  }

  // ------------------------------------------------------------------ sets

  function logSet(ex: SessionExercise, set: SetInput) {
    const input: SetInput = { client_id: newClientId(), ...set }
    const ref = rowRef(ex)
    const apply = (p: SessionPayload) =>
      mapExercise(p, ref, (e) => {
        if (e.sets.some((s) => s.client_id === input.client_id)) return e
        const sets = [...e.sets]
        const at = input.position ?? sets.length
        sets.splice(Math.min(at, sets.length), 0, toSet(input, at, input.client_id))
        return { ...e, sets }
      })
    void run(k(), apply, () => addSet.mutateAsync({ exercise: ref, set: input }))
    return input.client_id!
  }

  function patchSet(set: StrengthSet, patch: SetPatch) {
    const body: SetPatch = { ...patch }
    if (confirmed(set)) body.version = set.version
    const ref = rowRef(set)
    const shown = patch
    const apply = (p: SessionPayload): SessionPayload => ({
      ...p,
      exercises: p.exercises.map((e) => (e.sets.some((s) => same(s, ref)) ? { ...e, sets: e.sets.map((s) => (same(s, ref) ? ({ ...s, ...shown } as StrengthSet) : s)) } : e)),
    })
    return run(k(), apply, () => updateSet.mutateAsync({ id: ref, patch: body }))
  }

  /** Delete a set; the toast's undo logs it again in its place. */
  function removeSet(ex: SessionExercise, set: StrengthSet) {
    const ref = rowRef(set)
    const position = ex.sets.findIndex((s) => same(s, ref))
    const apply = (p: SessionPayload): SessionPayload => ({ ...p, exercises: p.exercises.map((e) => ({ ...e, sets: e.sets.filter((s) => !same(s, ref)) })) })
    void run(k(), apply, () => deleteSet.mutateAsync({ id: ref }))
    const { reps, weight_kg, seconds, distance_m, per_side, kind, rpe } = set
    toast({
      title: t('strength.logger.setRemoved'),
      action: { label: t('strength.logger.undo'), run: () => void logSet(ex, { reps, weight_kg, seconds, distance_m, per_side, kind, rpe, position }) },
    })
  }

  function moveSet(ex: SessionExercise, set: StrengthSet, by: -1 | 1) {
    const order = ex.sets.map(rowRef)
    const i = order.findIndex((r) => String(r) === String(rowRef(set)))
    const j = i + by
    if (i < 0 || j < 0 || j >= order.length) return
    ;[order[i], order[j]] = [order[j]!, order[i]!]
    const apply = (p: SessionPayload) =>
      mapExercise(p, rowRef(ex), (e) => {
        const pos = (s: StrengthSet) => {
          const n = order.findIndex((r) => same(s, r))
          return n < 0 ? Number.MAX_SAFE_INTEGER : n
        }
        return { ...e, sets: [...e.sets].sort((a, b) => pos(a) - pos(b)) }
      })
    void run(k(), apply, () => reorderSets.mutateAsync({ exercise: rowRef(ex), sets: order }))
  }

  return {
    query,
    view,
    waiting,
    local,
    start,
    patchSession,
    remove,
    addMovement,
    patchExercise,
    removeExercise,
    moveExercise,
    logSet,
    patchSet,
    removeSet,
    moveSet,
  }
}

export type SessionEditor = ReturnType<typeof useSessionEditor>
