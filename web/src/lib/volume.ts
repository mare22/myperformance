import type { Delta } from '../api/training/types'
import type { DeltaProps } from '../components/ui/types'

/**
 * One rule for every delta of stats/volume (the feed's four numbers, Statistics -> Running): the
 * direction is the payload's own `better`, never a screen's. The API sets it only for pace and
 * GAP (lower is faster) and leaves it null for volume - sessions, distance, time, climb, load are
 * described, never judged (a taper or a sick week is not "worse") - and for average HR. A null
 * `better` draws a neutral pill; the arrow still says up or down, and `base` names the baseline.
 */
export function volumeDelta(d: Delta | null | undefined, format: (abs: number) => string, base: string): DeltaProps | undefined {
  if (!d || d.abs === null || !Number.isFinite(d.abs)) return undefined
  const better = d.better === null ? 'none' : (d.abs >= 0) === d.better ? 'higher' : 'lower'
  return { change: d.abs, better, format, base }
}
