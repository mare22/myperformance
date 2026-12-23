/**
 * The zone editor's arithmetic (Podešavanja -> Profil i zone). A zone set is contiguous, so what
 * the athlete types is only the bounds BETWEEN neighbouring zones, slowest pair first: four
 * numbers for five zones. Heart rate: ascending bpm; the lowest zone starts at `floor` (0 for a
 * new set) and the top zone is open. Pace: m:ss per km, each faster than the one before; the
 * slowest and the fastest zone are open. A bound the athlete did not retype is sent as the number
 * it was stored as. Nothing here formats for display or reads the locale.
 */

export type ZoneKind = 'hr' | 'pace'

/** A zone as the API reads and writes it (the fields of the other kind are absent). */
export interface ZoneLike {
  name?: string | null
  label?: string | null
  lo?: number
  hi?: number | null
  fast_s_per_km?: number | null
  slow_s_per_km?: number | null
}

export interface ZoneDraft {
  kind: ZoneKind
  /** heart rate only: where the lowest zone starts, bpm */
  floor: number
  /** the bounds between zones as typed: bpm ("150") or pace ("5:15") */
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
export function draftFromZones(kind: ZoneKind, zones: ZoneLike[], count = 5): ZoneDraft {
  if (zones.length === 0) {
    const empty = <T>(length: number, fill: T): T[] => Array.from({ length }, () => fill)
    return { kind, floor: 0, bounds: empty(count - 1, ''), stored: empty(count - 1, null), names: empty(count, null), labels: empty(count, null) }
  }
  const stored = zones.slice(0, -1).map((z) => (kind === 'hr' ? z.hi : z.fast_s_per_km) ?? null)
  return {
    kind,
    floor: kind === 'hr' ? (zones[0]?.lo ?? 0) : 0,
    bounds: stored.map((value) => boundText(kind, value)),
    stored,
    names: zones.map((z) => z.name ?? null),
    labels: zones.map((z) => z.label ?? null),
  }
}

/** The draft with a suggestion's bounds, keeping the names and labels the draft's zones already have. */
export function applySuggestion(draft: ZoneDraft, suggested: ZoneLike[]): ZoneDraft {
  const next = draftFromZones(draft.kind, suggested)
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

/** A bound's number as the text of its field: whole bpm, or m:ss; null is an empty field. */
function boundText(kind: ZoneKind, value: number | null): string {
  if (value === null) return ''
  return kind === 'hr' ? String(value) : paceText(value)
}

/** One typed bound as a number (bpm, or seconds per km): null when empty, NaN when unreadable. */
export function boundValue(kind: ZoneKind, text: string): number | null {
  if (kind === 'pace') return parsePace(text)
  const s = text.trim()
  if (s === '') return null
  return /^\d{1,3}$/.test(s) ? Number(s) : Number.NaN
}

/**
 * The number a draft's bound stands for: the stored one while its field still reads as it was
 * filled, otherwise what was typed (null when empty, NaN when unreadable).
 */
export function draftValue(draft: ZoneDraft, i: number): number | null {
  const text = draft.bounds[i] ?? ''
  const kept = draft.stored[i] ?? null
  return kept !== null && text.trim() === boundText(draft.kind, kept) ? kept : boundValue(draft.kind, text)
}

/**
 * The errors of a draft's bounds, one per bound (null = fine): each must be typed, readable,
 * inside `range` (inclusive), and in order - a heart-rate bound above the last readable one before
 * it (and above the floor), a pace bound faster (fewer seconds) than the last readable one.
 */
export function boundErrors(draft: ZoneDraft, range: [number, number]): Array<BoundError | null> {
  let previous: number | null = draft.kind === 'hr' ? draft.floor : null
  return draft.bounds.map((_, i) => {
    const value = draftValue(draft, i)
    if (value === null) return 'required'
    if (Number.isNaN(value)) return 'unreadable'
    if (value < range[0] || value > range[1]) return 'range'
    const ordered = previous === null || (draft.kind === 'hr' ? value > previous : value < previous)
    previous = value
    return ordered ? null : 'order'
  })
}

/** The set a valid draft stands for, in the API's shape (run `boundErrors` first). */
export function zonesFromDraft(draft: ZoneDraft): ZoneLike[] {
  const values = draft.bounds.map((_, i) => draftValue(draft, i) as number)
  return Array.from({ length: values.length + 1 }, (_, i) => {
    const text = { ...(draft.names[i] ? { name: draft.names[i] } : {}), label: draft.labels[i] ?? null }
    const below = i === 0 ? null : (values[i - 1] as number)
    const above = i < values.length ? (values[i] as number) : null
    return draft.kind === 'hr' ? { ...text, lo: below ?? draft.floor, hi: above } : { ...text, fast_s_per_km: above, slow_s_per_km: below }
  })
}

/** Whether two drafts stand for the same bounds ("4:30" and "4:30 " are the same; names apart). */
export function sameBounds(a: ZoneDraft, b: ZoneDraft): boolean {
  if (a.kind !== b.kind || a.floor !== b.floor || a.bounds.length !== b.bounds.length) return false
  return a.bounds.every((text, i) => {
    const x = draftValue(a, i)
    const y = draftValue(b, i)
    return x === y || (Number.isNaN(x) && Number.isNaN(y) && text.trim() === (b.bounds[i] ?? '').trim())
  })
}
