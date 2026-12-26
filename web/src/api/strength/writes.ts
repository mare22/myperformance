import type { OutboxEntry } from '../../lib/outbox'
import type { ExerciseCard } from './types'

type Body = Record<string, unknown> | null | undefined

/**
 * Every write the strength module sends through the outbox: a method, a path under /api/v1
 * (`{row}` is one path segment: a row's server id or its client id) and what its body must carry.
 * `enqueue` (./outbox.ts) refuses a write that is not listed, and the app's outbox
 * (lib/useOutbox.ts) deletes a kept strength entry that matches none when it reads its store:
 * only an earlier build of the app can have left it there, for a write this one no longer makes.
 */
const WRITES: Array<{ write: string; carries: (body: Record<string, unknown>) => boolean }> = [
  // a gym activity's session, typed as a sentence or written exercise by exercise
  { write: 'POST /strength/sessions', carries: (b) => typeof b['activity_id'] === 'number' && (typeof b['sentence'] === 'string' || hasExercises(b)) },
  // the sentence rewritten while it waits, or a session tied to its activity
  { write: 'PATCH /strength/sessions/{row}', carries: (b) => typeof b['sentence'] === 'string' || typeof b['activity_id'] === 'number' },
  // the exercises of a session with their sets, all of them at once
  { write: 'PUT /strength/sessions/{row}/exercises', carries: (b) => typeof b['version'] === 'number' && hasExercises(b) },
  // the whole session: its exercises, its sets and its sentence
  { write: 'DELETE /strength/sessions/{row}', carries: () => true },
  // the muscles pinned on the Strength page
  { write: 'PUT /strength/muscles/pins', carries: (b) => Array.isArray(b['muscles']) },
]

function hasExercises(body: Record<string, unknown>): boolean {
  return Array.isArray(body['exercises']) && body['exercises'].length > 0
}

const PATTERNS = WRITES.map(({ write, carries }) => ({ path: new RegExp(`^${write.replace('{row}', '[^/]+')}$`), carries }))

export function isStrengthWrite(method: string, url: string, body: Body): boolean {
  return PATTERNS.some(({ path, carries }) => path.test(`${method} ${url}`) && carries(body ?? {}))
}

/** What an entry keeps for the screen beside its body: whose exercises they are, and their cards. */
export interface StrengthView {
  activity_id: number
  /** the exercises as they were saved; none on a DELETE */
  cards?: ExerciseCard[]
}

/** The session an activity's entries are looked for by: a path names it by its id or its client id. */
type SessionRef = { id: number; client_id: string | null } | null

/** Whether a `{row}` of a path names this session. */
export function namesSession(row: string | null, session: SessionRef): boolean {
  return !!session && row !== null && (row === String(session.id) || row === session.client_id)
}

/** Whether an entry of the outbox writes the session of this activity. */
function writesSessionOf(entry: OutboxEntry, activityId: number, session: SessionRef): boolean {
  if (entry.scope !== 'strength' || !entry.url.startsWith('/strength/sessions')) return false
  if ((entry.view as StrengthView | undefined)?.activity_id === activityId) return true
  if (entry.method === 'POST') return entry.body?.['activity_id'] === activityId
  return namesSession(rowOf(entry), session)
}

/** `{row}` of a path: /strength/sessions/{row}[/exercises] */
function rowOf(entry: OutboxEntry): string | null {
  return entry.url.split('/')[3] ?? null
}

/** A session as it was left on this device while offline, until its writes land. */
export interface KeptSession {
  /** the sentence that waits to be sent */
  sentence: string | null
  /** the exercises that wait to be sent: they stand in place of a sentence and of the server's */
  cards: ExerciseCard[] | null
  /** what the last of them calls the session in a path; null = there will be none (deleted) */
  row: string | null
}

/**
 * What waits in the outbox for a gym activity's session, over what the server has: null when
 * nothing does. A session deleted offline is one with neither a sentence nor cards.
 */
export function keptSession(entries: readonly OutboxEntry[], activityId: number, session: SessionRef): KeptSession | null {
  let kept: KeptSession | null = null
  for (const e of entries) {
    if (e.state !== 'pending' || !writesSessionOf(e, activityId, session)) continue
    if (e.method === 'DELETE') {
      kept = { sentence: null, cards: null, row: null }
      continue
    }
    const sentence = e.body?.['sentence']
    const cards = (e.view as StrengthView | undefined)?.cards
    if (typeof sentence !== 'string' && !cards) continue // a tie changes nothing the screen draws here
    kept = {
      sentence: typeof sentence === 'string' ? sentence : (kept?.sentence ?? null),
      cards: cards ?? null,
      row: e.method === 'POST' ? (e.clientId ?? null) : rowOf(e),
    }
  }
  return kept
}

/**
 * Whether the server's session is still the one the screen shows: nothing waits, or what waits is
 * written to it. After a delete made offline it is not, also when other exercises were written in
 * its place since: those have their own version (1, the server has not seen them) and none of its words.
 */
export function stillStands(kept: KeptSession | null, session: SessionRef): boolean {
  return session !== null && (kept === null || namesSession(kept.row, session))
}

/**
 * The writes for a gym activity's session that the server refused after they had waited offline
 * (another device or the coach changed the session meanwhile): what was typed is still in them, so
 * the screen shows each until the athlete uses it or lets it go.
 */
export function refusedWrites(entries: readonly OutboxEntry[], activityId: number, session: SessionRef): OutboxEntry[] {
  return entries.filter((e) => e.state === 'failed' && writesSessionOf(e, activityId, session))
}
