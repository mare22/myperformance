/**
 * The strength writes as TanStack mutations. Every one goes
 * through `enqueue()` (./outbox.ts), which hands it to the shared offline outbox.
 *
 * - A session is created for a gym activity, from a typed sentence or from its exercises. The
 *   create mints its `client_id` the first time it runs and keeps it on the variables, so a retry
 *   sends the same body and the server answers with the row it made the first time.
 * - The exercises of a session are replaced as a whole: one PUT with all of them. Several saves
 *   made offline become the last one.
 * - An edit sends only the fields that changed plus the `version` it was made against (pass the
 *   session's `version`); a 409 `stale` comes back with `current`.
 * - A session write answers with the whole session (SessionWriteResult): it becomes the session
 *   of its activity's block at once, and the block, the Strength page and the exercise screens
 *   refetch.
 * - A session in a path is its id or its client id (RowRef): an edit may follow a create that
 *   has not reached the server yet.
 * - Offline, a write waits in the outbox and the mutation resolves with null (no answer yet):
 *   the screen draws what waits from the outbox's entries (`keptSession`, ./writes.ts); the
 *   outbox refetches REFETCH once it lands.
 * - The pinned muscles are a setting, not a row: one PUT replaces the whole choice, the cached
 *   page shows it at once and takes the answer as it is (no refetch), and is put back if the
 *   server refuses.
 */

import { useMutation, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { enqueue, enqueueEmpty, newClientId } from './outbox'
import { strengthKeys, type RowRef } from './queries'
import type { ActivityStrengthPayload, ExerciseCard, Muscle, MuscleBoard, SessionCreateInput, SessionExercisesInput, SessionPatch, SessionWriteResult, StrengthOverviewPayload } from './types'

/** The keys a session write refetches once it lands (also when it landed later, from the outbox). */
const REFETCH: unknown[][] = [[...strengthKeys.activities()], [...strengthKeys.exercises()], [...strengthKeys.overview()]]

/** The session of one activity: what is written to it goes out in the order it was written. */
const laneOf = (activityId: number) => `strength/activity/${activityId}`

/**
 * Put a written session into its activity's block and refetch everything that reads sessions.
 * `null` = the write waits in the outbox (offline): nothing to put yet; the outbox refetches when
 * it lands.
 */
function applySession(qc: QueryClient, result: SessionWriteResult | null): void {
  if (!result) return
  const { written: _written, ...session } = result
  const activityId = session.session.activity_id
  if (activityId) {
    qc.setQueryData<ActivityStrengthPayload>(strengthKeys.activity(activityId), (block) => (block ? { ...block, session, candidates: [], can_log: false } : block))
  }
  for (const key of REFETCH) void qc.invalidateQueries({ queryKey: key })
}

// ------------------------------------------------------------------------------- sessions

/**
 * POST /strength/sessions: a gym activity's session, as a typed sentence (stored verbatim, pending)
 * or as its exercises. `cards` draws the exercises while the write waits offline.
 */
export function useCreateSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ input, cards }: { input: SessionCreateInput; cards?: ExerciseCard[] }) => {
      input.client_id ??= newClientId()
      return enqueue<SessionWriteResult>({
        module: 'strength',
        invalidate: REFETCH,
        method: 'POST',
        url: '/strength/sessions',
        body: { ...input },
        clientId: input.client_id,
        lane: laneOf(input.activity_id),
        view: { activity_id: input.activity_id, cards },
      })
    },
    onSuccess: (data) => applySession(qc, data),
  })
}

/** PUT /strength/sessions/{id}/exercises: every exercise with its sets, in order, in place of what is there. */
export function useReplaceExercisesMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, input, activityId, cards }: { id: RowRef; input: SessionExercisesInput; activityId: number; cards: ExerciseCard[] }) => {
      const url = `/strength/sessions/${id}/exercises`
      return enqueue<SessionWriteResult>({
        module: 'strength',
        invalidate: REFETCH,
        method: 'PUT',
        url,
        body: { ...input },
        versionPath: 'session.version',
        coalesce: `PUT ${url}`,
        replaces: true,
        lane: laneOf(activityId),
        view: { activity_id: activityId, cards },
      })
    },
    onSuccess: (data) => applySession(qc, data),
  })
}

/**
 * DELETE /strength/sessions/{id}: the session with its exercises, sets and sentence; the activity
 * stays and can be written again. Resolves with false while it waits offline.
 */
export function useDeleteSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, version, activityId }: { id: RowRef; version: number; activityId: number }) =>
      enqueueEmpty({ module: 'strength', invalidate: REFETCH, method: 'DELETE', url: `/strength/sessions/${id}`, body: { version }, lane: laneOf(activityId), view: { activity_id: activityId } }),
    onSuccess: (gone, { activityId }) => {
      if (!gone) return
      qc.setQueryData<ActivityStrengthPayload>(strengthKeys.activity(activityId), (block) => (block ? { ...block, session: null, can_log: true } : block))
      for (const key of REFETCH) void qc.invalidateQueries({ queryKey: key })
    },
  })
}

/** PATCH /strength/sessions/{id}: the sentence while it waits, or the gym activity a session is tied to. */
export function useUpdateSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: RowRef; patch: SessionPatch }) =>
      enqueue<SessionWriteResult>({ module: 'strength', invalidate: REFETCH, method: 'PATCH', url: `/strength/sessions/${id}`, body: { ...patch }, versionPath: 'session.version' }),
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
