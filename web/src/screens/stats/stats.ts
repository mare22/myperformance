import { computed, type WritableComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import type { Freshness, IsoDate } from '../../api/training'
import type { IconName, Tone } from '../../components/ui'
import { date, dateLong, monthName, monthYear, num } from '../../lib/format'

/**
 * What the four Statistika tabs share: the view state in the URL (one query key per choice, in
 * the API's own spelling), the window presets, and the
 * words for what a payload says it does not know. Display only: no number is computed here that
 * the API could have sent, and no threshold is restated.
 */

/** COROS-like window presets, the same on every tab that takes a filter window. */
export const WINDOWS = ['4w', '12w', '6m', '1y'] as const
export type StatsWindow = (typeof WINDOWS)[number]

/**
 * One view choice in the URL query (`?range=1y&bucket=month`): read with a fallback, written with
 * `replace` (a view is not a step back). Writing the fallback removes the key, so a default that
 * depends on another choice (the bucket on the window) keeps following it.
 */
export function useViewParam<T extends string>(key: string, allowed: readonly T[], fallback: () => T): WritableComputedRef<T> {
  const route = useRoute()
  const router = useRouter()
  return computed<T>({
    get: () => {
      const raw = route.query[key]
      const value = Array.isArray(raw) ? raw[0] : raw
      return typeof value === 'string' && (allowed as readonly string[]).includes(value) ? (value as T) : fallback()
    },
    set: (value: T) => {
      const query = { ...route.query }
      if (value === fallback()) delete query[key]
      else query[key] = value
      void router.replace({ query })
    },
  })
}

/** A window preset's words: the chip, the card's window line, the span for "od prethodnih ...". */
export function useWindowWords() {
  const { t } = useI18n()
  const short = (w: StatsWindow) => t(`screens.stats.windows.${w}.short`)
  const long = (w: StatsWindow) => t(`screens.stats.windows.${w}.long`)
  const options = computed(() => WINDOWS.map((w) => ({ value: w, label: short(w) })))
  return { short, long, options }
}

/** "22. avg – 13. nov" with the year when the window crosses one. */
export function windowRange(start: IsoDate, end: IsoDate): string {
  const sameYear = start.slice(0, 4) === end.slice(0, 4)
  return sameYear ? `${date(start)} – ${date(end)}` : `${dateLong(start)} – ${dateLong(end)}`
}

/** The freshness reasons in words (the payload's `note` is English for an agent). */
export function useFreshnessWords() {
  const { t } = useI18n()
  return (f: Freshness | null | undefined): string | null => {
    if (!f || !f.stale || !f.reasons.length) return null
    return f.reasons
      .map((r) => {
        if (r.code === 'curves_behind') return t('screens.stats.fresh.curvesBehind', { date: dateLong(r.through) })
        if (r.code === 'never_synced') return t('screens.stats.fresh.neverSynced')
        return t('screens.stats.fresh.syncOld', { days: `${num(r.days)} ${t('ui.days', r.days)}` })
      })
      .join(' ')
  }
}

/** A bucket's axis label and its tooltip title. */
export function bucketLabel(kind: 'day' | 'week' | 'month', start: IsoDate): string {
  return kind === 'month' ? monthName(start) : date(start)
}
export function bucketTitle(kind: 'day' | 'week' | 'month', start: IsoDate, weekOf: (d: string) => string): string {
  if (kind === 'month') return monthYear(start)
  if (kind === 'week') return weekOf(dateLong(start))
  return dateLong(start)
}

/** Mean of the values that exist: nulls never enter a mean (missing is not zero). */
export function meanOf(values: Array<number | null | undefined>): number | null {
  const v = values.filter((x): x is number => typeof x === 'number' && Number.isFinite(x))
  return v.length ? v.reduce((s, x) => s + x, 0) / v.length : null
}

/** The content of a card's "i" sheet (StatsInfo.vue). */
export interface InfoContent {
  term: string
  def?: string
  icon?: IconName
  tone?: Tone
  how?: string
  bands?: Array<{ label: string; value: string; tone?: Tone }>
  bandsLabel?: string
  caveats?: string[]
  source?: string
}

