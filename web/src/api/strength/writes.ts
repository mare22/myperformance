import type { OutboxEntry } from '../../lib/outbox'

type Body = Record<string, unknown> | null | undefined

/**
 * Every write the strength module sends through the outbox: a method, a path under /api/v1
 * (`{row}` is one path segment: a row's server id or its client id) and what its body must carry.
 * `enqueue` (./outbox.ts) refuses a write that is not listed, and the app's outbox
 * (lib/useOutbox.ts) deletes a kept strength entry that matches none when it reads its store:
 * only an earlier build of the app can have left it there, for a write this one no longer makes.
 */
const WRITES: Array<{ write: string; carries: (body: Record<string, unknown>) => boolean }> = [
  // a gym activity's session, typed as a sentence
  { write: 'POST /strength/sessions', carries: (b) => typeof b['activity_id'] === 'number' && typeof b['sentence'] === 'string' },
  // the sentence rewritten while it waits, or a session tied to its activity
  { write: 'PATCH /strength/sessions/{row}', carries: (b) => typeof b['sentence'] === 'string' || typeof b['activity_id'] === 'number' },
  // the muscles pinned on the Strength page
  { write: 'PUT /strength/muscles/pins', carries: (b) => Array.isArray(b['muscles']) },
]

const PATTERNS = WRITES.map(({ write, carries }) => ({ path: new RegExp(`^${write.replace('{row}', '[^/]+')}$`), carries }))

export function isStrengthWrite(method: string, url: string, body: Body): boolean {
  return PATTERNS.some(({ path, carries }) => path.test(`${method} ${url}`) && carries(body ?? {}))
}

/**
 * The sentence of a gym activity's session that still waits in the outbox (written offline), or
 * null: the create for that activity, or the latest edit of the sentence of its session. A screen
 * draws it in place of the server's until the write lands.
 */
export function keptSentence(entries: readonly OutboxEntry[], activityId: number, session: { id: number; client_id: string | null } | null): string | null {
  let kept: string | null = null
  for (const e of entries) {
    if (e.scope !== 'strength' || e.state !== 'pending' || typeof e.body?.['sentence'] !== 'string') continue
    const creates = e.method === 'POST' && e.url === '/strength/sessions' && e.body['activity_id'] === activityId
    const edits = e.method === 'PATCH' && !!session && (e.url === `/strength/sessions/${session.id}` || (!!session.client_id && e.url === `/strength/sessions/${session.client_id}`))
    if (creates || edits) kept = e.body['sentence']
  }
  return kept
}
