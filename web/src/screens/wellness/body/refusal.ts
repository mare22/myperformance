import { OutboxRejected } from '../../../lib/outbox'
import { outbox } from '../../../lib/useOutbox'

/**
 * What a write that did not land was, for a form that keeps what was typed:
 * - `stale` (409): the row was changed elsewhere meanwhile; `current` is the row as the server now
 *   has it, so the form can take its version and save the athlete's words over it;
 * - `refused` (422): one code per field ("date" -> "future_date");
 * - `gone` (404): the record or the row no longer exists;
 * - `failed`: anything else (the connection broke in a way the outbox does not keep).
 * A refused write is dropped from the outbox here: it would never land as it is.
 */
export type Refusal<T = unknown> =
  | { kind: 'stale'; current: T | null }
  | { kind: 'refused'; errors: Record<string, string> }
  | { kind: 'gone' }
  | { kind: 'failed' }

export function readRefusal<T = unknown>(error: unknown): Refusal<T> {
  if (!(error instanceof OutboxRejected)) return { kind: 'failed' }
  void outbox().discard(error.entry.id)
  const data = error.error.data as { current?: T; errors?: Record<string, string[]> } | undefined
  if (error.error.status === 409) return { kind: 'stale', current: data?.current ?? null }
  if (error.error.status === 404) return { kind: 'gone' }
  const errors: Record<string, string> = {}
  for (const [field, codes] of Object.entries(data?.errors ?? {})) if (codes[0]) errors[field] = codes[0]
  return Object.keys(errors).length ? { kind: 'refused', errors } : { kind: 'failed' }
}
