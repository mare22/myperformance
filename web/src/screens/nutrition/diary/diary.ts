import type { AddMealBody, FoodPortion, FoodRow, Meal, MealItem, MealSlot, PhotoRef, PhotoView, RecipeView, WithoutClientId } from '../../../api/nutrition'
import type { PhotoTile, ViewerPhoto } from '../../../components/ui'

/**
 * Dnevnik's pure helpers: the units a food can be counted in, grams and the live preview of a
 * serving, the default serving (last time first), and the body that puts a deleted row back (undo).
 * No sums of a slot or a day live here - those are the server's (DiaryPayload); the preview is one
 * serving's own arithmetic, shown before it is written.
 */

export const SLOT_ORDER: readonly MealSlot[] = ['dorucak', 'rucak', 'uzina', 'vecera']

/** Units resolved without a portion row (the API's Portions::MASS_UNITS). */
const MASS: Record<string, 'g' | 'kg' | 'ml' | 'l'> = { g: 'g', kg: 'kg', ml: 'ml', l: 'l' }

/** One way to count a food in the portion step: grams, millilitres, or one of its portions. */
export interface UnitChoice {
  /** stable key for the chip row */
  key: string
  /** what the API stores (`g`, `ml`, `kom`, `šolja`) */
  unit: string
  /** sent instead of `unit` for a portion (exact) */
  portionId: number | null
  /** grams in one of this unit */
  gramsEach: number
  /** a mass unit (g / ml): the amount is a quantity, not a count */
  mass: boolean
}

function fold(text: string): string {
  return text
    .toLowerCase()
    .replace(/đ/g, 'dj')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
}

/** The portions of a food, one per unit (the user's own first, as the API picks them). */
function portionsByUnit(portions: FoodPortion[]): FoodPortion[] {
  const out = new Map<string, FoodPortion>()
  for (const p of portions) {
    const key = fold(p.unit)
    const had = out.get(key)
    if (!had || (p.own && !had.own)) out.set(key, p)
  }
  return [...out.values()]
}

/** Grams always; millilitres when the food has its density (an `ml` portion); then every counted portion. */
export function unitChoices(food: Pick<FoodRow, 'portions'>): UnitChoice[] {
  const list = portionsByUnit(food.portions ?? [])
  const out: UnitChoice[] = [{ key: 'g', unit: 'g', portionId: null, gramsEach: 1, mass: true }]
  const ml = list.find((p) => fold(p.unit) === 'ml')
  if (ml) out.push({ key: 'ml', unit: 'ml', portionId: null, gramsEach: ml.grams, mass: true })
  for (const p of list) {
    if (MASS[fold(p.unit)]) continue
    out.push({ key: `p${p.id}`, unit: p.unit, portionId: p.id, gramsEach: p.grams, mass: false })
  }
  return out
}

/** The choice for a stored unit (`g`, `ml`, `kom`), or null when the food does not know it. */
export function choiceFor(choices: UnitChoice[], unit: string | null | undefined): UnitChoice | null {
  const u = fold(unit ?? 'g')
  if (u === 'kg') return choices.find((c) => c.unit === 'g') ?? null
  return choices.find((c) => fold(c.unit) === u) ?? null
}

export interface Serving {
  amount: number
  choice: UnitChoice
}

/** What to prefill: the last serving (in this slot when there is one), else one counted portion, else 100 g. */
export function defaultServing(food: FoodRow, choices: UnitChoice[]): Serving {
  const last = food.last_used
  if (last && last.amount !== null && last.amount > 0) {
    const unit = last.unit === 'kg' ? 'g' : last.unit
    const choice = choiceFor(choices, unit)
    if (choice) return { amount: last.unit === 'kg' ? last.amount * 1000 : last.amount, choice }
  }
  if (last && last.grams !== null && last.grams > 0) return { amount: last.grams, choice: choices[0]! }
  if (food.countable) {
    const choice = choices.find((c) => c.portionId === food.countable!.id) ?? choiceFor(choices, food.countable.unit)
    if (choice) return { amount: 1, choice }
  }
  return { amount: 100, choice: choices[0]! }
}

export interface Preview {
  grams: number
  kcal: number | null
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
}

/** One serving of a food from its composition per 100 g (a figure the food does not state stays null). */
export function foodPreview(food: Pick<FoodRow, 'per_100g'>, grams: number): Preview {
  const f = grams / 100
  const per = food.per_100g
  const one = (v: number | null) => (v === null ? null : v * f)
  return { grams, kcal: one(per.kcal), protein_g: one(per.protein_g), carb_g: one(per.carb_g), fat_g: one(per.fat_g) }
}

/** A logged item rescaled by a factor (the server rescales an item's own frozen numbers the same way). */
export function itemPreview(item: Pick<MealItem, 'kcal' | 'protein_g' | 'carb_g' | 'fat_g' | 'grams'>, factor: number): Preview {
  const one = (v: number | null) => (v === null ? null : v * factor)
  return { grams: (item.grams ?? 0) * factor, kcal: item.kcal * factor, protein_g: one(item.protein_g), carb_g: one(item.carb_g), fat_g: one(item.fat_g) }
}

/** A recipe's servings from its exact per-serving figures. */
export function recipePreview(recipe: Pick<RecipeView, 'per_serving' | 'serving_g'>, servings: number): Preview {
  const per = recipe.per_serving
  const one = (v: number | null | undefined) => (v === null || v === undefined ? null : v * servings)
  return { grams: (recipe.serving_g ?? 0) * servings, kcal: one(per?.kcal), protein_g: one(per?.protein_g), carb_g: one(per?.carb_g), fat_g: one(per?.fat_g) }
}

/** The macro that brings most of a food's energy (the row's dot), or null when it states none. */
export function leadMacro(per: { protein_g: number | null; carb_g: number | null; fat_g: number | null }): 'protein' | 'carbs' | 'fat' | null {
  const parts: Array<['protein' | 'carbs' | 'fat', number]> = [
    ['protein', (per.protein_g ?? 0) * 4],
    ['carbs', (per.carb_g ?? 0) * 4],
    ['fat', (per.fat_g ?? 0) * 9],
  ]
  const best = parts.reduce((a, b) => (b[1] > a[1] ? b : a))
  return best[1] > 0 ? best[0] : null
}

/** A unit is a mass unit (its amount reads "80 g", not "1 kom · 55 g"). */
export function isMassUnit(unit: string | null | undefined): boolean {
  return !!unit && !!MASS[fold(unit)]
}

/**
 * The create that puts a deleted row back (the undo toast). A food (or a costed line with its
 * food) by its amount and unit, a recipe serving by its servings, a sentence verbatim, anything
 * else as kcal with its macros and its name. The meal keeps its date, slot, time and note.
 */
export function undoBody(meal: Meal, item: MealItem | null): WithoutClientId<AddMealBody> | null {
  // a deleted meal's photos are detached on the server (kept a day): the undo takes them back -
  // when the whole meal goes (a sentence, or its last item)
  const photos: PhotoRef[] = (meal.photos ?? []).filter((p) => p.kind === 'meal' || p.kind === 'food_label').map((p) => ({ id: p.id, kind: p.kind as 'meal' | 'food_label' }))
  const goes = !item || meal.items.length <= 1
  const common = {
    date: meal.local_date,
    slot: meal.slot,
    ...(meal.time ? { time: meal.time.slice(0, 5) } : {}),
    ...(meal.note ? { note: meal.note } : {}),
    ...(goes && photos.length ? { photos } : {}),
  }
  if (!item) return meal.sentence.trim() || photos.length ? { kind: 'sentence', sentence: meal.sentence, ...common } : null
  if (item.kind === 'recipe' && item.recipe_id !== null) return { kind: 'recipe', recipe_id: item.recipe_id, servings: item.servings ?? item.amount ?? 1, ...common }
  if (item.food_id !== null && item.amount !== null && item.amount > 0 && item.unit) {
    return { kind: 'food', food_id: item.food_id, amount: item.amount, unit: item.unit, ...common }
  }
  if (item.food_id !== null && item.grams !== null && item.grams > 0) return { kind: 'food', food_id: item.food_id, amount: item.grams, unit: 'g', ...common }
  return {
    kind: 'quick',
    kcal: item.kcal,
    ...(item.protein_g !== null ? { protein_g: item.protein_g } : {}),
    ...(item.carb_g !== null ? { carb_g: item.carb_g } : {}),
    ...(item.fat_g !== null ? { fat_g: item.fat_g } : {}),
    ...(item.name ? { label: item.name } : {}),
    ...common,
  }
}

/**
 * A recipe serving logged by weight - a share of a serving that no half-serving step makes (100 g
 * of a 580 g loaf): the day says it in grams and its edit opens in grams.
 */
export function recipeByWeight(item: Pick<MealItem, 'kind' | 'grams' | 'servings' | 'amount'>): boolean {
  const s = item.servings ?? item.amount
  if (item.kind !== 'recipe' || item.grams === null || item.grams <= 0 || s === null || s <= 0) return false
  return Math.abs(s * 2 - Math.round(s * 2)) > 1e-6
}

/**
 * The count to pluralise "porcija" by (vue-i18n's Serbian rule reads whole numbers): 1 porcija,
 * 1,5 / 2-4 porcije, 5+ porcija; English: serving / servings.
 */
export function servingsChoice(n: number): number {
  return n === 1 ? 1 : n < 5 ? 2 : 5
}

// ---- photos -------------------------------------------------------------------------------------

type Translate = (key: string, named?: Record<string, unknown>) => string

/** A meal's name in a row or a title: its sentence in quotes, or - a picture and no words - "Obrok sa slike". */
export function mealName(meal: Pick<Meal, 'sentence' | 'photos'>, t: Translate, quoted = 'nutrition.diary.quoted'): string {
  const text = meal.sentence.trim()
  return text ? t(quoted, { text: meal.sentence }) : t('nutrition.photos.mealName')
}

/** A meal's photos as the squares of MpPhotos (the small copy). */
export function photoTiles(photos: PhotoView[] | undefined): PhotoTile[] {
  return (photos ?? []).map((p) => ({ key: p.id, src: p.thumb_url, kind: p.kind }))
}

/** A meal's photos for MpPhotoViewer (the full picture), each captioned with its kind and `context` (the slot). */
export function viewerPhotos(photos: Array<{ key: string | number; src: string; kind: string }>, t: Translate, context?: string): ViewerPhoto[] {
  return photos.map((p, i) => {
    const kind = t(p.kind === 'food_label' ? 'nutrition.photos.caption.food_label' : 'nutrition.photos.caption.meal')
    return {
      key: p.key,
      src: p.src,
      kind: p.kind,
      alt: t('nutrition.photos.alt', { n: i + 1, total: photos.length, kind: kind.toLowerCase() }),
      caption: context ? `${kind} · ${context}` : kind,
    }
  })
}
