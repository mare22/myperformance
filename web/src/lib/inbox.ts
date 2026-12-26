/**
 * To log on this device: what this screen has shown,
 * when the sheet was last closed, the order a sheet shows, and the one open state the app shares.
 *
 * Everything that must agree across devices - what is waiting, what was saved or skipped - is on
 * the server (GET /wellness/inbox: open items derived there, closures stored there; the rules ship
 * as `rules`, never restated here). What is here is a fact about ONE screen: that this device has
 * already shown a question ("seen", localStorage) and when the sheet was last closed on it. The
 * sheet's rules, as pure functions:
 *
 * - it never re-sorts under the user: `sheetOrder` is computed when the sheet opens and the
 *   component keeps that list until it closes (a card answered elsewhere greys out, it does not
 *   jump);
 * - Save is explicit (the data write, then the `saved` mark - two outbox writes), Skip writes the
 *   `skipped` mark and is undoable (Undo deletes it), Close writes nothing;
 * - a key whose mark waits in the outbox counts as closed here (`queuedKeys`), so the badge and
 *   the next sheet do not ask again about a card saved in a lift.
 *
 * Opened from Today, from `?inbox=open` (or `?inbox=checkin`, `?inbox=<key>`: a notification tap
 * lands there), by `openInbox()`, and by itself (`autoOpenVeto`, run by the sheet on launch and on a
 * return to the app after FOREGROUND_AFTER_MS away); the sheet itself is mounted once, in the app
 * layout.
 */

import { reactive } from 'vue'
import type { OutboxEntry } from './outbox'
import type { InboxCheckinItem, InboxItem, InboxPayload } from '../api/wellness/types'

const KEY = 'mp.inbox.v1'
/** `off` on this device: the sheet never opens by itself (the screenshot and e2e harnesses set it). */
const AUTO_KEY = 'mp.inbox.auto'
const MINUTE = 60_000
const DAY = 24 * 60 * MINUTE

/** The sheet does not open by itself again for this long after it was closed. */
export const COOLDOWN_MS = 10 * MINUTE
/** A return to the app counts as a new visit only after this long away. */
export const FOREGROUND_AFTER_MS = 5 * MINUTE
/** `seen` entries are dropped after a week: nothing asks about a session older than two days. */
const SEEN_KEEP_MS = 7 * DAY

// ------------------------------------------------------------------------------- the open state

/** What the app shares: whether the sheet is open and which item it opens on. */
export const inboxSheet = reactive<{ open: boolean; first: string | null }>({ open: false, first: null })

/** Open the sheet (on `first`: 'checkin', an item key like 'activity/12', or null for the order below). */
export function openInbox(first: string | null = null): void {
  inboxSheet.first = first
  inboxSheet.open = true
}

/** Close it: writes nothing to the server, only this device's "closed at". */
export function closeInbox(now = Date.now()): void {
  inboxSheet.open = false
  inboxSheet.first = null
  markClosed(now)
}

// ------------------------------------------------------------------------------- the device

export interface DeviceState {
  /** key -> when it was first shown here, ISO */
  seen: Record<string, string>
  closedAt: string | null
}

/** Never throws: private mode or cleared data reads as "nothing seen" (one extra open, never a crash). */
export function readDevice(): DeviceState {
  try {
    const raw = localStorage.getItem(KEY)
    if (!raw) return { seen: {}, closedAt: null }
    const parsed = JSON.parse(raw) as Partial<DeviceState>
    const seen =
      parsed && typeof parsed.seen === 'object' && parsed.seen !== null
        ? Object.fromEntries(Object.entries(parsed.seen).filter(([, v]) => typeof v === 'string'))
        : {}
    return { seen, closedAt: typeof parsed?.closedAt === 'string' ? parsed.closedAt : null }
  } catch {
    return { seen: {}, closedAt: null }
  }
}

function writeDevice(state: DeviceState): void {
  try {
    localStorage.setItem(KEY, JSON.stringify(state))
  } catch {
    /* the cost is one more open of the same question */
  }
}

/** Every key a sheet shows is written here when it opens: a question never opens the sheet by itself twice on one device. */
export function markSeen(keys: string[], now = Date.now()): void {
  const state = readDevice()
  const stamp = new Date(now).toISOString()
  for (const key of keys) if (!state.seen[key]) state.seen[key] = stamp
  const cut = now - SEEN_KEEP_MS
  state.seen = Object.fromEntries(
    Object.entries(state.seen).filter(([, at]) => {
      const t = Date.parse(at)
      return Number.isFinite(t) && t >= cut
    }),
  )
  writeDevice(state)
}

function markClosed(now = Date.now()): void {
  const state = readDevice()
  state.closedAt = new Date(now).toISOString()
  writeDevice(state)
}

/** Whether the sheet may open by itself now (not within COOLDOWN_MS of the last close). */
function cooledDown(now = Date.now(), state = readDevice()): boolean {
  if (!state.closedAt) return true
  const t = Date.parse(state.closedAt)
  return !Number.isFinite(t) || now - t >= COOLDOWN_MS
}

// ------------------------------------------------------------------------------- what still waits

const MARK_PREFIX = '/wellness/inbox/'

/** Keys whose mark waits in the outbox (`done` narrows it to saves or skips): the server has not heard yet. */
export function queuedKeys(entries: OutboxEntry[], done?: 'saved' | 'skipped'): Set<string> {
  const out = new Set<string>()
  for (const e of entries) {
    if (e.state !== 'pending' || e.method !== 'PUT' || !e.url.startsWith(MARK_PREFIX)) continue
    const state = (e.body as { state?: unknown } | null)?.state
    if (done ? state === done : state === 'saved' || state === 'skipped') out.add(e.url.slice(MARK_PREFIX.length))
  }
  return out
}

/** The pending items less the ones this device already closed, and less a kind this build does not know. */
export function waiting(payload: InboxPayload, queued: Set<string> = new Set()): InboxItem[] {
  return payload.items.filter((i) => (i.kind === 'activity' || i.kind === 'checkin') && !queued.has(i.key))
}

/** The check-in as an item even when the list does not carry it (a tap on the morning notification after 14:00); null once logged or closed. */
function checkinItem(payload: InboxPayload): InboxCheckinItem | null {
  const c = payload.checkin
  if (c.logged || c.done) return null
  const listed = payload.items.find((i) => i.kind === 'checkin' && i.date === c.date)
  if (listed && listed.kind === 'checkin') return listed
  return { key: `checkin/${c.date}`, kind: 'checkin', at: c.window.from, date: c.date, needs: ['checkin'], done: null, have: { answered: c.answered, of: c.of } }
}

/**
 * What a sheet shows, in order, and how many wait beyond its cap:
 * 1. the item asked for (`?inbox=checkin`, a row on Today) when it is still open;
 * 2. items never shown on this device, oldest first;
 * 3. items shown before, oldest first;
 * 4. the first `rules.cap` - the rest counted, never dropped.
 * Computed once when the sheet opens; the sheet keeps it until it closes.
 */
export function sheetOrder(
  payload: InboxPayload,
  opts: { seen: Record<string, string>; first?: string | null; queued?: Set<string> },
): { items: InboxItem[]; overflow: number } {
  const all = waiting(payload, opts.queued)
  const head: InboxItem[] = []
  const first = opts.first ?? null
  if (first === 'checkin') {
    const c = checkinItem(payload)
    if (c && !opts.queued?.has(c.key)) head.push(c)
  } else if (first && first !== 'open') {
    const hit = all.find((i) => i.key === first)
    if (hit) head.push(hit)
  }
  const rest = all.filter((i) => !head.some((h) => h.key === i.key))
  const unseen = rest.filter((i) => !opts.seen[i.key])
  const seenBefore = rest.filter((i) => opts.seen[i.key])
  const ordered = [...head, ...unseen, ...seenBefore]
  const cap = Math.max(1, payload.rules.cap)
  return { items: ordered.slice(0, cap), overflow: Math.max(0, ordered.length - cap) }
}

/**
 * Routes the sheet never opens over by itself: a form is already on screen there (the morning
 * check-in, the Body page's chooser and its full-page forms, the step after the check-in).
 */
export function quietRoute(path: string): boolean {
  const at = path.split(/[?#]/)[0] ?? ''
  return at === '/checkin' || at === '/body/morning' || at === '/body/new' || at.startsWith('/body/new/') || /^\/body\/\d+\/(log|edit)$/.test(at)
}

/** Is the caret in something being typed into? Then nothing opens over it. */
function editing(el: Element | null = typeof document === 'undefined' ? null : document.activeElement): boolean {
  if (!el) return false
  if (el instanceof HTMLTextAreaElement) return true
  if (el instanceof HTMLInputElement) return !['button', 'checkbox', 'radio', 'range', 'submit', 'reset'].includes(el.type)
  return (el as HTMLElement).isContentEditable === true
}

/** Is a dialog of the page's own on screen (a sheet, a modal, the photo viewer)? The To log sheet
 *  is not counted: it is in the DOM only while open, and the caller asks only while it is shut. */
function otherDialogOpen(): boolean {
  if (typeof document === 'undefined') return false
  return document.querySelector('[aria-modal="true"], dialog[open]') !== null
}

/** Whether this device turned the opening by itself off (`AUTO_KEY`); never throws. */
function autoOff(): boolean {
  try {
    return localStorage.getItem(AUTO_KEY) === 'off'
  } catch {
    return false
  }
}

/**
 * Why the sheet must not open by itself now, or null when it may: something in
 * the list is new to this device, the route has no form of its own, nothing is being typed, no
 * other dialog is open, and the sheet was not closed here in the last COOLDOWN_MS. The list must be
 * a network answer, never the cache: a cached list is how a session rated on another device gets
 * asked about again. A veto costs nothing: the items stay unseen, so the next launch or return asks,
 * and Today still counts them.
 */
export function autoOpenVeto(args: {
  items: InboxItem[]
  device: DeviceState
  path: string
  now?: number
  typing?: boolean
  dialog?: boolean
  off?: boolean
}): string | null {
  const now = args.now ?? Date.now()
  if (args.off ?? autoOff()) return 'off on this device'
  if (!args.items.length) return 'nothing waiting'
  if (!args.items.some((i) => !args.device.seen[i.key])) return 'all shown here before'
  if (quietRoute(args.path)) return 'route has its own form'
  if (args.typing ?? editing()) return 'typing'
  if (args.dialog ?? otherDialogOpen()) return 'another dialog is open'
  if (!cooledDown(now, args.device)) return 'closed a moment ago'
  return null
}
