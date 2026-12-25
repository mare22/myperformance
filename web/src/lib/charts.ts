import { i18n } from '../i18n'
import { date, dateLong, dateWeekday, monthName, num, weekday, weekdayNarrow } from './format'

/**
 * The theme's chart presets (theme/src/charts: theme.js + presets.js), loaded once
 * and lazily: a screen that draws no chart never downloads ECharts. The two theme files are classic
 * scripts that read a global `echarts` and put `window.MP.charts`; ECharts is the local npm build
 * (never a CDN), trimmed to the chart types and components the presets use.
 *
 * The presets print in the app's language: on load they get this app's formatters (lib/format.ts,
 * which read the current locale on every call) and every one of their own words from the `charts.*`
 * messages (vue-i18n, sr and en), so a switch of language needs only a redraw (MpChart watches it).
 *
 * Use it through `MpChart` (components/ui/MpChart.vue); call `loadCharts()` directly only for a
 * helper such as `MP.charts.fmt`.
 */

export type ChartPreset =
  | 'area'
  | 'sparkline'
  | 'loadLanes'
  | 'weeklyVolume'
  | 'zonesStacked'
  | 'trend'
  | 'hrTrace'
  | 'paceWithGap'
  | 'altitude'
  | 'splitsBars'
  | 'calendarHeatmap'
  | 'macroDonut'
  | 'kcalVsGoal'
  | 'weightTrend'
  | 'sleepHrv'
  | 'racePrediction'
  | 'liftProgress'

/** Options every preset shares, plus preset-specific keys. */
export interface ChartOptions {
  tone?: string
  averages?: Array<{ label: string; value: string | null; unit?: string; tone?: string }>
  legend?: boolean
  baseline?: 0 | 'auto'
  labels?: boolean | 'auto' | 'ends'
  height?: number
  window?: string
  empty?: string
  name?: string
  unit?: string
  fmt?: (value: number) => string
  /** liftProgress: the tooltip's value where it is written otherwise than on the axis */
  tipFmt?: (value: number) => string
  /** charts with the same group share one axis pointer and tooltip (echarts.connect) */
  group?: string
  /** the x value under the pointer (km or s), null when it leaves */
  onAxis?: (x: number | null) => void
  /** merged into the preset's grid (stacked charts on one x: the same left/right) */
  grid?: { left?: number; right?: number; top?: number; bottom?: number; containLabel?: boolean }
  [key: string]: unknown
}

export interface MpCharts {
  draw(preset: ChartPreset, el: HTMLElement, data: unknown, opts?: ChartOptions): unknown
  loading(el: HTMLElement, on: boolean): void
  empty(el: HTMLElement, text?: string): void
  dispose(el: HTMLElement): void
  instance(el: HTMLElement): { resize(): void } | null
  refresh(): void
  presets: string[]
  fmt: Record<string, (...args: never[]) => string>
  setLocale(locale: ChartLocale): void
  labelKeys(): string[]
  text(key: string, vars?: Record<string, unknown>): string
}

/** What theme.js `setLocale` takes: formatters (Date in, text out) and the presets' words. */
export interface ChartLocale {
  num(value: number, digits: number): string
  date(d: Date): string
  dateLong(d: Date): string
  weekday(d: Date): string
  weekday1(d: Date): string
  dateWeekday(d: Date): string
  month(d: Date): string
  labels: Record<string, (vars: Record<string, unknown>) => string>
}

/** The presets' words from `charts.<key>` (every key theme.js knows; scripts/check-i18n.mjs checks both catalogs have them). */
function chartLocale(keys: string[]): ChartLocale {
  const labels: ChartLocale['labels'] = {}
  for (const key of keys) labels[key] = (vars) => i18n.global.t(`charts.${key}`, vars)
  return { num, date, dateLong, weekday, weekday1: weekdayNarrow, dateWeekday, month: monthName, labels }
}

declare global {
  interface Window {
    MP?: { charts?: MpCharts }
    echarts?: unknown
  }
}

let loading: Promise<MpCharts> | null = null

export function loadCharts(): Promise<MpCharts> {
  loading ??= (async () => {
    const { echarts } = await import('./echarts')
    window.echarts = echarts
    await import('@theme/src/charts/theme.js')
    await import('@theme/src/charts/presets.js')
    const mp = window.MP?.charts
    if (!mp) throw new Error('theme chart presets did not load')
    mp.setLocale(chartLocale(mp.labelKeys()))
    // the presets measure text in the theme's fonts: draw only once they are in
    await document.fonts.ready
    return mp
  })()
  return loading
}
