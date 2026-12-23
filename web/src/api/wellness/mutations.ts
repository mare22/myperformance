/**
 * Wellness writes, every one through the offline outbox (lib/useOutbox.ts,
 * scope 'checkin' for the morning form, 'wellness' for the rest), like food and gym:
 * - the check-in is addressed by its date and a rating by its activity, so a repeated PUT is the
 *   same write (no client_id); a journal entry is created with a client_id that its form made
 *   once, so a second tap or a retry is the same write and never a second entry;
 * - an edit sends only the fields that changed (null clears) plus the integer `version` it was made
 *   against (`versionField: 'version'`); waiting PUTs of one day coalesce, keeping the first
 *   version, and a landed write moves the waiting ones on (`versionPath`);
 * - a row under an injury or an illness (a follow-up) is created with a client_id of the same
 *   kind (one per form, per card, per opening of a sheet) under its entry's URL and edited with
 *   its own `version`; closing and reopening are rows too, so one write moves the entry with
 *   them and the answer carries both;
 * - Za upis: Save writes the data (check-in or rating) AND then the mark - two writes, both in the
 *   outbox; Skip writes the mark; Vrati (undo) deletes it; Close writes nothing.
 * A write resolves as { status: 'sent', data } or { status: 'queued' } (offline); a refusal (422
 * codes per field, 409 `stale` with `current`) rejects with OutboxRejected.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import type { OutboxRequest } from '../../lib/outbox'
import { submitWrite } from '../../lib/useOutbox'
import { wellnessKeys } from './queries'
import type {
  CheckinPatch,
  CheckinWriteResult,
  FollowupWriteResult,
  InboxMarkResult,
  JournalBody,
  JournalFollowupBody,
  JournalFollowupPatch,
  JournalPatch,
  JournalWriteResult,
  RpePatch,
  RpeWriteResult,
} from './types'

export type WriteOutcome<T> = { status: 'sent'; data: T } | { status: 'queued' }

/** What a wellness write refetches once it lands (Danas reads the check-in and the ratings). */
const LANDS: unknown[][] = [[...wellnessKeys.all], ['training', 'today']]
/**
 * A journal write also changes the day block of that day's activities. Telo, an entry's page and
 * the closed list are wellness keys, so the prefix above already covers them.
 */
const JOURNAL_LANDS: unknown[][] = [...LANDS, ['training', 'activities', 'detail']]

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

/** A new entry as its form sends it: the key is the caller's, made once for what the athlete is doing (lib/outbox.ts `newClientId`). */
export type NewJournalEntry = JournalBody & { client_id: string }

/**
 * POST /wellness/journal (idempotent by client_id). An injury or an illness may carry `first`:
 * the first row of its thread, written with it in the same request. A plain function, so an undo
 * that outlives its screen (a toast's "Vrati") can write too.
 */
export function addJournalEntry(body: NewJournalEntry): Promise<WriteOutcome<JournalWriteResult>> {
  return write<JournalWriteResult>({ method: 'POST', url: '/wellness/journal', body: { ...body }, clientId: body.client_id, invalidate: JOURNAL_LANDS })
}

export function useAddJournalEntryMutation() {
  return useMutation({ mutationFn: addJournalEntry })
}

/** PATCH /wellness/journal/{id}: only the changed fields (`side` and `ask_after` among them), plus the version when the edit must not overwrite a newer one. */
export function usePatchJournalEntryMutation() {
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: JournalPatch }) =>
      write<JournalWriteResult>({ method: 'PATCH', url: `/wellness/journal/${id}`, body: { ...patch }, versionField: 'version', versionPath: 'entry.version', invalidate: JOURNAL_LANDS }),
  })
}

export function useDeleteJournalEntryMutation() {
  return useMutation({
    mutationFn: ({ id }: { id: number }) => write<{ deleted: number }>({ method: 'DELETE', url: `/wellness/journal/${id}`, invalidate: JOURNAL_LANDS }),
  })
}

const followupsUrl = (entryId: number) => `/wellness/journal/${entryId}/followups`

/** A new row as its form sends it; like an entry's, its key is the caller's, made once. */
export type FollowupInput = JournalFollowupBody

/** POST /wellness/journal/{entry}/followups (idempotent by client_id): a day's row, or with `kind` the closing or the reopening of the entry. */
export function addFollowup({ entryId, body }: { entryId: number; body: FollowupInput }): Promise<WriteOutcome<FollowupWriteResult>> {
  return write<FollowupWriteResult>({ method: 'POST', url: followupsUrl(entryId), body: { ...body }, clientId: body.client_id, invalidate: JOURNAL_LANDS })
}

export function useAddFollowupMutation() {
  return useMutation({ mutationFn: addFollowup })
}

/** PATCH /wellness/journal/{entry}/followups/{id}: only the changed fields, plus the row's version. */
export function usePatchFollowupMutation() {
  return useMutation({
    mutationFn: ({ entryId, id, patch }: { entryId: number; id: number; patch: JournalFollowupPatch }) =>
      write<FollowupWriteResult>({ method: 'PATCH', url: `${followupsUrl(entryId)}/${id}`, body: { ...patch }, versionField: 'version', versionPath: 'followup.version', invalidate: JOURNAL_LANDS }),
  })
}

/** DELETE /wellness/journal/{entry}/followups/{id}: removing a closing or a reopening puts the entry back as it was before it. */
export function useDeleteFollowupMutation() {
  return useMutation({
    mutationFn: ({ entryId, id }: { entryId: number; id: number }) =>
      write<FollowupWriteResult>({ method: 'DELETE', url: `${followupsUrl(entryId)}/${id}`, invalidate: JOURNAL_LANDS }),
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
