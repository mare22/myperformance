import type { Better } from './format'

/**
 * Which way a morning field's change is good, from the polarity the API ships with the field
 * (never a list kept here). One rule for every screen that draws a sleep, HRV, resting-HR or
 * 1-5-scale change against the athlete's own baseline - the readiness tiles on Today and the check-in
 * summary read it, so the two cannot disagree: better is green, worse is red.
 *
 * The API spells polarity two ways: the wellness registry (`Domain/Wellness/Fields`, every
 * check-in field and the composite) says `higher_is_better` / `lower_is_better`, the Today
 * recovery block (`Analytics/Recovery`) says `higherIsBetter` /
 * `lowerIsBetter`. The 1-5 scales are all `higher_is_better` (5 is always good, soreness
 * included). No polarity (weight) or one this file does not know is `none`: described, never
 * judged.
 */
export type Polarity = 'higher_is_better' | 'lower_is_better' | 'higherIsBetter' | 'lowerIsBetter'

export function betterOf(polarity: Polarity | null | undefined): Better {
  switch (polarity) {
    case 'higher_is_better':
    case 'higherIsBetter':
      return 'higher'
    case 'lower_is_better':
    case 'lowerIsBetter':
      return 'lower'
    default:
      return 'none'
  }
}
