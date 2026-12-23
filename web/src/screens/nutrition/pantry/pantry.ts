import type { QueryClient } from '@tanstack/vue-query'
import { useI18n } from 'vue-i18n'
import type { InfiniteData } from '@tanstack/vue-query'
import { nutritionKeys } from '../../../api/nutrition'
import type { FoodDetail, FoodPortion, FoodProvenance, FoodRow, FoodSource, FoodsPayload, MealSlot, RecipeView, RecipesPayload } from '../../../api/nutrition'
import { OutboxRejected } from '../../../lib/outbox'
import type { Tone } from '../../../components/ui'
import { currentLocale, dateLong, grams as fmtGrams, num } from '../../../lib/format'

/**
 * What Namirnice and Recepti share: the words for a source, a slot and a unit, the energy split of
 * the three macros, the amounts a food can be counted in, and the optimistic star / heart on
 * every cached list. Numbers stay numbers here; the screens format them at render time.
 */

export const SOURCES: readonly FoodSource[] = ['athlete', 'label', 'web', 'estimate'] as const

/** One tone per source, strongest first; the estimate has none (described, never judged). */
export const SOURCE_TONE: Record<FoodSource, Tone | undefined> = { athlete: 'accent', label: 'ok', web: 'info', estimate: undefined }

export const SLOTS: readonly MealSlot[] = ['dorucak', 'rucak', 'uzina', 'vecera'] as const

/** Atwater factors: kcal per gram of protein, carbohydrate, fat and alcohol. */
const ATWATER = { protein: 4, carbs: 4, fat: 9, ethanol: 7 } as const

export type MacroKey = 'protein' | 'carbs' | 'fat'
export const MACROS: readonly MacroKey[] = ['protein', 'carbs', 'fat'] as const

export interface MacroGrams {
  protein: number | null
  carbs: number | null
  fat: number | null
}

/**
 * The share of the macros' energy each one carries (0-1), or null when any of the three is
 * unknown: a split with a missing macro would be a guess.
 */
export function energySplit(m: MacroGrams): Record<MacroKey, number> | null {
  if (m.protein === null || m.carbs === null || m.fat === null) return null
  const e = { protein: m.protein * ATWATER.protein, carbs: m.carbs * ATWATER.carbs, fat: m.fat * ATWATER.fat }
  const total = e.protein + e.carbs + e.fat
  if (total <= 0) return null
  return { protein: e.protein / total, carbs: e.carbs / total, fat: e.fat / total }
}

/** The energy the macros themselves add up to (kcal), or null with one unknown. */
export function macroKcal(m: MacroGrams, ethanol: number | null = null): number | null {
  if (m.protein === null || m.carbs === null || m.fat === null) return null
  return m.protein * ATWATER.protein + m.carbs * ATWATER.carbs + m.fat * ATWATER.fat + (ethanol ?? 0) * ATWATER.ethanol
}

/** The macro that carries most of the energy: the colour of a food's dot. */
export function dominantMacro(m: MacroGrams): MacroKey | undefined {
  const split = energySplit(m)
  if (!split) return undefined
  return MACROS.reduce((a, b) => (split[b] > split[a] ? b : a))
}

export function macrosOf(row: { protein_g: number | null; carb_g: number | null; fat_g: number | null } | null | undefined): MacroGrams {
  return { protein: row?.protein_g ?? null, carbs: row?.carb_g ?? null, fat: row?.fat_g ?? null }
}

/** A gram figure with one decimal under 10 g (2,6 g), whole above (23 g). */
export function gramsText(value: number | null | undefined): string {
  return value !== null && value !== undefined && Math.abs(value) < 10 ? num(value, 1) : fmtGrams(value)
}

/**
 * A number put back into an input the user edits: no grouping (1500, not 1.500), at most two
 * decimals without trailing zeros, the locale's decimal sign (12,5 in Serbian). Empty for unknown.
 */
export function inputText(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return ''
  const text = Number.isInteger(value) ? String(value) : String(Number(value.toFixed(2)))
  return currentLocale() === 'sr' ? text.replace('.', ',') : text
}

// ------------------------------------------------------------------------------- units

/** One way to count a food: grams, or one of its portions (unit -> grams). */
export interface CountUnit {
  unit: string
  /** grams in one of it */
  grams: number
  portionId?: number
}

/** Grams first, then the food's portions (ml only through a portion the pantry knows). */
export function unitsOf(food: Pick<FoodRow, 'portions'>): CountUnit[] {
  const out: CountUnit[] = [{ unit: 'g', grams: 1 }]
  for (const p of food.portions) if (p.unit !== 'g') out.push({ unit: p.unit, grams: p.grams, portionId: p.id })
  return out
}

/** What to offer first when a food is logged or added to a recipe: its last serving, else one countable portion, else 100 g. */
export function defaultAmount(food: Pick<FoodRow, 'portions' | 'countable' | 'last_used'>): { amount: number; unit: string } {
  const last = food.last_used
  if (last && last.amount !== null && last.unit && (last.unit === 'g' || food.portions.some((p) => p.unit === last.unit))) {
    return { amount: last.amount, unit: last.unit }
  }
  const countable: FoodPortion | null = food.countable
  if (countable) return { amount: 1, unit: countable.unit }
  return { amount: 100, unit: 'g' }
}

// ------------------------------------------------------------------------------- words

/**
 * The note a person wrote on a food. A catalogue row's note is the importer's (English, with the
 * dataset and its id) and its provenance says the same in the reader's language, so it is not
 * shown; one's own food - a copy of a catalogue row included - shows its own.
 */
export function userNote(food: Pick<FoodRow, 'own' | 'provenance' | 'source_note'> | null | undefined): string | null {
  if (!food) return null
  return food.own || !food.provenance ? food.source_note ?? null : null
}

/** A release: a date in it is formatted (an Open Food Facts dump, "Foundation Foods 2026-10-29"); a month stays as the dataset names it. */
function releaseText(version: string | null): string | null {
  if (!version) return null
  const m = /^(.*?)\s*(\d{4}-\d{2}-\d{2})$/.exec(version)
  if (!m) return version
  const day = dateLong(m[2] ?? '')
  return m[1] ? `${m[1]} ${day}` : day
}

/** A unit as a message key: lower case, diacritics folded (kašika -> kasika, đ -> dj). */
function unitKey(unit: string): string {
  return unit
    .toLowerCase()
    .replace(/đ/g, 'dj')
    .replace(/[čć]/g, 'c')
    .replace(/š/g, 's')
    .replace(/ž/g, 'z')
    .replace(/[^a-z0-9]/g, '_')
}

export function usePantryWords() {
  const { t, te } = useI18n()
  return {
    source: (s: FoodSource | null | undefined) => (s ? t(`nutrition.pantry.source.${s}`) : t('nutrition.pantry.source.unknown')),
    /** the open dataset a food came from, by name ("Open Food Facts"); '' for one made in the app */
    dataset: (p: FoodProvenance | null | undefined) => (p ? t(`nutrition.provenance.dataset.${p.dataset}`) : ''),
    /** "Izvor: Open Food Facts (ODbL)" - the attribution its licence asks for */
    provenance: (p: FoodProvenance | null | undefined) => (p ? t(`nutrition.provenance.line.${p.dataset}`) : ''),
    /** the release as the reader writes dates: a dump date formatted ("13. nov 2026."), "SR Legacy 2018-04" as it is */
    release: (p: FoodProvenance | null | undefined) => releaseText(p?.version ?? null),
    slot: (s: MealSlot | null | undefined) => t(`nutrition.pantry.slot.${s ?? 'none'}`),
    /** a unit in the reader's language when it is one of the common ones (kom, kašika...), else the pantry's own word */
    unit: (u: string | null | undefined) => {
      if (!u) return ''
      const key = `nutrition.pantry.unit.${unitKey(u)}`
      return te(key) ? t(key) : u
    },
    macro: (m: MacroKey) => t(`nutrition.pantry.macro.${m}`),
    macroShort: (m: MacroKey) => t(`nutrition.pantry.macroShort.${m}`),
    /** the label of a macro's tile in a row of three (one line on a phone) */
    macroTile: (m: MacroKey) => t(`nutrition.pantry.macroTile.${m}`),
    /** an amount as typed: "1,5 kom" · "120 g" */
    amount(amount: number | null | undefined, unit: string | null | undefined): string {
      if (amount === null || amount === undefined) return ''
      const digits = Number.isInteger(amount) ? 0 : Math.abs(amount) < 10 ? 1 : 0
      return `${num(amount, digits)} ${this.unit(unit) || 'g'}`
    },
    /** "4 porcije" · "1,5 porcija" (a fraction takes the genitive) */
    servings(n: number | null | undefined): string {
      if (n === null || n === undefined) return t('nutrition.recipe.noServings')
      const count = Number.isInteger(n) ? n : 5
      return `${num(n, Number.isInteger(n) ? 0 : 1)}\u00a0${t('nutrition.recipe.servingsUnit', count)}`
    },
    /** a validation code from the API in words (falls back to a generic sentence) */
    error: (code: string | undefined) => (code && te(`nutrition.pantry.errors.${code}`) ? t(`nutrition.pantry.errors.${code}`) : t('nutrition.pantry.errors.invalid')),
  }
}

/** The first validation code per field of a refusal (`{field: code}`), or {} for any other failure. */
export function fieldCodes(error: unknown): Record<string, string> {
  if (!(error instanceof OutboxRejected)) return {}
  const data = error.error.data as { errors?: Record<string, string[]> } | undefined
  const out: Record<string, string> = {}
  for (const [field, codes] of Object.entries(data?.errors ?? {})) if (codes[0]) out[field] = codes[0]
  return out
}

/** The refusal's status and code (409 stale, 403 shared_food_readonly...), or nulls (offline, network). */
export function refusal(error: unknown): { status: number | null; code: string | null } {
  return error instanceof OutboxRejected ? { status: error.error.status, code: error.error.code } : { status: null, code: null }
}

// ------------------------------------------------------------------------------- optimistic star / heart

type FoodsCache = FoodsPayload | InfiniteData<FoodsPayload> | FoodDetail | undefined

function patchFoodRows<T extends FoodRow>(rows: T[], id: number, change: Partial<FoodRow>): T[] {
  return rows.map((r) => (r.id === id ? { ...r, ...change } : r))
}

/** Star or unstar a food in every cached pantry page and its detail at once (the server answer follows). */
export function setFavouriteInCache(qc: QueryClient, id: number, favourite: boolean): void {
  for (const [key, data] of qc.getQueriesData<FoodsCache>({ queryKey: nutritionKeys.foodsAll })) {
    if (!data) continue
    if ('pages' in data) qc.setQueryData(key, { ...data, pages: data.pages.map((p) => ({ ...p, foods: patchFoodRows(p.foods, id, { favourite }) })) })
    else if ('foods' in data && Array.isArray(data.foods)) qc.setQueryData(key, { ...data, foods: patchFoodRows(data.foods, id, { favourite }) })
    else if ('id' in data && data.id === id) qc.setQueryData(key, { ...data, favourite })
  }
}

type RecipesCache = RecipesPayload | RecipeView | undefined

/** The heart on a recipe in every cached list and its detail at once. */
export function setWishedInCache(qc: QueryClient, id: number, wished: boolean): void {
  for (const [key, data] of qc.getQueriesData<RecipesCache>({ queryKey: nutritionKeys.recipesAll })) {
    if (!data) continue
    if ('recipes' in data) qc.setQueryData(key, { ...data, recipes: data.recipes.map((r) => (r.id === id ? { ...r, wished } : r)) })
    else if (data.id === id) qc.setQueryData(key, { ...data, wished })
  }
}
