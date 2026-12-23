import { useI18n } from 'vue-i18n'
import type { DeltaProps } from '../components/ui'
import { DASH, num, signed } from './format'

/**
 * How the load family (fitness CTL, fatigue ATL, form TSB) is printed, wherever it is printed:
 * Danas and Statistika -> Opterećenje read the same numbers, so they share one precision for form,
 * one decimal for every change, one way to say its baseline - and no verdict: a change of fitness,
 * fatigue or form is described (`better: 'none'`), never green or red.
 */

/** Form (TSB) with one decimal near zero, whole numbers further out: −0,7 · +4,2 · −13. */
function formDigits(tsb: number): number {
  return Math.abs(tsb) < 10 ? 1 : 0
}

/** Form as text, always signed (+4,2 · −13), the em-dash when missing. */
export function formText(tsb: number | null | undefined): string {
  return typeof tsb === 'number' && Number.isFinite(tsb) ? signed(tsb, formDigits(tsb)) : DASH
}

/** A load-family value as text: form signed in its precision, fitness / fatigue / daily load whole. */
export function loadValueText(key: 'ctl' | 'atl' | 'tsb' | 'load' | 'fitness' | 'fatigue' | 'form', value: number | null | undefined): string {
  return key === 'tsb' || key === 'form' ? formText(value) : num(value, 0)
}

/** A value from a daily series `days` rows back from its last row; null when either is not on file. */
export function trendChange(trend: Array<Record<string, unknown> & { local_date: string }>, key: 'ctl' | 'atl' | 'tsb', days: number): number | null {
  const last = trend[trend.length - 1]
  if (!last) return null
  const now = last[key]
  const then = trend[trend.length - 1 - days]?.[key]
  return typeof now === 'number' && typeof then === 'number' ? now - then : null
}

/** The change of a load-family value over `days` as an MpDelta: one decimal, described, its baseline named. */
export function useLoadDelta() {
  const { t } = useI18n()
  return (change: number | null | undefined, days: number): DeltaProps | undefined => {
    if (typeof change !== 'number' || !Number.isFinite(change)) return undefined
    const base = days === 1 ? t('common.loadBase.yesterday') : t('common.loadBase.daysAgo', { n: days }, days)
    return { change, better: 'none', format: (v) => num(v, 1), base }
  }
}
