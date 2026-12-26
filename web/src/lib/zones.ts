/**
 * The pace zone editor's arithmetic (Settings -> Profile and zones -> Pace). A zone set is
 * contiguous, so what the athlete types is only the bounds BETWEEN neighbouring zones, slowest
 * pair first: four paces for five zones, m:ss per km, each faster than the one before; the
 * slowest and the fastest zone are open. A bound the athlete did not retype is sent as the number
 * it was stored as. Nothing here formats for display or reads the locale. (Heart-rate zones have
 * their own form and arithmetic: `hrZones.ts`.)
 */

/** A pace zone as the API reads and writes it. */
export interface ZoneLike {
  name?: string | null
  label?: string | null
  fast_s_per_km?: number | null
  slow_s_per_km?: number | null
}

export interface ZoneDraft {
  /** the bounds between zones as typed ("5:15") */
  bounds: string[]
  /**
   * the number each bound was filled from (null for a bound that was typed from nothing): a field
   * left as it was filled stands for this number, so a stored 346.2 s/km shown as "5:46" is not
   * rounded to 346 by a save that changed another bound
   */
  stored: Array<number | null>
  /** the zones' names and labels, by zone index; null where the server's default applies */
  names: Array<string | null>
  labels: Array<string | null>
}

/** Why a typed bound cannot be saved. */
export type BoundError = 'required' | 'unreadable' | 'range' | 'order'

/**
 * "4:30" or "4" (whole minutes) as seconds per km. Empty is null (nothing typed); anything else
 * that is not m:ss with seconds under 60 is NaN.
 */
export function parsePace(text: string | null | undefined): number | null {
  const s = (text ?? '').trim()
  if (s === '') return null
  const m = /^(\d{1,2})(?::([0-5]\d))?$/.exec(s)
  if (!m) return Number.NaN
  return Number(m[1]) * 60 + Number(m[2] ?? 0)
}

/** Seconds per km as the text of a pace field: 270 -> "4:30"; null -> "". */
export function paceText(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined || !Number.isFinite(seconds)) return ''
  const s = Math.round(seconds)
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}

/** The editor's draft of a set on file, or of a suggestion; an empty list is a draft of `count` empty zones. */
export function draftFromZones(zones: ZoneLike[], count = 5): ZoneDraft {
  if (zones.length === 0) {
    const empty = <T>(length: number, fill: T): T[] => Array.from({ length }, () => fill)
    return { bounds: empty(count - 1, ''), stored: empty(count - 1, null), names: empty(count, null), labels: empty(count, null) }
  }
  const stored = zones.slice(0, -1).map((z) => z.fast_s_per_km ?? null)
  return {
    bounds: stored.map((value) => paceText(value)),
    stored,
    names: zones.map((z) => z.name ?? null),
    labels: zones.map((z) => z.label ?? null),
  }
}

/** The draft with a suggestion's bounds, keeping the names and labels the draft's zones already have. */
export function applySuggestion(draft: ZoneDraft, suggested: ZoneLike[]): ZoneDraft {
  const next = draftFromZones(suggested)
  return {
    ...next,
    names: next.names.map((name, i) => draft.names[i] ?? name),
    labels: next.labels.map((label, i) => draft.labels[i] ?? label),
  }
}

/** The draft with `count` zones: zones are added or removed at the fast end, typed bounds kept. */
export function resizeDraft(draft: ZoneDraft, count: number): ZoneDraft {
  const fit = <T>(list: T[], length: number, fill: T): T[] => Array.from({ length }, (_, i) => (i < list.length ? (list[i] as T) : fill))
  return {
    ...draft,
    bounds: fit(draft.bounds, count - 1, ''),
    stored: fit(draft.stored, count - 1, null),
    names: fit(draft.names, count, null),
    labels: fit(draft.labels, count, null),
  }
}

/**
 * The number a draft's bound stands for, in seconds per km: the stored one while its field still
 * reads as it was filled, otherwise what was typed (null when empty, NaN when unreadable).
 */
export function draftValue(draft: ZoneDraft, i: number): number | null {
  const text = draft.bounds[i] ?? ''
  const kept = draft.stored[i] ?? null
  return kept !== null && text.trim() === paceText(kept) ? kept : parsePace(text)
}

/**
 * The errors of a draft's bounds, one per bound (null = fine): each must be typed, readable,
 * inside `range` (inclusive) and faster (fewer seconds) than the last readable one before it.
 */
export function boundErrors(draft: ZoneDraft, range: [number, number]): Array<BoundError | null> {
  let previous: number | null = null
  return draft.bounds.map((_, i) => {
    const value = draftValue(draft, i)
    if (value === null) return 'required'
    if (Number.isNaN(value)) return 'unreadable'
    if (value < range[0] || value > range[1]) return 'range'
    const ordered = previous === null || value < previous
    previous = value
    return ordered ? null : 'order'
  })
}

/** The set a valid draft stands for, in the API's shape (run `boundErrors` first). */
export function zonesFromDraft(draft: ZoneDraft): ZoneLike[] {
  const values = draft.bounds.map((_, i) => draftValue(draft, i) as number)
  return Array.from({ length: values.length + 1 }, (_, i) => ({
    ...(draft.names[i] ? { name: draft.names[i] } : {}),
    label: draft.labels[i] ?? null,
    fast_s_per_km: i < values.length ? (values[i] as number) : null,
    slow_s_per_km: i === 0 ? null : (values[i - 1] as number),
  }))
}

/** Whether two drafts stand for the same bounds ("4:30" and "4:30 " are the same; names apart). */
export function sameBounds(a: ZoneDraft, b: ZoneDraft): boolean {
  if (a.bounds.length !== b.bounds.length) return false
  return a.bounds.every((text, i) => {
    const x = draftValue(a, i)
    const y = draftValue(b, i)
    return x === y || (Number.isNaN(x) && Number.isNaN(y) && text.trim() === (b.bounds[i] ?? '').trim())
  })
}
