/**
 * Following a run over server-sent events (GET /api/v1/ai/runs/{id}/stream), with fetch rather than
 * EventSource so every answer is handled on purpose:
 *
 * - Resume: each event has an id (`<seq>-<n>`); the last one seen goes back as Last-Event-ID
 *   on every reconnect, so nothing is lost and nothing comes twice.
 * - The server closes a stream after about a minute with a `reconnect` event (php-fpm has few
 *   workers); the client reconnects at once. A dropped connection or a 5xx reconnects with
 *   backoff (1 s, 2 s, 4 s ... 15 s); a 429 (too many streams open) waits Retry-After.
 * - `done` is the run's last event: the follower stops and resolves `done`. A 401/403/404 stops
 *   it too (onError), since retrying cannot help.
 * - Nothing here keeps the text of a run: callers fold the events (useRunStream does).
 */

import type { RunStreamEvent } from './types'

export type DoneEvent = Extract<RunStreamEvent, { type: 'done' }>

export type FollowState = 'connecting' | 'open' | 'waiting' | 'closed'

export interface StreamFailure {
  /** HTTP status, or null when the server was not reached */
  status: number | null
  code: string | null
}

export interface FollowOptions {
  /** resume after this event id (from an earlier follower), else from the start */
  lastEventId?: string | null
  onEvent: (event: RunStreamEvent, id: string | null) => void
  /** a refusal retrying cannot fix (401, 403, 404, 422): the follower has stopped */
  onError?: (failure: StreamFailure) => void
  onState?: (state: FollowState) => void
  /** tests: a fetch of their own, a clock of their own */
  fetchImpl?: typeof fetch
  sleep?: (ms: number) => Promise<void>
  baseUrl?: string
  maxBackoffMs?: number
}

export interface RunFollower {
  /** stop following (the run goes on on the server; cancel it with DELETE /ai/runs/{id}) */
  close(): void
  /** the last event id seen: hand it to a new follower to resume */
  readonly lastEventId: string | null
  /** the run's done event, or null when the follower stopped without one */
  readonly done: Promise<DoneEvent | null>
}

interface Frame {
  id: string | null
  event: string
  data: string
}

/** Split an SSE text buffer into complete frames; returns them and what is left over. */
export function parseFrames(buffer: string): { frames: Frame[]; rest: string; retryMs: number | null } {
  const frames: Frame[] = []
  let retryMs: number | null = null
  const normalised = buffer.replace(/\r\n?/g, '\n')
  const parts = normalised.split('\n\n')
  const rest = parts.pop() ?? ''
  for (const part of parts) {
    let id: string | null = null
    let event = 'message'
    const data: string[] = []
    for (const line of part.split('\n')) {
      if (line === '' || line.startsWith(':')) continue
      const colon = line.indexOf(':')
      const field = colon === -1 ? line : line.slice(0, colon)
      const value = colon === -1 ? '' : line.slice(colon + 1).replace(/^ /, '')
      if (field === 'id') id = value
      else if (field === 'event') event = value
      else if (field === 'data') data.push(value)
      else if (field === 'retry' && /^\d+$/.test(value)) retryMs = Number(value)
    }
    if (data.length > 0 || id !== null) frames.push({ id, event, data: data.join('\n') })
  }
  return { frames, rest, retryMs }
}

const realSleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))

let memoryTab: string | null = null
/**
 * This tab's id (sessionStorage: it survives a reload, another tab has its own). Sent with every
 * stream request (X-MP-Stream-Tab), so a tab that follows a run again - after a reload, a dropped
 * connection - ends its old stream on the server and gets its place within about a second,
 * instead of a 429 until the old one notices; it never gets a place past the caps.
 */
function streamTab(): string {
  try {
    const kept = sessionStorage.getItem('mp.streamTab')
    if (kept && /^[A-Za-z0-9_-]{8,64}$/.test(kept)) return kept
    const made = randomTab()
    sessionStorage.setItem('mp.streamTab', made)
    return made
  } catch {
    // no storage (a private window, a test): one id for this page's life
    return (memoryTab ??= randomTab())
  }
}

function randomTab(): string {
  const bytes = new Uint8Array(12)
  globalThis.crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

export function followRun(runId: number, options: FollowOptions): RunFollower {
  const fetchImpl = options.fetchImpl ?? ((input: RequestInfo | URL, init?: RequestInit) => fetch(input, init))
  const sleep = options.sleep ?? realSleep
  const base = options.baseUrl ?? '/api/v1'
  const maxBackoff = options.maxBackoffMs ?? 15_000
  let lastEventId: string | null = options.lastEventId ?? null
  let closed = false
  let controller: AbortController | null = null
  let resolveDone: (done: DoneEvent | null) => void = () => {}
  const done = new Promise<DoneEvent | null>((resolve) => {
    resolveDone = resolve
  })
  const state = (s: FollowState) => options.onState?.(s)

  const stop = (result: DoneEvent | null) => {
    if (closed) return
    closed = true
    controller?.abort()
    state('closed')
    resolveDone(result)
  }

  const run = async () => {
    let failures = 0
    let retryMs = 3000
    while (!closed) {
      controller = new AbortController()
      state('connecting')
      let response: Response
      try {
        const headers: Record<string, string> = { Accept: 'text/event-stream', 'X-Requested-With': 'XMLHttpRequest', 'X-MP-Stream-Tab': streamTab() }
        if (lastEventId) headers['Last-Event-ID'] = lastEventId
        response = await fetchImpl(`${base}/ai/runs/${runId}/stream`, {
          headers,
          credentials: 'same-origin',
          cache: 'no-store',
          signal: controller.signal,
        })
      } catch {
        if (closed) return
        failures += 1
        state('waiting')
        await sleep(Math.min(maxBackoff, 1000 * 2 ** Math.min(failures - 1, 4)))
        continue
      }
      if (response.status === 429 || response.status === 503 || response.status >= 500) {
        const after = Number(response.headers.get('Retry-After'))
        failures += 1
        state('waiting')
        await response.body?.cancel().catch(() => {})
        await sleep(Number.isFinite(after) && after > 0 ? after * 1000 : Math.min(maxBackoff, 1000 * 2 ** Math.min(failures - 1, 4)))
        continue
      }
      if (!response.ok || !response.body) {
        let code: string | null = null
        try {
          const body = (await response.json()) as { code?: unknown }
          code = typeof body.code === 'string' ? body.code : null
        } catch {
          code = null
        }
        options.onError?.({ status: response.status, code })
        stop(null)
        return
      }

      failures = 0
      state('open')
      const reader = response.body.getReader()
      const decoder = new TextDecoder()
      let buffer = ''
      let reconnectNow = false
      try {
        for (;;) {
          const { value, done: ended } = await reader.read()
          if (ended) break
          buffer += decoder.decode(value, { stream: true })
          const parsed = parseFrames(buffer)
          buffer = parsed.rest
          if (parsed.retryMs !== null) retryMs = parsed.retryMs
          for (const frame of parsed.frames) {
            if (frame.event === 'reconnect') {
              reconnectNow = true
              continue
            }
            let event: RunStreamEvent
            try {
              event = JSON.parse(frame.data) as RunStreamEvent
            } catch {
              continue
            }
            if (frame.id) lastEventId = frame.id
            options.onEvent(event, frame.id)
            if (event.type === 'done') {
              stop(event)
              return
            }
          }
        }
      } catch {
        // the connection dropped mid-stream: reconnect below, from the last id
      } finally {
        reader.releaseLock()
      }
      if (closed) return
      if (!reconnectNow) {
        state('waiting')
        await sleep(retryMs)
      }
    }
  }

  void run()

  return {
    close: () => stop(null),
    get lastEventId() {
      return lastEventId
    },
    done,
  }
}
