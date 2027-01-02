/**
 * The decisions of a row whose actions slide in over it (the diary's Copy and Delete), pure so they
 * can be tested without a browser; components/ui/useSwipeRows.ts feeds them pointer events.
 *  - `axisOf`: a drag is sideways once it has moved past the slop mostly sideways; vertical past
 *    the slop is the page's scroll, and the gesture lets go.
 *  - `rubber`: past either end (closed, or fully open) the actions follow at a third: they resist
 *    instead of stopping dead.
 *  - `settle`: where the actions come to rest when the finger lifts - a flick decides by its
 *    direction, otherwise open when dragged past OPEN_AT (or 40 % of a narrow row's actions).
 *  - `dayMayTake`: whether the day column's own swipe (the previous or next day) may act on a
 *    gesture: not when it started with a row open (it closed the row, nothing else) and not on a
 *    left swipe that began on a row (that opens the row). A right swipe on a closed row is still
 *    the previous day.
 */

/** px a pointer moves before the gesture has a direction */
export const SLOP = 8
/** px past which a released row stays open */
export const OPEN_AT = 56
/** px/ms: a release faster than this is a flick */
export const FLICK = 0.45

export type Axis = 'x' | 'y' | null

export function axisOf(dx: number, dy: number): Axis {
  if (Math.abs(dx) > SLOP && Math.abs(dx) > Math.abs(dy) * 1.2) return 'x'
  if (Math.abs(dy) > SLOP) return 'y'
  return null
}

/** The row's offset for a raw one (`x`, negative = left) with `width` px of actions behind it. */
export function rubber(x: number, width: number): number {
  if (x > 0) return x / 3
  if (x < -width) return -width + (x + width) / 3
  return x
}

/** `x` the row's offset at release, `v` the pointer's speed (px/ms, negative = left). */
export function settle(x: number, v: number, width: number): 'open' | 'closed' {
  if (v < -FLICK) return 'open'
  if (v > FLICK) return 'closed'
  return x < -Math.min(OPEN_AT, width * 0.4) ? 'open' : 'closed'
}

export interface RowGesture {
  /** it began on a row whose actions slide in */
  onRow: boolean
  /** a row was open when it began */
  hadOpen: boolean
}

export function dayMayTake(gesture: RowGesture | null, dx: number): boolean {
  if (!gesture) return true
  if (gesture.hadOpen) return false
  return !(gesture.onRow && dx < 0)
}
