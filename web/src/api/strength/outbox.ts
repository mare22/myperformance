import type { SubmitResult } from '../../lib/outbox'
import { submitWrite } from '../../lib/useOutbox'
import { isStrengthWrite, type StrengthView } from './writes'

/**
 * The strength writes' one seam to the shared offline outbox (lib/outbox.ts, lib/useOutbox.ts):
 * every mutation in ./mutations.ts goes through `enqueue(write)` and nothing else, so the outbox
 * keeps the write in IndexedDB, sends it now when it can and again on reconnect.
 *
 * The contract it keeps for this module:
 * - only the writes listed in ./writes.ts go through: the outbox deletes a kept strength entry
 *   that is not listed, so one that is not would be lost at the next launch and is refused here;
 * - a create carries `client_id` (a uuid minted on the device, once: a retry sends the same body),
 *   and the server answers a repeated create with the row it made the first time (200);
 * - a path may name a row by its client id before the server id is known
 *   (`/strength/sessions/<uuid>`), so an edit queued behind a create replays in order;
 * - an edit sends only the changed fields plus the integer `version` it was made against
 *   (`versionField: 'version'`): waiting edits of one row coalesce keeping the first version, and
 *   a landed edit moves the waiting ones on to the new version (`versionPath`), so a device's own
 *   successive edits never 409 against each other; a 409 `stale` from another device is kept as
 *   failed with `current`, never resent blindly;
 * - creates never coalesce;
 * - a PUT that replaces a whole value (the pinned muscles, the exercises of a session) names its
 *   `coalesce` key and says `replaces`: the ones that wait merge into the last one, and one that
 *   was on its way when a newer one was made is dropped rather than tried again, so an older one is
 *   never sent after a newer one;
 * - the create, the exercises and the delete of one activity's session share a `lane`, so none
 *   overtakes an earlier one that waits: the exercises may name the session a create before them
 *   makes, and a create needs the place a delete frees;
 * - a write whose body does not say what to draw while it waits (exercises are named by id) keeps
 *   it as its `view`.
 *
 * `enqueue` resolves with the server's answer when the write went out now, and with null when it
 * waits in the outbox (offline) or was dropped for a newer one: the screen keeps its own
 * optimistic copy, and the query keys in `invalidate` refetch once the write lands. A refusal
 * (422, 409...) rejects (OutboxRejected).
 */
export interface OutboxWrite {
  /** which module queued it */
  module: 'strength'
  method: 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  /** path under /api/v1, e.g. "/strength/sessions/42" */
  url: string
  body?: Record<string, unknown>
  /** the create's idempotency key (also how later paths name the row) */
  clientId?: string
  /** where the answer carries the edited row's new version ("session.version") */
  versionPath?: string
  /** a PUT's merge key: waiting PUTs with the same key become one, the later body over the earlier */
  coalesce?: string
  /** the PUT replaces the whole value its `coalesce` key names: an older one is never sent after a newer one */
  replaces?: boolean
  /** the writes that go out strictly in the order they were made: those of one activity's session */
  lane?: string
  /** query keys to refetch once it lands */
  invalidate?: unknown[][]
  /** a short description for the "waiting" list */
  label?: string
  /** what a screen draws while the write waits (./writes.ts reads it back) */
  view?: StrengthView
}

/** Through the app's outbox. */
async function viaOutbox(write: OutboxWrite): Promise<SubmitResult> {
  if (!isStrengthWrite(write.method, write.url, write.body)) throw new Error(`${write.method} ${write.url} is not a strength write (api/strength/writes.ts)`)
  return submitWrite({
    method: write.method,
    url: write.url,
    body: write.body ?? null,
    scope: 'strength',
    clientId: write.clientId,
    invalidate: write.invalidate,
    label: write.label,
    versionField: 'version',
    versionPath: write.versionPath,
    coalesce: write.coalesce,
    replaces: write.replaces,
    lane: write.lane,
    view: write.view,
  })
}

/** Send one strength write through the outbox: the answer, or null while it waits offline. */
export async function enqueue<T>(write: OutboxWrite): Promise<T | null> {
  const result = await viaOutbox(write)
  return result.status === 'sent' ? (result.data as T) : null
}

/** Send a write whose answer is empty (a DELETE): whether it went out now, or waits offline. */
export async function enqueueEmpty(write: OutboxWrite): Promise<boolean> {
  return (await viaOutbox(write)).status === 'sent'
}

/** A client id for a create: a uuid, minted once per write. */
export function newClientId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  // a non-secure context has no randomUUID: RFC 4122 v4 from getRandomValues
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6]! & 0x0f) | 0x40
  b[8] = (b[8]! & 0x3f) | 0x80
  const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}
