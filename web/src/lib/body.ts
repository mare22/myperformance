/**
 * The Body page's rules that need no screen: what a record is called, how a day of the diary is labelled,
 * how a series of daily ratings becomes bars, which word a row of a thread carries, where the
 * thread has days nobody wrote about, which days a row or a closing may carry, what the diary's
 * filter keeps, what a row's form sends (and keeps when the row changed elsewhere) and what the
 * step after the morning check-in may ask.
 *
 * Pure: no Vue, no i18n, no clock. Words and date formats are handed in by the caller (they are
 * the screen's, chosen at render time) and "today" is always the API's (the user's local date),
 * never the browser's. Dates are local 'YYYY-MM-DD' strings and are only ever counted, not
 * shifted through a time zone. A day without a rating is `null` everywhere here: unknown, never 0.
 * Unit-tested with `node --test scripts/test-body.mjs`.
 */

import type { DayBar } from '../components/ui/types'
import type {
  BodyDay,
  BodyOpenCard,
  BodyPayload,
  DayRating,
  FollowupKind,
  JournalEntry,
  JournalFollowup,
  JournalFollowupPatch,
  JournalSymptom,
  JournalTraining,
  JournalType,
} from '../api/wellness/types'

// ------------------------------------------------------------------------------- days

function utc(iso: string): number {
  const [y, m, d] = iso.split('-').map(Number) as [number, number, number]
  return Date.UTC(y, m - 1, d)
}

/** The day `days` after (or before, when negative) an ISO day. */
export function shiftDay(iso: string, days: number): string {
  return new Date(utc(iso) + days * 86_400_000).toISOString().slice(0, 10)
}

/** Whole days from one ISO day to another (negative when `to` is earlier). */
export function daysApart(from: string, to: string): number {
  return Math.round((utc(to) - utc(from)) / 86_400_000)
}

export type RelativeDay = 'today' | 'yesterday' | null

export function relativeDay(date: string, today: string): RelativeDay {
  const back = daysApart(date, today)
  return back === 0 ? 'today' : back === 1 ? 'yesterday' : null
}

/** A day block's heading: "Today · Tue 12 Jan", "Yesterday · Mon 11 Jan", otherwise the date alone. */
export function dayLabel(date: string, today: string, words: { today: string; yesterday: string; date: (iso: string) => string }): string {
  const rel = relativeDay(date, today)
  const text = words.date(date)
  return rel ? `${rel === 'today' ? words.today : words.yesterday} · ${text}` : text
}

/**
 * A day kept inside what a form allows (an entry's own date at the earliest, today at the latest).
 * Where the two limits cross, the upper one holds: a form never starts on a day after today.
 */
export function clampDay(date: string, min: string | null | undefined, max: string | null | undefined): string {
  if (max && date > max) return max
  if (min && date < min) return max && min > max ? max : min
  return date
}

const later = (a: string, b: string | null | undefined): string => (b && b > a ? b : a)
const earlier = (a: string, b: string | null | undefined): string => (b && b < a ? b : a)

// ------------------------------------------------------------------------------- a record's name

export interface RecordNames {
  type: (type: JournalType) => string
  /** a body site stored as a key ("knee") in words; anything else comes back as typed */
  area: (area: string) => string
}

function capital(text: string): string {
  return text ? text.charAt(0).toLocaleUpperCase() + text.slice(1) : text
}

/** What a record is called: its label, else the name of its area, else its type's word. */
export function recordTitle(entry: { type: JournalType; area: string | null; label: string | null }, names: RecordNames): string {
  const label = entry.label?.trim()
  if (label) return label
  const area = entry.area?.trim()
  return area ? capital(names.area(area)) : names.type(entry.type)
}

// ------------------------------------------------------------------------------- bars

/**
 * A series of daily ratings as the bars MpDaybars draws: the worst rating of each day, null where
 * nothing was rated (a dot, never a bar of zero height). `today` marks today's slot as still to be written while it
 * has no rating (leave it out for a closed record: its last day is over). `label` names the days
 * under a large chart; when the series is long only every second or fourth day is named, counted
 * from the first, so the names never touch.
 */
export function seriesBars(series: DayRating[], options: { today?: string | null; label?: (iso: string) => string } = {}): DayBar[] {
  const step = series.length <= 10 ? 1 : series.length <= 20 ? 2 : 4
  return series.map((day, i) => {
    const bar: DayBar = { key: day.date, value: day.rating }
    if (options.today && day.date === options.today && day.rating === null) bar.pending = true
    if (options.label && i % step === 0) bar.label = options.label(day.date)
    return bar
  })
}

// ------------------------------------------------------------------------------- the thread

export type FollowupWord = 'opened' | 'closed' | 'reopened'

/** The word a row carries beside its day: the day the record began, the day it was over, the day it came back. */
export function followupWord(row: { kind: FollowupKind; opens: boolean }): FollowupWord | null {
  if (row.kind === 'closed') return 'closed'
  if (row.kind === 'reopened') return 'reopened'
  return row.opens ? 'opened' : null
}

export type ThreadItem = { kind: 'row'; row: JournalFollowup } | { kind: 'gap'; from: string; to: string; days: number }

/**
 * A thread as its page lists it, newest first: every row, and between them the days nobody wrote
 * about, one item per run of such days. Not a gap: the days after the newest row (they may still
 * be written), the record's first day (the record itself stands for it), and the days between a
 * closing and the reopening after it (nothing was going on).
 */
export function threadItems(thread: JournalFollowup[], start: string): ThreadItem[] {
  if (!thread.length) return []
  const rows = [...thread].sort((a, b) => (a.date === b.date ? b.id - a.id : a.date < b.date ? 1 : -1))
  const written = new Set(rows.map((r) => r.date))
  const quiet = new Set<string>()
  // oldest first: a closing silences the days up to the next reopening
  let closedOn: string | null = null
  for (const r of [...rows].reverse()) {
    if (r.kind === 'closed') closedOn = r.date
    else if (r.kind === 'reopened' && closedOn !== null) {
      for (let d = shiftDay(closedOn, 1); d < r.date; d = shiftDay(d, 1)) quiet.add(d)
      closedOn = null
    }
  }

  const out: ThreadItem[] = []
  const first = start < rows[rows.length - 1]!.date ? start : rows[rows.length - 1]!.date
  let gapTo: string | null = null
  let gapFrom: string | null = null
  const flush = () => {
    if (gapFrom !== null && gapTo !== null) out.push({ kind: 'gap', from: gapFrom, to: gapTo, days: daysApart(gapFrom, gapTo) + 1 })
    gapFrom = gapTo = null
  }
  for (let d = rows[0]!.date; d >= first; d = shiftDay(d, -1)) {
    if (written.has(d)) {
      flush()
      for (const r of rows) if (r.date === d) out.push({ kind: 'row', row: r })
    } else if (quiet.has(d) || d === start) {
      flush()
    } else {
      gapTo ??= d
      gapFrom = d
    }
  }
  flush()
  return out
}

// ------------------------------------------------------------------------------- the stretch and its days

type Stretch = Pick<JournalEntry, 'date' | 'day' | 'resolved' | 'resolved_on'>

/**
 * The first day of the stretch a record is in. The API's `day` counts that stretch, both ends
 * included: from the day the record last came back (its own date when it never did) to today
 * while it is open, to the day it was resolved when closed, never past today. So the stretch
 * began `day - 1` days before its last day. A record without a count (closed without a date) has
 * only its own date.
 */
export function stretchStart(entry: Stretch, today: string): string {
  if (entry.day === null) return entry.date
  const end = entry.resolved ? earlier(today, entry.resolved_on) : today
  return later(entry.date, shiftDay(end, 1 - entry.day))
}

type DatedRow = Pick<JournalFollowup, 'date' | 'kind'>

/**
 * The earliest day a new closing may carry: the API refuses one dated before the record's newest
 * row (a day's row or a reopening). `rows` is what the screen holds of the record's rows: the
 * whole thread on its page, the rows inside the diary's window on the Body page. Without them the
 * newest rated row (`last`) and the first day of the stretch (the newest reopening) still tell.
 */
export function closingMin(entry: Stretch & Pick<JournalEntry, 'last'>, today: string, rows: DatedRow[] = []): string {
  let min = later(stretchStart(entry, today), entry.last?.date)
  for (const row of rows) if (row.kind !== 'closed') min = later(min, row.date)
  return earlier(min, today)
}

/**
 * The days a row of a thread may carry, by the API's rules of order, so its form offers no day
 * that would be refused. Nothing stands before the record or after today. A day's row under a
 * closed record ends on the day it was resolved. A reopening stands between the closing before it
 * and the closing after it (a new one: from the day the record was resolved). A closing stands on
 * or after the newest day's row or reopening written up to it (the record's newest for the closing
 * it stands on) and not after the reopening that follows it. `row` is the row being edited, null
 * for a new one.
 */
export function rowDays(
  entry: Pick<JournalEntry, 'date' | 'resolved' | 'resolved_on'>,
  thread: Array<DatedRow & { id: number }>,
  kind: FollowupKind,
  row: { id: number; date: string } | null,
  today: string,
): { min: string; max: string } {
  const start = entry.date
  // a record resolved on a day still to come counts as resolved today
  const closedOn = entry.resolved && entry.resolved_on ? later(start, earlier(today, entry.resolved_on)) : null
  if (kind === 'log') return { min: start, max: closedOn ?? today }
  // the record's closings and reopenings, newest first: the one before this row in time comes after it here
  const events = thread.filter((r) => r.kind !== 'log').sort((a, b) => (a.date === b.date ? b.id - a.id : a.date < b.date ? 1 : -1))
  const at = row ? events.findIndex((e) => e.id === row.id) : -1
  const before = events[at + 1]
  const after = at > 0 ? events[at - 1] : undefined
  let min = later(start, before?.date)
  if (kind === 'reopened' && !row) min = later(min, closedOn)
  if (kind === 'closed') {
    const standing = !row || (at === 0 && entry.resolved)
    for (const r of thread) if (r.kind !== 'closed' && (standing || r.date <= row!.date)) min = later(min, r.date)
  }
  const max = earlier(today, after?.date)
  return { min: earlier(min, max), max }
}

// ------------------------------------------------------------------------------- the diary

export type DiaryFilter = 'all' | 'records' | 'notes' | 'mornings'
export const DIARY_FILTERS: DiaryFilter[] = ['all', 'records', 'notes', 'mornings']

/** The diary's days with only what a filter keeps; a day left with nothing is dropped. Old weight rows are never listed. */
export function filterDays(days: BodyDay[], filter: DiaryFilter): BodyDay[] {
  const out: BodyDay[] = []
  for (const day of days) {
    const items = day.items.filter((item) => {
      if (item.kind === 'entry' && item.entry.type === 'weight') return false
      if (filter === 'all') return true
      if (filter === 'mornings') return false
      const note = item.kind === 'entry' && item.entry.type === 'note'
      return filter === 'notes' ? note : !note
    })
    const checkin = filter === 'all' || filter === 'mornings' ? day.checkin : null
    if (checkin || items.length) out.push({ date: day.date, checkin, items })
  }
  return out
}

/** Nothing is open, nothing was ever closed and the window holds no entry: the page introduces itself. */
export function nothingYet(body: Pick<BodyPayload, 'open' | 'days' | 'closed'>): boolean {
  return body.open.length === 0 && body.closed.count === 0 && filterDays(body.days, 'records').length === 0 && filterDays(body.days, 'notes').length === 0
}

// ------------------------------------------------------------------------------- a row's form

/** What a row's form holds. Text is kept as typed; the write trims it. */
export interface LogDraft {
  date: string
  rating: number | null
  training: JournalTraining | null
  symptoms: JournalSymptom[]
  note: string
}

export function emptyLog(date: string): LogDraft {
  return { date, rating: null, training: null, symptoms: [], note: '' }
}

export function logFromRow(row: Pick<JournalFollowup, 'date' | 'rating' | 'training' | 'symptoms' | 'note'>): LogDraft {
  return { date: row.date, rating: row.rating, training: row.training, symptoms: [...row.symptoms], note: row.note ?? '' }
}

/** A row must say something: a rating (0 counts), a tap or a sentence. */
export function logSaysSomething(draft: LogDraft, type: JournalType): boolean {
  return draft.rating !== null || draft.note.trim() !== '' || (type === 'illness' ? draft.symptoms.length > 0 : draft.training !== null)
}

export interface LogFields {
  rating: number | null
  training?: JournalTraining | null
  symptoms?: JournalSymptom[]
  note: string | null
}

/** A row's own fields as the API takes them: training under an injury, symptoms only under an illness. */
export function logFields(draft: LogDraft, type: JournalType): LogFields {
  const note = draft.note.trim() || null
  return type === 'illness' ? { rating: draft.rating, symptoms: [...draft.symptoms], note } : { rating: draft.rating, training: draft.training, note }
}

/** Whether two values of a field say the same: taps in any order, text whatever stands around it. */
function same(a: unknown, b: unknown): boolean {
  if (Array.isArray(a) && Array.isArray(b)) return a.length === b.length && [...a].sort().join() === [...b].sort().join()
  if (typeof a === 'string' && typeof b === 'string') return a.trim() === b.trim()
  return a === b
}

/** Only what an edit changed (a cleared rating or text is sent as null); empty when nothing did. */
export function logPatch(base: LogDraft, draft: LogDraft, type: JournalType): JournalFollowupPatch {
  const was: Record<string, unknown> = { date: base.date, ...logFields(base, type) }
  const now: Record<string, unknown> = { date: draft.date, ...logFields(draft, type) }
  const out: Record<string, unknown> = {}
  for (const key of Object.keys(now)) if (!same(now[key], was[key])) out[key] = now[key]
  return out as JournalFollowupPatch
}

/**
 * A form's draft after what it edits was changed elsewhere (409, which answers the row as it now
 * is): every field the athlete changed here stays as typed, every field they left alone takes the
 * row's value. The next save then sends their changes only and overwrites nothing they never
 * touched. `base` is what the draft started from; `current` holds the same fields of the row as
 * it now is, and is the base from here on.
 */
export function rebaseDraft<T extends object>(base: T, draft: T, current: T): T {
  const out = { ...draft }
  for (const key of Object.keys(current) as Array<keyof T>) {
    if (!same(draft[key], base[key])) continue
    const value = current[key]
    out[key] = (Array.isArray(value) ? [...value] : value) as T[keyof T]
  }
  return out
}

// ------------------------------------------------------------------------------- the morning step

/** Whether a row was written under an entry for a day, as far as the diary's window shows. */
export function writtenOn(body: Pick<BodyPayload, 'days'>, entryId: number, date: string): boolean {
  const day = body.days.find((d) => d.date === date)
  return !!day && day.items.some((item) => item.kind === 'followup' && item.followup.entry_id === entryId)
}

/**
 * The open records a day can still be asked about: in their present stretch by then (begun, and
 * for one that came back not a day it still stood closed), with nothing written for it. A day
 * before the window (`from`) is never asked about: its rows are not here to tell what is already
 * written.
 */
export function askable(body: Pick<BodyPayload, 'today' | 'open' | 'days' | 'from'>, date: string): BodyOpenCard[] {
  if (date < body.from) return []
  return body.open.filter((card) => stretchStart(card.entry, body.today) <= date && !writtenOn(body, card.entry.id, date))
}

/** What this device remembers of the step: the day it was last finished or skipped. */
export interface MorningMark {
  date: string
  state: 'done' | 'skipped'
}

/**
 * Whether today's morning check-in is still to be written: the page then says so in its first
 * row, a doorway to the check-in. Once it is in, it is the first row of today's block.
 */
export function morningMissing(body: Pick<BodyPayload, 'today' | 'days'> | null | undefined): boolean {
  if (!body) return false
  return !body.days.some((day) => day.date === body.today && day.checkin !== null)
}

/**
 * Whether the step after the morning check-in is shown: something is open that yesterday can
 * still be asked about, and the step was neither finished nor skipped today on this device.
 */
export function morningDue(body: Pick<BodyPayload, 'today' | 'from' | 'open' | 'days'> | null | undefined, mark: MorningMark | null): boolean {
  if (!body) return false
  if (mark && mark.date === body.today) return false
  return askable(body, shiftDay(body.today, -1)).length > 0
}
