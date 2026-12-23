/**
 * Plan writes, every one through the offline outbox
 * (lib/useOutbox.ts, scope 'plan'): a create carries a client_id (minted here when the caller gave
 * none), an edit sends only the fields that changed plus the integer `version` it was made against
 * (`versionField: 'version'`; waiting edits of one row coalesce keeping the first version, and a
 * landed edit moves the waiting ones on via `versionPath`), so a device's own successive edits
 * never 409 against each other. A write resolves as
 *   { status: 'sent', data }  the server has it, or
 *   { status: 'queued' }      kept on the device, sent on reconnect.
 * A refusal (422 codes per field: day_is_over, no_week, rest_session, not_skipped, linked_elsewhere,
 * dose_format...; 409 stale with `current`) rejects with OutboxRejected.
 *
 * A session write answers with the plan payload of the session's week: it lands in the cache of
 * that week, and every plan, season and Danas query refetches.
 *
 * A race write has no client_id and no integer version: the API answers the same race again with
 * the row it already made, and an edit carries the `updated_at` it was made against (the outbox's
 * default version field). Once it lands, everything that shows a race refetches: the plan and
 * season queries, Danas, Rekordi and the load screen's target race. An edit or a delete first
 * sends what the outbox still holds, so it cannot overtake a create whose answer was lost (the
 * create sent again after the edit would no longer be the same race, and would make a second).
 */

import { useMutation, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { newClientId, type OutboxRequest } from '../../lib/outbox'
import { outbox, submitWrite } from '../../lib/useOutbox'
import { planKeys, toQuery } from './queries'
import type {
  LifeEventBody,
  LifeEventPatch,
  LifeEventWriteResult,
  PlanSessionPatch,
  PlanSessionWriteResult,
  Race,
  RaceBody,
  RaceDeleteResult,
  RacePatch,
  RacesPayload,
  RaceWriteResult,
} from './types'

export type WriteOutcome<T> = { status: 'sent'; data: T } | { status: 'queued' }

/** What a plan write refetches once it lands (Danas draws the week strip from the plan too). */
const LANDS: unknown[][] = [[...planKeys.all], ['training', 'today']]

/** What a race write refetches once it lands. */
const RACE_LANDS: unknown[][] = [...LANDS, ['training', 'records'], ['training', 'stats', 'load']]

async function write<T>(request: Omit<OutboxRequest, 'scope'>): Promise<WriteOutcome<T>> {
  const r = await submitWrite({ scope: 'plan', invalidate: LANDS, ...request })
  return r.status === 'sent' ? { status: 'sent', data: r.data as T } : { status: 'queued' }
}

/** Put a written session's week in the cache under the keys that ask for it. */
function landPlan(qc: QueryClient, result: PlanSessionWriteResult | null): void {
  if (!result) return
  const plan = result.plan
  if (plan.week) qc.setQueryData(planKeys.plan(toQuery({ plan: plan.plan?.id, week: plan.week.week_index })), plan)
  void qc.invalidateQueries({ queryKey: planKeys.all })
}

/** PATCH /plan/sessions/{id}: move, skip (null undoes), re-dose, note, link (null unlinks). */
export function usePatchPlanSessionMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch, label }: { id: number; patch: PlanSessionPatch; label?: string }) =>
      write<PlanSessionWriteResult>({
        method: 'PATCH',
        url: `/plan/sessions/${id}`,
        body: { ...patch },
        versionField: 'version',
        versionPath: 'session.version',
        label,
      }),
    onSuccess: (r) => landPlan(qc, r.status === 'sent' ? r.data : null),
  })
}

/** POST /plan/events: a life event (a wedding, a trip, a work week). */
export function useAddLifeEventMutation() {
  return useMutation({
    mutationFn: (body: LifeEventBody) => {
      const withId = { ...body, client_id: body.client_id || newClientId() }
      return write<LifeEventWriteResult>({ method: 'POST', url: '/plan/events', body: { ...withId }, clientId: withId.client_id })
    },
  })
}

/** PATCH /plan/events/{id}: only the changed fields, plus the version. */
export function usePatchLifeEventMutation() {
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: LifeEventPatch }) =>
      write<LifeEventWriteResult>({ method: 'PATCH', url: `/plan/events/${id}`, body: { ...patch }, versionField: 'version', versionPath: 'event.version' }),
  })
}

export function useDeleteLifeEventMutation() {
  return useMutation({
    mutationFn: ({ id }: { id: number }) => write<{ deleted: number }>({ method: 'DELETE', url: `/plan/events/${id}` }),
  })
}

/** Send what the outbox holds before a write that must not overtake it; a round that cannot run changes nothing. */
async function sendWaiting(): Promise<void> {
  await outbox().flush(true).catch(() => undefined)
}

/** Put a written race in the list's cache at once, so the next edit is made against its new `updated_at`. */
function landRace(qc: QueryClient, race: Race | null, gone?: number): void {
  qc.setQueryData<RacesPayload>(planKeys.races, (list) => {
    if (!list) return list
    const rest = list.races.filter((r) => r.id !== (race?.id ?? gone))
    const races = race ? [...rest, race].sort((a, b) => a.date.localeCompare(b.date) || a.id - b.id) : rest
    return { ...list, races, count: races.length }
  })
}

/** POST /plan/races: a race with at least a name and a date. */
export function useAddRaceMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (body: RaceBody) => write<RaceWriteResult>({ method: 'POST', url: '/plan/races', body: { ...body }, invalidate: RACE_LANDS, label: body.name }),
    onSuccess: (r) => {
      if (r.status === 'sent') landRace(qc, r.data.race)
    },
  })
}

/** PATCH /plan/races/{id}: only the changed fields, plus the `updated_at` they were made against. */
export function usePatchRaceMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, patch, label }: { id: number; patch: RacePatch; label?: string }) => {
      await sendWaiting()
      return write<RaceWriteResult>({ method: 'PATCH', url: `/plan/races/${id}`, body: { ...patch }, versionPath: 'race.updated_at', invalidate: RACE_LANDS, label })
    },
    onSuccess: (r) => {
      if (r.status === 'sent') landRace(qc, r.data.race)
    },
  })
}

/** DELETE /plan/races/{id}: a plan that named it keeps its weeks and loses the goal race. */
export function useDeleteRaceMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, label }: { id: number; label?: string }) => {
      await sendWaiting()
      return write<RaceDeleteResult>({ method: 'DELETE', url: `/plan/races/${id}`, invalidate: RACE_LANDS, label })
    },
    onSuccess: (r, { id }) => {
      if (r.status === 'sent') landRace(qc, null, id)
    },
  })
}
