/**
 * The strength writes as TanStack mutations. Every one goes
 * through `enqueue()` (./outbox.ts), which hands it to the shared offline outbox.
 *
 * - A create mints its `client_id` (and one for every nested exercise and set) the first time it
 *   runs and keeps it on the variables, so a retry sends the same body and the server answers with
 *   the row it made the first time.
 * - An edit sends only the fields that changed plus the `version` it was made against (pass the
 *   row's `version`); a 409 `stale` comes back with `current`. Never send an untouched field: null
 *   clears it on the server.
 * - A session write answers with the whole session (SessionWriteResult): it replaces the cached
 *   session, and the lists, the activity block and the exercise search refetch.
 * - Rows in a path are ids or client ids (RowRef): a write may follow a create that has not
 *   reached the server yet.
 * - Offline, a write waits in the outbox and the mutation resolves with null (no answer yet):
 *   the screen keeps its own optimistic copy; the outbox refetches REFETCH once it lands.
 * - The pinned muscles are a setting, not a row: one PUT replaces the whole choice, the cached
 *   page shows it at once and takes the answer as it is (no refetch), and is put back if the
 *   server refuses.
 */

import { useMutation, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { enqueue, newClientId } from './outbox'
import { strengthKeys, type RowRef } from './queries'
import type {
  ExerciseInput,
  ExercisePatch,
  Muscle,
  MuscleBoard,
  SessionCreateInput,
  SessionPatch,
  SessionPayload,
  SessionWriteResult,
  SetInput,
  SetPatch,
  StrengthOverviewPayload,
} from './types'

/** Give a create (and its nested rows) client ids, once: the object keeps them for a retry. */
function stampSet(set: SetInput): SetInput {
  set.client_id ??= newClientId()
  return set
}
function stampExercise(exercise: ExerciseInput): ExerciseInput {
  exercise.client_id ??= newClientId()
  exercise.sets?.forEach(stampSet)
  return exercise
}

/** The keys a strength write refetches once it lands (also when it landed later, from the outbox). */
const REFETCH: unknown[][] = [
  [...strengthKeys.sessionLists()],
  [...strengthKeys.activities()],
  [...strengthKeys.exercises()],
  [...strengthKeys.overview()],
]

/**
 * Put a written session in the cache and refetch everything that reads sessions. `null` = the
 * write waits in the outbox (offline): nothing to put yet; the outbox refetches when it lands.
 */
function applySession(qc: QueryClient, result: SessionWriteResult | SessionPayload | null): void {
  if (!result) return
  const { written: _written, ...payload } = result as SessionWriteResult
  qc.setQueryData(strengthKeys.session(payload.session.id), payload)
  if (payload.session.client_id) qc.setQueryData(strengthKeys.session(payload.session.client_id), payload)
  invalidateDerived(qc)
}

function invalidateDerived(qc: QueryClient): void {
  void qc.invalidateQueries({ queryKey: strengthKeys.sessionLists() })
  void qc.invalidateQueries({ queryKey: strengthKeys.activities() })
  void qc.invalidateQueries({ queryKey: strengthKeys.exercises() })
  void qc.invalidateQueries({ queryKey: strengthKeys.overview() })
}

// ------------------------------------------------------------------------------- sessions

/** POST /strength/sessions: a manual session (exercises) or a typed sentence (pending). */
export function useCreateSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (input: SessionCreateInput) => {
      input.client_id ??= newClientId()
      input.exercises?.forEach(stampExercise)
      return enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'POST', url: '/strength/sessions', body: { ...input }, clientId: input.client_id })
    },
    onSuccess: (data) => applySession(qc, data),
  })
}

/** PATCH /strength/sessions/{id}: date, time, note, the activity link, a pending sentence. */
export function useUpdateSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: RowRef; patch: SessionPatch }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'PATCH', url: `/strength/sessions/${id}`, body: { ...patch }, versionPath: 'session.version' }),
    onSuccess: (data) => applySession(qc, data),
  })
}

export function useDeleteSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: RowRef }) => enqueue<null>({ module: 'strength', invalidate: REFETCH, method: 'DELETE', url: `/strength/sessions/${id}` }),
    onSuccess: (_data, { id }) => {
      qc.removeQueries({ queryKey: strengthKeys.session(id) })
      invalidateDerived(qc)
    },
  })
}

/** POST /strength/sessions/{id}/order: every exercise, in its new order. */
export function useReorderExercisesMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ session, exercises }: { session: RowRef; exercises: RowRef[] }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'POST', url: `/strength/sessions/${session}/order`, body: { exercises } }),
    onSuccess: (data) => applySession(qc, data),
  })
}

// ------------------------------------------------------------------------------- exercises and sets

/** POST /strength/sessions/{id}/exercises (with its first sets, if any). */
export function useAddExerciseMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ session, exercise }: { session: RowRef; exercise: ExerciseInput }) => {
      stampExercise(exercise)
      return enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'POST', url: `/strength/sessions/${session}/exercises`, body: { ...exercise }, clientId: exercise.client_id })
    },
    onSuccess: (data) => applySession(qc, data),
  })
}

export function useUpdateExerciseMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: RowRef; patch: ExercisePatch }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'PATCH', url: `/strength/session-exercises/${id}`, body: { ...patch }, versionPath: 'written.version' }),
    onSuccess: (data) => applySession(qc, data),
  })
}

export function useDeleteExerciseMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: RowRef }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'DELETE', url: `/strength/session-exercises/${id}` }),
    onSuccess: (data) => applySession(qc, data),
  })
}

/** POST /strength/session-exercises/{id}/order: every set of the exercise, in its new order. */
export function useReorderSetsMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ exercise, sets }: { exercise: RowRef; sets: RowRef[] }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'POST', url: `/strength/session-exercises/${exercise}/order`, body: { sets } }),
    onSuccess: (data) => applySession(qc, data),
  })
}

/** POST /strength/session-exercises/{id}/sets: one set (null kg = bodyweight; per_side = "2 x"). */
export function useAddSetMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ exercise, set }: { exercise: RowRef; set: SetInput }) => {
      stampSet(set)
      return enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'POST', url: `/strength/session-exercises/${exercise}/sets`, body: { ...set }, clientId: set.client_id })
    },
    onSuccess: (data) => applySession(qc, data),
  })
}

export function useUpdateSetMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: RowRef; patch: SetPatch }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'PATCH', url: `/strength/sets/${id}`, body: { ...patch }, versionPath: 'written.version' }),
    onSuccess: (data) => applySession(qc, data),
  })
}

export function useDeleteSetMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: RowRef }) => enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'DELETE', url: `/strength/sets/${id}` }),
    onSuccess: (data) => applySession(qc, data),
  })
}

// ------------------------------------------------------------------------------- the Strength page

/** Every pins write, whichever component made it: how one of them knows a newer one is on its way. */
const PINS_WRITE = ['strength', 'muscles', 'pins'] as const

/**
 * PUT /strength/muscles/pins: the muscles the page shows as rings, the whole choice at once (at
 * most `bounds.max_pins`, an empty list is a choice).
 *
 * - Optimistic: the cached page carries the new pins before the server answers. The answer is the
 *   page's muscles block, which goes into the cached page as it is: the page is not fetched again.
 * - Several taps in a row: only the latest choice still on its way may repaint the page, so an
 *   older one's answer never shows its pins for a moment over the newer ones, and the outbox never
 *   sends an older choice after a newer one (`replaces`).
 * - Offline the choice waits in the outbox and the mutation resolves with null: the optimistic
 *   pins are exactly what the server will hold once it lands, so nothing is fetched then either.
 * - A refusal puts the pins back as they were before this choice and asks the server for the page.
 */
export function usePinMusclesMutation() {
  const qc = useQueryClient()
  const key = strengthKeys.overview()
  // a mutation still counts as on its way inside its own callbacks: one means no newer choice
  const latest = () => qc.isMutating({ mutationKey: PINS_WRITE }) <= 1
  return useMutation({
    mutationKey: PINS_WRITE,
    mutationFn: (muscles: Muscle[]) =>
      enqueue<MuscleBoard>({ module: 'strength', method: 'PUT', url: '/strength/muscles/pins', body: { muscles }, coalesce: 'PUT /strength/muscles/pins', replaces: true }),
    onMutate: async (muscles) => {
      await qc.cancelQueries({ queryKey: key })
      const before = qc.getQueryData<StrengthOverviewPayload>(key)
      if (before) {
        qc.setQueryData<StrengthOverviewPayload>(key, { ...before, pins_chosen: true, muscles: before.muscles.map((m) => ({ ...m, pinned: muscles.includes(m.muscle) })) })
      }
      return { before }
    },
    onError: (_error, _muscles, context) => {
      if (!latest()) return
      if (context?.before) qc.setQueryData(key, context.before)
      void qc.invalidateQueries({ queryKey: key })
    },
    onSuccess: (board) => {
      if (board && latest()) qc.setQueryData<StrengthOverviewPayload>(key, (page) => (page ? { ...page, ...board } : page))
    },
  })
}
