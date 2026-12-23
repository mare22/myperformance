/**
 * The arithmetic of the heart-rate zones form (Profil i zone -> Puls i zone, and the first-run
 * step). On the wire a zone is `lo` inclusive and `hi` exclusive, each zone's `lo` the `hi` of the
 * one below and the top zone open. The athlete never sees `hi`: the screen prints and edits the
 * LAST beat of a zone (`hi - 1`), so "110–144" is followed by "145–161" and two zones can neither
 * overlap nor leave a gap. Zones are either computed from a maximum heart rate and the shares the
 * API sent, or typed as the last beat of every zone but the top one. Nothing here formats for
 * display or reads the locale.
 */

/** A zone's bounds as the API reads and writes them. */
export interface HrBounds {
  lo: number
  hi: number | null
}

/** Why a typed last beat cannot be saved: nothing typed yet, not a whole number inside the range, or not above the zone before it. */
export type EndError = 'empty' | 'range' | 'order'

/** A whole number of beats as typed: null when the field is empty, NaN when it is not a whole number. */
export function beats(text: string | null | undefined): number | null {
  const s = (text ?? '').trim()
  if (s === '') return null
  return /^\d{1,4}$/.test(s) ? Number(s) : Number.NaN
}

/** Whether a typed value is a number inside an inclusive range. */
export function within(value: number | null, range: readonly [number, number]): value is number {
  return value !== null && !Number.isNaN(value) && value >= range[0] && value <= range[1]
}

/**
 * The zones a maximum heart rate gives: zone 1 from 0, zone `i + 2` from `Math.round(max * shares[i])`,
 * which for these numbers is the server's own rounding, so the result is its suggestion to the beat.
 */
export function zonesFromMax(max: number, shares: readonly number[]): HrBounds[] {
  const starts = [0, ...shares.map((share) => Math.round(max * share))]
  return starts.map((lo, i) => ({ lo, hi: starts[i + 1] ?? null }))
}

/** The last beat of every zone but the top one, as the text of its field. */
export function endsOf(zones: readonly HrBounds[]): string[] {
  return zones.slice(0, -1).map((zone) => (zone.hi === null ? '' : String(zone.hi - 1)))
}

/**
 * The errors of typed last beats, one per field (null = fine). A beat must be typed, a whole number
 * from `floor` (where the lowest zone starts) to one under the top of `range` (the top zone starts
 * a beat above the last one typed), and above the beat before it when that one can be read.
 */
export function endErrors(ends: readonly string[], floor: number, range: readonly [number, number]): Array<EndError | null> {
  const values = ends.map(beats)
  return values.map((value, i) => {
    if (value === null) return 'empty'
    if (!within(value, [Math.max(floor, range[0]), range[1] - 1])) return 'range'
    const before = i === 0 ? null : (values[i - 1] ?? null)
    return before !== null && !Number.isNaN(before) && value <= before ? 'order' : null
  })
}

/** The set that typed last beats stand for (run `endErrors` first): each zone starts a beat above the one below. */
export function zonesFromEnds(ends: readonly string[], floor: number): HrBounds[] {
  const starts = [floor, ...ends.map((end) => (beats(end) as number) + 1)]
  return starts.map((lo, i) => ({ lo, hi: starts[i + 1] ?? null }))
}

/** Whether two sets have the same zones with the same bounds (names and labels apart). */
export function sameBounds(a: readonly HrBounds[], b: readonly HrBounds[]): boolean {
  return a.length === b.length && a.every((zone, i) => zone.lo === b[i]?.lo && zone.hi === b[i]?.hi)
}

/** How wide the bar draws the lowest zone, which starts at 0 and would otherwise take most of it, in beats. */
const BAR_LOWEST = 26
/** The least the bar gives the open top zone, in beats. */
const BAR_TOP = 8

/**
 * The widths of the thin bar above the list, as shares that add up to 1: every zone as wide as
 * its span in beats, the lowest at a fixed width and the top one up to `max` (the maximum heart
 * rate, when one is known). Equal parts for `count` zones while there are no bounds to draw.
 */
export function barShares(zones: readonly HrBounds[] | null, max: number | null, count = 5): number[] {
  if (!zones || zones.length === 0) return Array.from({ length: count }, () => 1 / count)
  const widths = zones.map((zone, i) => {
    if (i === 0) return BAR_LOWEST
    if (zone.hi === null) return Math.max(BAR_TOP, (max ?? 0) - zone.lo)
    return zone.hi - zone.lo
  })
  const total = widths.reduce((sum, width) => sum + width, 0)
  return widths.map((width) => width / total)
}
