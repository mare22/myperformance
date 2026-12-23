/**
 * Wellness writes, every one through the offline outbox (lib/useOutbox.ts,
 * scope 'checkin' for the morning form, 'wellness' for the rest), like food and gym:
 * - the check-in is addressed by its date and a rating by its activity, so a repeated PUT is the
 *   same write (no client_id); a journal entry is created with a client_id (minted here);
 * - an edit sends only the fields that changed (null clears) plus the integer `version` it was made
 *   against (`versionField: 'version'`); waiting PUTs of one day coalesce, keeping the first
 *   version, and a landed write moves the waiting ones on (`versionPath`);
 * - Za upis: Save writes the data (check-in or rating) AND then the mark - two writes, both in the
 *   outbox; Skip writes the mark; Vrati (undo) deletes it; Close writes nothing.
 * A write resolves as { status: 'sent', data } or { status: 'queued' } (offline); a refusal (422
 * codes per field, 409 `stale` with `current`) rejects with OutboxRejected.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { newClientId, type OutboxRequest } from '../../lib/outbox'
import { submitWrite } from '../../lib/useOutbox'
import { wellnessKeys } from './queries'
import type { CheckinPatch, CheckinWriteResult, InboxMarkResult, JournalBody, JournalPatch, JournalWriteResult, RpePatch, RpeWriteResult } from './types'

export type WriteOutcome<T> = { status: 'sent'; data: T } | { status: 'queued' }

/** What a wellness write refetches once it lands (Danas reads the check-in and the ratings). */
const LANDS: unknown[][] = [[...wellnessKeys.all], ['training', 'today']]

async function write<T>(request: Omit<OutboxRequest, 'scope'> & { scope?: string }): Promise<WriteOutcome<T>> {
  const r = await submitWrite({ scope: 'wellness', invalidate: LANDS, ...request })
  return r.status === 'sent' ? { status: 'sent', data: r.data as T } : { status: 'queued' }
}

/** PUT /wellness/checkin/{date}: the morning form, field by field. Coalesces per day while offline. */
export function usePutCheckinMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ date, patch }: { date: string; patch: CheckinPatch }) =>
      write<CheckinWriteResult>({
        scope: 'checkin',
        method: 'PUT',
        url: `/wellness/checkin/${date}`,
        body: { ...patch },
        // PUTs of one day merge like PATCHes (the outbox coalesces PATCH by default)
        coalesce: `PUT /wellness/checkin/${date}`,
        versionField: 'version',
        versionPath: 'written.version',
      }),
    onSuccess: (r) => {
      if (r.status !== 'sent') return
      qc.setQueryData(wellnessKeys.checkin(r.data.date), r.data)
      if (r.data.is_today) qc.setQueryData(wellnessKeys.checkin(null), r.data)
    },
  })
}

/** PUT /wellness/rpe/{activity}: the Borg number and/or the note (null clears one). */
export function usePutRpeMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ activityId, patch }: { activityId: number; patch: RpePatch }) =>
      write<RpeWriteResult>({
        method: 'PUT',
        url: `/wellness/rpe/${activityId}`,
        body: { ...patch },
        coalesce: `PUT /wellness/rpe/${activityId}`,
        versionField: 'version',
        versionPath: 'written.version',
      }),
    onSuccess: (r, { activityId }) => {
      if (r.status === 'sent') qc.setQueryData(wellnessKeys.rpe(activityId), r.data)
    },
  })
}

/** POST /wellness/journal (idempotent by client_id). */
export function useAddJournalEntryMutation() {
  return useMutation({
    mutationFn: (body: JournalBody) => {
      const withId = { ...body, client_id: body.client_id || newClientId() }
      return write<JournalWriteResult>({ method: 'POST', url: '/wellness/journal', body: { ...withId }, clientId: withId.client_id })
    },
  })
}

/** PATCH /wellness/journal/{id}: only the changed fields, plus the version. */
export function usePatchJournalEntryMutation() {
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: JournalPatch }) =>
      write<JournalWriteResult>({ method: 'PATCH', url: `/wellness/journal/${id}`, body: { ...patch }, versionField: 'version', versionPath: 'entry.version' }),
  })
}

export function useDeleteJournalEntryMutation() {
  return useMutation({
    mutationFn: ({ id }: { id: number }) => write<{ deleted: number }>({ method: 'DELETE', url: `/wellness/journal/${id}` }),
  })
}

/**
 * Za upis marks: `close` (saved | skipped) and `reopen` (the undo). The item key is the API's
 * ('activity/<id>' | 'checkin/<date>'). The answer carries the inbox as it now is.
 */
export function useInboxMarkMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ key, state }: { key: string; state: 'saved' | 'skipped' | null }) =>
      write<InboxMarkResult>(
        state === null
          ? { method: 'DELETE', url: `/wellness/inbox/${key}` }
          : { method: 'PUT', url: `/wellness/inbox/${key}`, body: { state }, coalesce: `PUT /wellness/inbox/${key}` },
      ),
    onSuccess: (r) => {
      if (r.status === 'sent') qc.setQueryData(wellnessKeys.inbox(), r.data.inbox)
    },
  })
}
