import { i18n, type Locale } from '../i18n'

/**
 * Every number and date the app shows goes through here (SI units in the database,
 * formatting only in the web app). Rules:
 *  - The API sends SI units (m, s, m/s, kg, kcal, bpm) and ISO dates; these turn them into text at
 *    render time, in the user's language: Serbian `sr-Latn-RS` (2.340 · 42,2 · 5:12 /km · 12. nov)
 *    or English `en-GB`. The locale is read on every call, so a screen re-renders on a switch.
 *  - Missing is not zero: `null`, `undefined` and NaN come back as the em-dash `—` (DASH); a wrapper
 *    that receives DASH (or null) draws it in the disabled tier (`.mp-dash`).
 *  - A formatted string is display text, never a value: nothing here goes back into data, URLs,
 *    chart values or sort keys.
 *  - Value and unit are separate: `pace(312)` is "5:12", the unit "/km" goes in its own span
 *    (`.mp-num__unit`).
 */

export const DASH = '—'
/** U+2212: the typographic minus the theme prints (−0.7), never a hyphen. */
const MINUS = '−'
const NBSP = ' '

type Num = number | null | undefined

function intlLocale(locale: Locale = currentLocale()): string {
  return locale === 'sr' ? 'sr-Latn-RS' : 'en-GB'
}

export function currentLocale(): Locale {
  return i18n.global.locale.value
}

export function isMissing(value: unknown): boolean {
  return value === null || value === undefined || value === DASH || (typeof value === 'number' && !Number.isFinite(value))
}

function ok(value: Num): value is number {
  return typeof value === 'number' && Number.isFinite(value)
}

const cache = new Map<string, Intl.NumberFormat | Intl.DateTimeFormat>()
function numberFormat(digits: number, extra: Intl.NumberFormatOptions = {}): Intl.NumberFormat {
  const key = `n|${intlLocale()}|${digits}|${JSON.stringify(extra)}`
  let f = cache.get(key) as Intl.NumberFormat | undefined
  if (!f) {
    f = new Intl.NumberFormat(intlLocale(), { minimumFractionDigits: digits, maximumFractionDigits: digits, ...extra })
    cache.set(key, f)
  }
  return f
}
function dateFormat(options: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
  const key = `d|${intlLocale()}|${JSON.stringify(options)}`
  let f = cache.get(key) as Intl.DateTimeFormat | undefined
  if (!f) {
    f = new Intl.DateTimeFormat(intlLocale(), options)
    cache.set(key, f)
  }
  return f
}

function minus(text: string): string {
  return text.replace(/^-/, MINUS).replace(/^\+-/, MINUS)
}

/* ---- Numbers ------------------------------------------------------------------------------- */

/** 2,340 · 42.2 · −0.7 (digits = fraction digits, fixed). */
export function num(value: Num, digits = 0): string {
  if (!ok(value)) return DASH
  // -0 after rounding prints as 0, not −0
  const rounded = Number(value.toFixed(digits))
  return minus(numberFormat(digits).format(rounded === 0 ? 0 : rounded))
}

/** Always signed: +1.2 · −0.7 · 0 (a delta's amount, a form value). */
export function signed(value: Num, digits = 0): string {
  if (!ok(value)) return DASH
  const rounded = Number(value.toFixed(digits))
  if (rounded === 0) return num(0, digits)
  return (rounded > 0 ? '+' : MINUS) + num(Math.abs(rounded), digits)
}

/** A share 0-1 as a percentage: 47 % (sr) · 47% (en). */
export function pct(share: Num, digits = 0): string {
  if (!ok(share)) return DASH
  return num(share * 100, digits) + (currentLocale() === 'sr' ? `${NBSP}%` : '%')
}

/**
 * Shares of one whole (0-1 each; null = unknown) as whole-percent numbers that add up: largest
 * remainder rounding, so "Z1 1 % + Z2 100 %" or "83 % + 18 %" cannot happen. A sliver (not zero,
 * under 0.5 %) prints "<1" and takes no part in the rounding, so two equal slivers always print
 * alike; the others round to their own rounded sum. A share that is not zero never prints 0 and
 * never 100 beside another non-zero share (it is ">99"). Number text only, no % sign (for a
 * message like "{pct}% of the time"); null stays null.
 */
export function shareNumbers(shares: Num[]): Array<string | null> {
  // percent points, cleaned of float noise (0.29 * 100 = 28.999...)
  const values = shares.map((v) => (ok(v) && v > 0 ? Math.round(v * 1e8) / 1e6 : ok(v) ? 0 : null))
  const counted = (v: number | null): v is number => v !== null && v >= 0.5
  const whole = values.map((v) => (counted(v) ? Math.floor(v) : 0))
  let left = Math.round(values.filter(counted).reduce((a, b) => a + b, 0)) - whole.reduce((a, b) => a + b, 0)
  // the rest goes to the largest remainders; on a tie to the smaller share (it keeps a small share
  // off 0 rather than pushing the big one to 100)
  const order = values
    .map((v, i) => ({ i, v: counted(v) ? v : 0, r: counted(v) ? v - Math.floor(v) : -1 }))
    .filter((x) => x.r > 0)
    .sort((a, b) => b.r - a.r || a.v - b.v)
  for (const x of order) {
    if (left <= 0) break
    whole[x.i] = (whole[x.i] ?? 0) + 1
    left -= 1
  }
  const nonZero = values.filter((v) => v !== null && v > 0).length
  return values.map((v, i) => {
    const w = whole[i] ?? 0
    if (v === null) return null
    if (v > 0 && w === 0) return `<${num(1)}`
    if (v > 0 && w >= 100 && nonZero > 1) return `>${num(99)}`
    return num(w)
  })
}

/** `shareNumbers` with the % sign: the labels of a zone bar, zone rows or a split by sport. DASH for unknown. */
export function pctShares(shares: Num[]): string[] {
  return shareNumbers(shares).map((n) => (n === null ? DASH : n + (currentLocale() === 'sr' ? `${NBSP}%` : '%')))
}

/* ---- Training ------------------------------------------------------------------------------ */

/** m:ss from whole seconds (pace values, short durations): 5:12. */
function mss(totalSeconds: number): string {
  const s = Math.round(totalSeconds)
  const m = Math.floor(s / 60)
  return `${m}:${String(s % 60).padStart(2, '0')}`
}

/** Pace from seconds per km: "5:12" (unit "/km" separate). */
export function pace(secondsPerKm: Num): string {
  if (!ok(secondsPerKm) || secondsPerKm <= 0) return DASH
  return mss(secondsPerKm)
}

/** A pace difference in seconds per km, unsigned: "0:04" (the delta pill carries the arrow). */
export function paceDelta(seconds: Num): string {
  if (!ok(seconds)) return DASH
  return mss(Math.abs(seconds))
}

/** Duration from seconds: 1:09:17 · 47:12 (h:mm:ss, or m:ss under an hour). */
export function duration(seconds: Num): string {
  if (!ok(seconds) || seconds < 0) return DASH
  const s = Math.round(seconds)
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  const sec = s % 60
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}` : `${m}:${String(sec).padStart(2, '0')}`
}

/** Hours and minutes from seconds: 7:51 (sleep, weekly time). */
export function hoursMinutes(seconds: Num): string {
  if (!ok(seconds) || seconds < 0) return DASH
  const minutes = Math.round(seconds / 60)
  return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`
}

/** Distance from metres, in km: 42.2 (unit "km" separate). `digits` 1 by default, 2 for short ones. */
export function distance(meters: Num, digits = 1): string {
  if (!ok(meters)) return DASH
  return num(meters / 1000, digits)
}

/** Climb or descent in metres: 412 · 4,120. */
export function climb(meters: Num): string {
  return num(meters, 0)
}

/** Heart rate in bpm: 158. */
export function hr(bpm: Num): string {
  return num(bpm, 0)
}

/** Energy: 2,340. */
export function kcal(value: Num): string {
  return num(value, 0)
}

/** Body weight: 73.4. */
export function kg(value: Num, digits = 1): string {
  return num(value, digits)
}

/** Grams (macros): 164. */
export function grams(value: Num, digits = 0): string {
  return num(value, digits)
}

/* ---- Dates (ISO 'YYYY-MM-DD' is the user's local date; never shifted through UTC) ------------ */

export type DateInput = string | Date | null | undefined

/** '2026-11-12' -> a local Date at midnight; a full ISO timestamp -> that instant. */
export function toDate(value: DateInput): Date | null {
  if (value === null || value === undefined || value === '') return null
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value
  const day = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  if (day) return new Date(Number(day[1]), Number(day[2]) - 1, Number(day[3]))
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? null : d
}

/** A local Date -> 'YYYY-MM-DD' (for keys and the API, never for display). */
export function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

function fmtDate(value: DateInput, options: Intl.DateTimeFormatOptions): string {
  const d = toDate(value)
  return d ? dateFormat(options).format(d) : DASH
}

/** A short date is one token: a line never breaks inside "10 Nov" or "16 May 2026" (NBSP). */
function oneToken(text: string): string {
  return text.replace(/ /g, NBSP)
}

/** 12. nov · 12 Nov */
export const date = (value: DateInput) => oneToken(fmtDate(value, { day: 'numeric', month: 'short' }))
/** 12. nov 2026. · 12 Nov 2026 */
export const dateLong = (value: DateInput) => oneToken(fmtDate(value, { day: 'numeric', month: 'short', year: 'numeric' }))
/** čet · Thu */
export const weekday = (value: DateInput) => fmtDate(value, { weekday: 'short' })
/** č · T (week strips, calendar heads) */
export const weekdayNarrow = (value: DateInput) => fmtDate(value, { weekday: 'narrow' })
/** čet 12. nov · Thu 12 Nov */
export const dateWeekday = (value: DateInput) => fmtDate(value, { weekday: 'short', day: 'numeric', month: 'short' })
/** četvrtak 12. nov · Thursday 12 Nov (the day a form is about, spelled out) */
export const dateWeekdayLong = (value: DateInput) => fmtDate(value, { weekday: 'long', day: 'numeric', month: 'short' })
/** 12. · 12 (a day under a bar of a daily chart) */
export function dayOfMonth(value: DateInput): string {
  const d = toDate(value)
  return d ? `${d.getDate()}${currentLocale() === 'sr' ? '.' : ''}` : DASH
}
/** četvrtak, 12. novembar · Thursday 12 November (greeting eyebrow) */
export const dateFull = (value: DateInput) => fmtDate(value, { weekday: 'long', day: 'numeric', month: 'long' })
/** novembar 2026. · November 2026 */
export const monthYear = (value: DateInput) => fmtDate(value, { month: 'long', year: 'numeric' })
/** nov 2026. · Nov 2026 (a month with its year in a short line or on an axis; never a 2-digit year, which reads as a day in sr) */
export const monthShort = (value: DateInput) => oneToken(fmtDate(value, { month: 'short', year: 'numeric' }))
/** nov · Nov (a month on a chart axis whose tooltip carries the year) */
export const monthName = (value: DateInput) => fmtDate(value, { month: 'short' })
/** 9:05 (local time of a timestamp) */
export const time = (value: DateInput) => fmtDate(value, { hour: 'numeric', minute: '2-digit' })

/** "12 Nov – 18 Nov" style window label: two dates joined by an en dash. */
export function dateRange(from: DateInput, to: DateInput): string {
  const a = toDate(from)
  const b = toDate(to)
  if (!a || !b) return DASH
  return `${date(a)} – ${date(b)}`
}

/** A week in the fewest words: "9.–15. nov" / "9–15 Nov" inside one month, else "26. okt – 1. nov" / "26 Oct – 1 Nov". */
export function dateSpan(from: DateInput, to: DateInput): string {
  const a = toDate(from)
  const b = toDate(to)
  if (!a || !b) return DASH
  if (a.getFullYear() !== b.getFullYear() || a.getMonth() !== b.getMonth()) return dateRange(a, b)
  return `${a.getDate()}${currentLocale() === 'sr' ? '.' : ''}–${date(b)}`
}

/* ---- Deltas -------------------------------------------------------------------------------- */

export type Better = 'higher' | 'lower' | 'none'

export interface DeltaParts {
  dir: 'up' | 'down' | 'flat'
  /** The direction's meaning, not its sign: a pace going down is `better`. */
  tone: 'better' | 'worse' | 'neutral'
  /** The amount without its sign (the pill's glyph says up or down), formatted. */
  value: string
}

/**
 * A change against a named baseline, as the pieces of a `.mp-delta` pill. `better` says which way
 * is good for this metric ('lower' for pace and resting HR; 'none' when neither is, e.g. weight
 * or ACWR, which are described, never judged). `null` delta -> null (draw no pill).
 */
export function delta(change: Num, better: Better, format: (abs: number) => string = (v) => num(v)): DeltaParts | null {
  if (!ok(change)) return null
  const text = format(Math.abs(change))
  // a change that rounds to nothing is flat
  const flat = text === format(0)
  const dir = flat ? 'flat' : change > 0 ? 'up' : 'down'
  let tone: DeltaParts['tone'] = 'neutral'
  if (!flat && better !== 'none') tone = (dir === 'up') === (better === 'higher') ? 'better' : 'worse'
  return { dir, tone, value: text }
}

/** The glyph a delta pill always starts with. */
export function deltaGlyph(dir: 'up' | 'down' | 'flat'): string {
  return dir === 'up' ? '▲' : dir === 'down' ? '▼' : '●'
}

/* ---- Input --------------------------------------------------------------------------------- */

/**
 * A number the user typed: both separators are accepted ("12,4" and "12.4"); a grouping dot in
 * "2.340" is read as thousands only when it is followed by exactly three digits and there is no
 * comma. Empty -> null (unknown, not zero); anything unreadable -> NaN.
 */
export function parseDecimal(text: string | number | null | undefined): number | null {
  if (text === null || text === undefined) return null
  if (typeof text === 'number') return Number.isFinite(text) ? text : Number.NaN
  let s = text.trim().replace(/\s| /g, '').replace(MINUS, '-')
  if (s === '') return null
  if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.')
  else if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '')
  const value = Number(s)
  return Number.isFinite(value) ? value : Number.NaN
}

/**
 * A number as the text of an input: the language's decimal separator, no grouping, at most
 * `digits` decimals and no trailing zeros ("21,0975", "350"). Missing -> '' (an empty field, not
 * zero). `parseDecimal` does not read every such text back: in English "42.195" is a point
 * followed by three digits, which it takes for thousands. A field that prints with this reads
 * with a parser that knows what the field holds (lib/race.ts `parseKm`).
 */
export function decimalInput(value: Num, digits = 2): string {
  if (!ok(value)) return ''
  return numberFormat(digits, { minimumFractionDigits: 0, useGrouping: false }).format(value)
}
