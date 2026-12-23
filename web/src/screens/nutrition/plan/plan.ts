import { useI18n } from 'vue-i18n'
import type { MacroFigures, MealSlot, PlanEntry, PlanSlotBlock } from '../../../api/nutrition'
import { addDays } from '../../../lib/calendar'
import { DASH, currentLocale, date, dateLong, grams, kcal, num, signed, toDate } from '../../../lib/format'

/**
 * Plan ishrane's words and small pure helpers. Nothing here sums a slot or a day: every figure is
 * the API's (MealPlanPayload, DiaryPayload); this file only says them.
 */

export const MACROS = [
  { key: 'protein_g', tone: 'protein', short: 'p' },
  { key: 'carb_g', tone: 'carbs', short: 'c' },
  { key: 'fat_g', tone: 'fat', short: 'f' },
] as const

/** "9.–15. nov" · "26. okt – 1. nov" · "29. dec 2025. – 4. jan 2026." (en: "9–15 Nov"). */
export function weekRange(start: string, end: string): string {
  const a = toDate(start)
  const b = toDate(end)
  if (!a || !b) return DASH
  if (a.getFullYear() !== b.getFullYear()) return `${dateLong(a)} – ${dateLong(b)}`
  if (a.getMonth() !== b.getMonth()) return `${date(a)} – ${date(b)}`
  return currentLocale() === 'sr' ? `${a.getDate()}.–${date(b)}` : `${a.getDate()}–${date(b)}`
}

/** The same weekday a week away. */
export function shiftWeek(day: string, by: number): string {
  return addDays(day, 7 * by)
}

/** Planned kcal of a slot or an entry as text: "642", "800–1.100", or the dash. */
export function plannedText(p: { kcal: number | null; kcal_range: [number, number] | null } | null | undefined): string {
  if (!p) return DASH
  if (p.kcal_range) return `${kcal(p.kcal_range[0])}–${kcal(p.kcal_range[1])}`
  return p.kcal === null ? DASH : kcal(p.kcal)
}

/** The planned kcal that fits inside a ring: a range as its midpoint with "~". */
export function plannedRingText(p: { kcal: number | null; kcal_range: [number, number] | null } | null | undefined): string {
  if (!p) return DASH
  if (p.kcal_range) return `~${kcal((p.kcal_range[0] + p.kcal_range[1]) / 2)}`
  return p.kcal === null ? DASH : kcal(p.kcal)
}

/** A day's planned kcal: "1.525", "~1.662" (a range counted at its midpoint), "≥ 1.200" (a dish not costed). */
export function dayPlannedText(d: { planned_kcal: number | null; planned_kcal_partial: boolean; planned_kcal_range: [number, number] | null }): string | null {
  if (d.planned_kcal === null) return null
  return `${d.planned_kcal_partial ? '≥ ' : d.planned_kcal_range ? '~' : ''}${kcal(d.planned_kcal)}`
}

/** The ring's full circle for a slot: the plan's kcal (a range's upper end), null when not costed. */
export function plannedLimit(p: PlanSlotBlock['planned']): number | null {
  if (!p) return null
  if (p.kcal_range) return p.kcal_range[1]
  return p.kcal
}

/** "+94" / "−5" / "±0": a difference as a quantity, never a verdict. */
export function signedKcal(n: number): string {
  return Math.round(n) === 0 ? `±${num(0)}` : signed(n)
}

/** A macro's grams, or the dash. */
export function g(v: number | null | undefined): string {
  return v === null || v === undefined ? DASH : grams(v)
}

/** sr: 1 porcija · 1,5 / 2-4 porcije · 5+ porcija (vue-i18n's Serbian rule reads whole numbers). */
function servingsChoice(n: number): number {
  return n === 1 ? 1 : n < 5 ? 2 : 5
}

/** The plan's and the log's words that every piece of the screen shares. */
export function usePlanWords() {
  const { t } = useI18n()
  const slotName = (slot: MealSlot | null) => t(`nutrition.plan.slot.${slot ?? 'none'}`)
  const servings = (n: number) => t('nutrition.plan.servings', { n: num(n, Number.isInteger(n) ? 0 : 1) }, servingsChoice(n))
  /** what an entry is, in a few words: "porcija 2 od 5 · zamrzivač", "recept", "napolju · 2 pića" */
  function entryInfo(e: PlanEntry): string {
    const parts: string[] = []
    if (e.servings !== 1) parts.push(servings(e.servings))
    if (e.portion) parts.push(t('nutrition.plan.portion', { n: num(e.portion.n), of: num(e.portion.of) }))
    if (e.frozen) parts.push(t('nutrition.plan.frozen'))
    if (e.source.kind === 'out') parts.push(t('nutrition.plan.source.out'))
    else if (e.source.kind === 'staple') parts.push(t('nutrition.plan.source.staple'))
    else if (e.source.kind === 'recipe') parts.push(t('nutrition.plan.source.recipe'))
    if (e.drinks !== null) parts.push(t('nutrition.plan.drinks', { n: num(e.drinks) }, e.drinks))
    if (e.time) parts.push(e.time.slice(0, 5))
    if (e.info) parts.push(e.info)
    return parts.join(' · ')
  }
  /** "P 20 · UH 94 · M 13 g" */
  function macroLine(m: MacroFigures | null | undefined): string {
    if (!m) return ''
    return `${t('nutrition.plan.short.p')} ${g(m.protein_g)} · ${t('nutrition.plan.short.c')} ${g(m.carb_g)} · ${t('nutrition.plan.short.f')} ${g(m.fat_g)} g`
  }
  return { t, slotName, servings, entryInfo, macroLine }
}

export function capital(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1)
}
