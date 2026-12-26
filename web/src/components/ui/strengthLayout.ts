/**
 * The layout arithmetic of the strength parts (MpSetTiles, MpSetBars, MpSpark's trend variant):
 * pure, so that each rule is tested once and no screen derives it again.
 */

/**
 * Columns of a grid of `count` set tiles: at most five in a row, and rows of even length
 * (5 is one row, 7 is 4 + 3, 10 is 5 + 5).
 */
export function tileColumns(count: number): 1 | 2 | 3 | 4 | 5 {
  if (!(count > 0)) return 1
  const rows = Math.ceil(count / 5)
  return Math.min(5, Math.ceil(count / rows)) as 1 | 2 | 3 | 4 | 5
}

/** A number of five characters or more ("142.5") takes the smaller type in a row of four or five tiles. */
export function tilesTight(values: ReadonlyArray<string | null | undefined>, cols: number): boolean {
  return cols >= 4 && values.some((value) => (value ?? '').length >= 5)
}

/** A set at this share of the reference or less is the shortest bar, so that the spread of working sets stays visible. */
const BAR_FLOOR = 0.55

export interface SetBar {
  /** the bar's height, 0-1 */
  progress: number
  /** the heaviest set of this session */
  top: boolean
}

/**
 * One bar per set of a session. Heights are measured against `max` (the heaviest set of every
 * session on screen, so that sessions compare) or, without it, the session's own heaviest. A set
 * without a value is the shortest bar and never the heaviest.
 */
export function setBars(values: ReadonlyArray<number | null | undefined>, max?: number | null): SetBar[] {
  const known = values.filter((value): value is number => typeof value === 'number' && Number.isFinite(value))
  const own = known.length ? Math.max(...known) : 0
  const reference = typeof max === 'number' && max > 0 ? Math.max(max, own) : own
  return values.map((value) => {
    if (typeof value !== 'number' || !Number.isFinite(value) || reference <= 0) return { progress: 0, top: false }
    const share = (value / reference - BAR_FLOOR) / (1 - BAR_FLOOR)
    return { progress: Math.round(Math.min(1, Math.max(0, share)) * 100) / 100, top: own > 0 && value === own }
  })
}

/**
 * The y-range of a small trend line: the data's own, widened around its middle to at least
 * `minSpan` of its largest value. A series that holds level then draws as a near-flat line
 * instead of filling the height with its noise, and a real rise still climbs.
 */
export function trendRange(values: ReadonlyArray<number>, minSpan = 0.2): { lo: number; hi: number } {
  if (!values.length) return { lo: 0, hi: 1 }
  let lo = Math.min(...values)
  let hi = Math.max(...values)
  const least = Math.max(Math.abs(lo), Math.abs(hi)) * minSpan
  if (hi - lo < least) {
    const middle = (lo + hi) / 2
    lo = middle - least / 2
    hi = middle + least / 2
  }
  if (hi === lo) hi = lo + 1
  return { lo, hi }
}
