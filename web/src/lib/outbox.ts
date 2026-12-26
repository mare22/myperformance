/**
 * The offline outbox: writes (food, strength, wellness and the plan) wait in IndexedDB until
 * the server has them, and are sent again on reconnect (`online`), when the app comes back to the
 * front (`visibilitychange`) and on a backoff timer.
 *
 * Rules:
 * - Every create carries its `client_id` (a uuid minted on the device). The server answers a
 *   repeated create with the row it made the first time (200 instead of 201), so a write the
 *   outbox is unsure about (sent, then the connection dropped) is simply sent again.
 * - Two creates are never coalesced: two eggs logged twice are two meals.
 * - PATCHes to one resource are coalesced while they wait: one request with the later fields over
 *   the earlier ones, carrying the FIRST one's `updated_at` (the version the edits were made
 *   against), so a stale edit still answers 409 instead of silently overwriting. A PUT that merges
 *   field by field (the check-in of a day, a session's rating) coalesces the same way when it
 *   names its `coalesce` key; any other PUT never merges.
 * - A write that replaces a whole value (`replaces`, with its `coalesce` key: a list chosen as
 *   one) is never sent after a newer one of the same value: the ones waiting merge into the
 *   newest, and one that was on its way when a newer one was made is dropped instead of being
 *   tried again, because by then it would overwrite the newer choice with the older.
 * - A DELETE drops the PATCHes (and PUTs) waiting for the same resource or for something under it
 *   (they would only find it gone), and a DELETE that answers 404 counts as done (it is gone already).
 * - Entries go out in the order they were made, one at a time; a network error, a 5xx, a 429, a
 *   401/419 (signed out, CSRF) or a 403 `password_change_required` stops
 *   the round and retries later with exponential backoff (2 s, 4 s ... capped at 5 min, jittered);
 *   any other 4xx (422, 409, 403, 404 on a write that is not a DELETE) is a permanent failure: the
 *   entry is kept as `failed` (with the API's code) for the screen to show and discard, and the
 *   round goes on.
 * - While an entry waits for its next try, later ones overtake it, so one write the server cannot
 *   answer never holds up the rest. Except in a `lane`: writes that build on each other (a session
 *   made offline, then its exercises; a session deleted, then the one written in its place) go out
 *   strictly in order, and a new one of the lane has the waiting ones tried again at once.
 * - An entry the app no longer makes (`known` says which it does: a browser can hold a write that
 *   an earlier build of the app kept, for a screen this build does not have) is deleted when the
 *   store is read: it is never sent, never counted, and nothing waits behind it.
 *
 * This file is the pure core (no Vue, no app imports - unit-tested with `node --test`,
 * scripts/test-outbox.mjs): createOutbox() with a store (idbStore() in the browser, memoryStore()
 * where IndexedDB is missing or in tests) and a `send` function. The app's instance, wired to the
 * HTTP client, the query cache and the window events, is lib/useOutbox.ts.
 */

export type OutboxMethod = 'POST' | 'PUT' | 'PATCH' | 'DELETE'

export interface OutboxRequest {
  method: OutboxMethod
  /** the path under /api/v1, e.g. '/nutrition/meals' or '/nutrition/meals/12' */
  url: string
  body?: Record<string, unknown> | null
  /** which module wrote it ('nutrition' | 'strength' | 'checkin'): for counts and listeners */
  scope: string
  /** a create's idempotency key (the body's client_id); required for a POST that creates */
  clientId?: string
  /**
   * Waiting PATCHes with the same key are merged into one. Default for a PATCH: its method and url
   * (one resource); false never merges. POST and DELETE are never merged.
   */
  coalesce?: string | false
  /**
   * The write replaces a whole value, the one its `coalesce` key names (a list chosen as one: the
   * pinned muscles), so a newer one makes an older one pointless. An older one that could not be
   * delivered is then dropped, never sent after the newer one (see the rules above).
   */
  replaces?: boolean
  /** Writes of the same lane never overtake each other (see the rules above): what they all write to. */
  lane?: string
  /** TanStack query keys to refetch once the write lands (the app instance does it) */
  invalidate?: unknown[][]
  /** a short human description for the "waiting" list ("Rolled oats, 60 g") */
  label?: string
  /**
   * What the screen draws while the write waits, when the body does not say it (a body names an
   * exercise by its id only). Kept with the entry, never sent; plain data, IndexedDB copies it.
   */
  view?: unknown
  /**
   * Where the answer carries the row's new version (`'meal.updated_at'`). When the write lands,
   * the PATCHes still waiting for the same resource that were made against the version this one
   * sent move on to the new one, so a device's own successive edits never 409 against each other.
   */
  versionPath?: string
  /**
   * The body field that carries the version an edit was made against (default `updated_at`; the
   * strength module's rows carry an integer `version`). Coalescing keeps the first edit's, and
   * versionPath moves waiting edits on from it.
   */
  versionField?: string
  /**
   * Whose write it is (the signed-in user's id). Only the current owner's entries are sent or
   * counted: a write kept while one user was signed in never goes out under another's session.
   */
  owner?: string | number | null
}

export interface OutboxError {
  status: number | null
  code: string | null
  /** the refusal's body (a 422's `errors` by field, a 409's `current` row) */
  data?: unknown
}

export interface OutboxEntry extends OutboxRequest {
  id: string
  createdAt: number
  attempts: number
  /** not sent again before this time (ms since epoch) */
  nextAt: number
  state: 'pending' | 'failed'
  lastError: OutboxError | null
}

/** What `send` reports: delivered, or not (with whether trying again can help). */
export type SendResult =
  | { ok: true; status: number; data: unknown }
  | { ok: false; status: number | null; code: string | null; retry: boolean; data?: unknown }

export type Send = (entry: OutboxEntry) => Promise<SendResult>

export interface OutboxStore {
  all(): Promise<OutboxEntry[]>
  put(entry: OutboxEntry): Promise<void>
  delete(id: string): Promise<void>
}

export interface OutboxState {
  /** entries still to be delivered (the "N waiting to be sent" indicator) */
  pending: number
  /** entries the server refused for good (shown, discardable) */
  failed: number
  /** a round is running */
  sending: boolean
  /** per scope: pending + failed */
  byScope: Record<string, { pending: number; failed: number }>
}

/**
 * What a caller of submit() gets: sent now (with the answer), kept for later, or dropped (a DELETE
 * of the same row came after it, or a newer write that replaces the same whole value).
 */
export type SubmitResult =
  | { status: 'sent'; data: unknown; entry: OutboxEntry }
  | { status: 'queued'; entry: OutboxEntry }
  | { status: 'dropped'; entry: OutboxEntry }

export class OutboxRejected extends Error {
  readonly entry: OutboxEntry
  readonly error: OutboxError

  constructor(entry: OutboxEntry, error: OutboxError) {
    super(`The server refused ${entry.method} ${entry.url} (${error.status ?? 'no status'} ${error.code ?? ''})`.trim())
    this.entry = entry
    this.error = error
  }
}

export interface OutboxOptions {
  store: OutboxStore
  send: Send
  now?: () => number
  random?: () => number
  uuid?: () => string
  /** first retry delay, ms (default 2000) */
  baseDelayMs?: number
  /** longest retry delay, ms (default 300000) */
  maxDelayMs?: number
  /** called once a write has landed (after a retry too): refetch, toast */
  onSent?: (entry: OutboxEntry, data: unknown) => void
  /** called once a write was refused for good */
  onFailed?: (entry: OutboxEntry, error: OutboxError) => void
  /** schedule the next retry round (default setTimeout; tests pass their own) */
  setTimer?: (fn: () => void, ms: number) => unknown
  clearTimer?: (handle: unknown) => void
  /** who is signed in now (entries with another owner wait); omit to send every entry */
  currentOwner?: () => string | number | null
  /** whether the app still makes such a write (the rest are deleted when the store is read); omit to keep every entry */
  known?: (entry: OutboxEntry) => boolean
}

export interface FlushReport {
  sent: number
  failed: number
  deferred: number
}

export interface Outbox {
  /** Keep a write and try to send it now; resolves when this attempt is over (see SubmitResult). Rejects with OutboxRejected on a permanent failure. */
  submit(request: OutboxRequest): Promise<SubmitResult>
  /** Keep a write without waiting for it. */
  enqueue(request: OutboxRequest): Promise<OutboxEntry>
  /** Send what is due now (deduplicated: one round at a time). `force` ignores the backoff. */
  flush(force?: boolean): Promise<FlushReport>
  state(): OutboxState
  entries(): OutboxEntry[]
  subscribe(listener: (state: OutboxState) => void): () => void
  /** Drop an entry (a failed one the user dismissed). */
  discard(id: string): Promise<void>
  /** Read the store (call once at start-up; submit/enqueue/flush do it themselves when needed). */
  load(): Promise<void>
  /** Tell listeners again (after the signed-in user changed: counts are per owner). */
  refresh(): void
}

const RETRY_STATUSES = new Set([408, 425, 429, 401, 419])
const RETRY_403_CODES = new Set(['password_change_required'])

/** Whether a failed answer is worth sending again later (network, server, auth gates). */
export function isRetryable(status: number | null, code: string | null = null): boolean {
  if (status === null || status === 0) return true
  if (status >= 500) return true
  if (RETRY_STATUSES.has(status)) return true
  return status === 403 && code !== null && RETRY_403_CODES.has(code)
}

/** A uuid v4 (crypto.randomUUID where there is one). */
export function newClientId(): string {
  const c = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto
  if (c?.randomUUID) return c.randomUUID()
  const hex = Array.from({ length: 32 }, () => Math.floor(Math.random() * 16).toString(16))
  hex[12] = '4'
  hex[16] = ((parseInt(hex[16] ?? '0', 16) & 0x3) | 0x8).toString(16)
  const h = hex.join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

export function createOutbox(options: OutboxOptions): Outbox {
  const now = options.now ?? (() => Date.now())
  const random = options.random ?? Math.random
  const uuid = options.uuid ?? newClientId
  const base = options.baseDelayMs ?? 2000
  const max = options.maxDelayMs ?? 300_000
  const setTimer = options.setTimer ?? ((fn: () => void, ms: number) => setTimeout(fn, ms))
  const clearTimer = options.clearTimer ?? ((h: unknown) => clearTimeout(h as ReturnType<typeof setTimeout>))
  const mine = (e: OutboxEntry): boolean => {
    if (!options.currentOwner || e.owner === undefined || e.owner === null) return true
    const who = options.currentOwner()
    return who !== null && String(who) === String(e.owner)
  }

  let list: OutboxEntry[] = []
  let loaded: Promise<void> | null = null
  let round: Promise<FlushReport> | null = null
  let sending = false
  let timer: unknown = null
  let seq = 0
  const listeners = new Set<(s: OutboxState) => void>()
  const waiters = new Map<string, Array<{ resolve: (r: SubmitResult) => void; reject: (e: unknown) => void }>>()

  function state(): OutboxState {
    const byScope: OutboxState['byScope'] = {}
    let pending = 0
    let failed = 0
    for (const e of list) {
      if (!mine(e)) continue
      const s = (byScope[e.scope] ??= { pending: 0, failed: 0 })
      if (e.state === 'failed') {
        failed++
        s.failed++
      } else {
        pending++
        s.pending++
      }
    }
    return { pending, failed, sending, byScope }
  }

  function notify(): void {
    const s = state()
    for (const l of listeners) l(s)
  }

  function load(): Promise<void> {
    loaded ??= options.store.all().then(async (rows) => {
      const strangers = options.known ? rows.filter((r) => !options.known!(r)) : []
      // deleted for good where the store allows it; left out of this session's list either way
      await Promise.all(strangers.map((r) => options.store.delete(r.id).catch(() => undefined)))
      const skip = new Set([...list, ...strangers].map((e) => e.id))
      list = [...list, ...rows.filter((r) => !skip.has(r.id))].sort((a, b) => a.createdAt - b.createdAt)
      notify()
    })
    return loaded
  }

  function backoff(attempts: number): number {
    const raw = Math.min(max, base * 2 ** Math.max(0, attempts - 1))
    return Math.round(raw * (0.75 + random() * 0.5))
  }

  /** Whether an earlier write of the entry's lane still waits: this one goes after it. */
  function behind(entry: OutboxEntry): boolean {
    return entry.lane !== undefined && list.some((e) => e.lane === entry.lane && e.state === 'pending' && mine(e) && e.createdAt < entry.createdAt)
  }

  function schedule(): void {
    if (timer !== null) clearTimer(timer)
    timer = null
    const due = list.filter((e) => e.state === 'pending' && mine(e) && !behind(e)).map((e) => e.nextAt)
    if (!due.length) return
    const wait = Math.max(0, Math.min(...due) - now())
    timer = setTimer(() => {
      timer = null
      void flush()
    }, wait)
  }

  function coalesceKey(r: OutboxRequest): string | null {
    if (r.coalesce === false) return null
    // a PUT merges only when it names its key (a check-in's day, a rating's activity: field-by-field PUTs)
    if (r.method === 'PUT') return typeof r.coalesce === 'string' ? r.coalesce : null
    if (r.method !== 'PATCH') return null
    return r.coalesce ?? `${r.method} ${r.url}`
  }

  /**
   * Whether a newer write that replaces the same whole value is waiting behind this one: sending
   * this one again would then put the older choice over the newer.
   */
  function superseded(entry: OutboxEntry): boolean {
    const key = entry.replaces ? coalesceKey(entry) : null
    if (key === null) return false
    return list.some((e) => e.id !== entry.id && e.state === 'pending' && mine(e) && e.replaces === true && coalesceKey(e) === key && e.createdAt > entry.createdAt)
  }

  async function enqueue(request: OutboxRequest): Promise<OutboxEntry> {
    await load()
    if (request.owner === undefined && options.currentOwner) {
      request = { ...request, owner: options.currentOwner() }
    }
    if (request.method === 'POST' && !request.clientId) {
      const id = request.body?.['client_id']
      if (typeof id === 'string') request = { ...request, clientId: id }
    }
    if (request.method === 'DELETE') {
      // the edits waiting for a row that is about to go would only find it gone
      const under = `${request.url}/`
      const doomed = list.filter((e) => e.state === 'pending' && mine(e) && (e.method === 'PATCH' || e.method === 'PUT') && (e.url === request.url || e.url.startsWith(under)))
      for (const d of doomed) {
        list = list.filter((e) => e.id !== d.id)
        await options.store.delete(d.id)
        settle(d.id, { status: 'dropped', entry: d })
      }
    }
    // what waits before it in its lane is what stands in its way: tried again now, not when its turn comes
    if (request.lane !== undefined) {
      for (const e of list) {
        if (e.lane !== request.lane || e.state !== 'pending' || !mine(e) || e.nextAt <= now()) continue
        const next: OutboxEntry = { ...e, nextAt: now() }
        list = list.map((x) => (x.id === e.id ? next : x))
        await options.store.put(next)
      }
    }
    const key = coalesceKey(request)
    if (key !== null) {
      const twin = list.find((e) => e.state === 'pending' && mine(e) && coalesceKey(e) === key && !inFlight.has(e.id))
      if (twin) {
        const first = twin.body ?? {}
        const merged: Record<string, unknown> = { ...first, ...(request.body ?? {}) }
        // the version the first edit was made against is the one the server must check
        const vf = twin.versionField ?? 'updated_at'
        if (vf in first) merged[vf] = first[vf]
        const next: OutboxEntry = {
          ...twin,
          body: merged,
          label: request.label ?? twin.label,
          view: request.view ?? twin.view,
          invalidate: mergeKeys(twin.invalidate, request.invalidate),
          nextAt: Math.min(twin.nextAt, now()),
        }
        list = list.map((e) => (e.id === twin.id ? next : e))
        await options.store.put(next)
        notify()
        return next
      }
    }
    const entry: OutboxEntry = {
      ...request,
      id: `${now().toString(36)}-${(seq++).toString(36)}-${uuid().slice(0, 8)}`,
      createdAt: now() + seq / 1000,
      attempts: 0,
      nextAt: now(),
      state: 'pending',
      lastError: null,
    }
    list = [...list, entry]
    await options.store.put(entry)
    notify()
    return entry
  }

  const inFlight = new Set<string>()

  function settle(id: string, result: SubmitResult | { error: OutboxRejected }): void {
    const ws = waiters.get(id)
    if (!ws) return
    waiters.delete(id)
    for (const w of ws) {
      if ('error' in result) w.reject(result.error)
      else w.resolve(result)
    }
  }

  async function flush(force = false): Promise<FlushReport> {
    await load()
    if (round) return round
    round = (async () => {
      // yield first, so `round` is assigned before the body (and its finally) can run
      await null
      const report: FlushReport = { sent: 0, failed: 0, deferred: 0 }
      sending = true
      notify()
      try {
        for (;;) {
          const entry = list.find((e) => e.state === 'pending' && mine(e) && !inFlight.has(e.id) && (force || e.nextAt <= now()) && !behind(e))
          if (!entry) break
          inFlight.add(entry.id)
          let result: SendResult
          try {
            result = await options.send(entry)
          } catch {
            result = { ok: false, status: null, code: null, retry: true }
          } finally {
            inFlight.delete(entry.id)
          }
          const current = list.find((e) => e.id === entry.id) ?? entry
          const gone = !result.ok && entry.method === 'DELETE' && result.status === 404
          if (result.ok || gone) {
            list = list.filter((e) => e.id !== entry.id)
            await options.store.delete(entry.id)
            const data = result.ok ? result.data : null
            await chainVersion(entry, data)
            report.sent++
            options.onSent?.(entry, data)
            settle(entry.id, { status: 'sent', data, entry })
            notify()
            continue
          }
          const error: OutboxError = { status: result.status, code: result.code, ...(result.data === undefined || result.retry ? {} : { data: result.data }) }
          if (result.retry && superseded(current)) {
            // a newer choice of the same whole value was made while this one was on its way: the
            // newer one is the one to deliver, and this one must never follow it
            list = list.filter((e) => e.id !== entry.id)
            await options.store.delete(entry.id)
            settle(entry.id, { status: 'dropped', entry: current })
            notify()
            break
          }
          if (result.retry) {
            const next: OutboxEntry = { ...current, attempts: current.attempts + 1, nextAt: now() + backoff(current.attempts + 1), lastError: error }
            list = list.map((e) => (e.id === entry.id ? next : e))
            await options.store.put(next)
            report.deferred++
            settle(entry.id, { status: 'queued', entry: next })
            // offline or signed out: the rest would fail the same way, and order matters
            break
          }
          const failed: OutboxEntry = { ...current, attempts: current.attempts + 1, state: 'failed', lastError: error }
          list = list.map((e) => (e.id === entry.id ? failed : e))
          await options.store.put(failed)
          report.failed++
          options.onFailed?.(failed, error)
          settle(entry.id, { error: new OutboxRejected(failed, error) })
          notify()
        }
      } finally {
        sending = false
        round = null
        schedule()
        notify()
      }
      return report
    })()
    return round
  }

  /** A landed write's new version moves the waiting edits of the same row that were made against the old one. */
  async function chainVersion(entry: OutboxEntry, data: unknown): Promise<void> {
    if (!entry.versionPath || (entry.method !== 'PATCH' && entry.method !== 'PUT')) return
    const version = readPath(data, entry.versionPath)
    const vf = entry.versionField ?? 'updated_at'
    const sent = entry.body?.[vf]
    if ((typeof version !== 'string' && typeof version !== 'number') || sent === undefined) return
    const key = coalesceKey(entry)
    for (const e of list) {
      if (e.state === 'pending' && coalesceKey(e) === key && e.body?.[vf] === sent) {
        const next: OutboxEntry = { ...e, body: { ...e.body, [vf]: version } }
        list = list.map((x) => (x.id === e.id ? next : x))
        await options.store.put(next)
      }
    }
  }

  async function submit(request: OutboxRequest): Promise<SubmitResult> {
    const entry = await enqueue(request)
    const done = new Promise<SubmitResult>((resolve, reject) => {
      const ws = waiters.get(entry.id) ?? []
      ws.push({ resolve, reject })
      waiters.set(entry.id, ws)
    })
    const r = await Promise.race([done, flush().then(() => null)])
    if (r !== null) return r
    // the round ended without reaching it (an earlier write is waiting for the network)
    const still = list.find((e) => e.id === entry.id)
    if (still && still.state === 'pending' && !inFlight.has(entry.id)) {
      settle(entry.id, { status: 'queued', entry: still })
    }
    return done
  }

  async function discard(id: string): Promise<void> {
    await load()
    list = list.filter((e) => e.id !== id)
    await options.store.delete(id)
    notify()
  }

  return {
    submit,
    enqueue,
    flush,
    state,
    entries: () => list.filter(mine),
    subscribe(listener) {
      listeners.add(listener)
      listener(state())
      return () => listeners.delete(listener)
    },
    discard,
    load,
    refresh: notify,
  }
}

function readPath(data: unknown, path: string): unknown {
  let cur: unknown = data
  for (const part of path.split('.')) {
    if (cur === null || typeof cur !== 'object') return undefined
    cur = (cur as Record<string, unknown>)[part]
  }
  return cur
}

function mergeKeys(a?: unknown[][], b?: unknown[][]): unknown[][] | undefined {
  if (!a) return b
  if (!b) return a
  const seen = new Set(a.map((k) => JSON.stringify(k)))
  return [...a, ...b.filter((k) => !seen.has(JSON.stringify(k)))]
}

// ------------------------------------------------------------------------------- stores

/** A store in memory: tests, and a browser without IndexedDB (writes then live as long as the tab). */
export function memoryStore(initial: OutboxEntry[] = []): OutboxStore & { rows: Map<string, OutboxEntry> } {
  const rows = new Map(initial.map((e) => [e.id, e]))
  return {
    rows,
    async all() {
      return [...rows.values()].map((e) => structuredClone(e))
    },
    async put(entry) {
      rows.set(entry.id, structuredClone(entry))
    },
    async delete(id) {
      rows.delete(id)
    },
  }
}

/**
 * The browser's store: one IndexedDB object store keyed by entry id. Opening fails in some private
 * modes; the caller falls back to memoryStore() (lib/useOutbox.ts does).
 */
export function idbStore(dbName = 'mp-outbox', storeName = 'writes'): OutboxStore {
  let db: Promise<IDBDatabase> | null = null
  const open = () =>
    (db ??= new Promise<IDBDatabase>((resolve, reject) => {
      const req = indexedDB.open(dbName, 1)
      req.onupgradeneeded = () => {
        if (!req.result.objectStoreNames.contains(storeName)) req.result.createObjectStore(storeName, { keyPath: 'id' })
      }
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => reject(req.error)
    }))
  const run = <T>(mode: IDBTransactionMode, fn: (s: IDBObjectStore) => IDBRequest<T>): Promise<T> =>
    open().then(
      (d) =>
        new Promise<T>((resolve, reject) => {
          const tx = d.transaction(storeName, mode)
          const req = fn(tx.objectStore(storeName))
          tx.oncomplete = () => resolve(req.result)
          tx.onerror = () => reject(tx.error)
          tx.onabort = () => reject(tx.error)
        }),
    )
  return {
    all: () => run<OutboxEntry[]>('readonly', (s) => s.getAll() as IDBRequest<OutboxEntry[]>),
    put: (entry) => run('readwrite', (s) => s.put(JSON.parse(JSON.stringify(entry)) as OutboxEntry)).then(() => undefined),
    delete: (id) => run('readwrite', (s) => s.delete(id)).then(() => undefined),
  }
}

/** Whether this browser can keep an IndexedDB store (it throws in some private modes). */
export async function idbAvailable(): Promise<boolean> {
  try {
    if (typeof indexedDB === 'undefined') return false
    await new Promise<void>((resolve, reject) => {
      const req = indexedDB.open('mp-outbox-probe', 1)
      req.onsuccess = () => {
        req.result.close()
        resolve()
      }
      req.onerror = () => reject(req.error)
    })
    return true
  } catch {
    return false
  }
}
