/**
 * TanStack Query hooks for the nutrition read API.
 *
 * Keying rule (as in api/training): a query keyed by a view or a filter (a search text, the pantry
 * filters, a Statistika window) keeps showing the previous answer while the next one loads; a
 * query keyed by a date or an id (a diary day, one food, one recipe, a plan week, a shopping
 * week) never does - yesterday's meals under today's title would be a lie.
 *
 * Every key starts with 'nutrition'; writes (mutations.ts) refetch by prefix.
 */

import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import { toApiError } from '../errors'
import type {
  BarcodePayload,
  DiaryPayload,
  FoodDetail,
  FoodSearchPayload,
  FoodSort,
  FoodScope,
  FoodSource,
  FoodSuggestionsPayload,
  FoodsPayload,
  MealPlanPayload,
  MealSlot,
  NutritionStatsPayload,
  RecipesPayload,
  RecipeView,
  ShoppingPayload,
} from './types'

type Query = Record<string, string>

/** Drop empty values, booleans as 1/0, numbers via String(), keys sorted (one filter, one cache entry). */
function toQuery(params: object): Query {
  const out: Query = {}
  for (const key of Object.keys(params).sort()) {
    const value = (params as Record<string, unknown>)[key]
    if (value === undefined || value === null || value === '') continue
    out[key] = typeof value === 'boolean' ? (value ? '1' : '0') : String(value)
  }
  return out
}

export const nutritionKeys = {
  diaryAll: ['nutrition', 'diary'] as const,
  /** 'today' until the server says which date today is for the user */
  diary: (date: string | null) => ['nutrition', 'diary', date ?? 'today'] as const,
  foodsAll: ['nutrition', 'foods'] as const,
  search: (q: Query) => ['nutrition', 'foods', 'search', q] as const,
  suggestions: (q: Query) => ['nutrition', 'foods', 'suggestions', q] as const,
  foodsInfinite: (q: Query) => ['nutrition', 'foods', 'infinite', q] as const,
  food: (id: number) => ['nutrition', 'foods', 'detail', id] as const,
  barcode: (code: string) => ['nutrition', 'foods', 'barcode', code] as const,
  recipesAll: ['nutrition', 'recipes'] as const,
  recipes: (q: Query) => ['nutrition', 'recipes', 'list', q] as const,
  recipe: (id: number) => ['nutrition', 'recipes', 'detail', id] as const,
  stats: (q: Query) => ['nutrition', 'stats', q] as const,
  planAll: ['nutrition', 'plan'] as const,
  plan: (week: string | null) => ['nutrition', 'plan', 'week', week ?? 'this'] as const,
  shoppingAll: ['nutrition', 'shopping'] as const,
  shopping: (week: string | null) => ['nutrition', 'shopping', week ?? 'this'] as const,
}

async function get<T>(path: string, params: Query = {}, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

// ------------------------------------------------------------------------------- params

export interface FoodSearchParams {
  q: string
  slot?: MealSlot | null
  limit?: number
}

export interface FoodListParams {
  q?: string
  /** comma separated */
  source?: FoodSource | string
  has_portions?: boolean
  /** used in the last N days */
  used_days?: number
  favourite?: boolean
  own?: boolean
  archived?: boolean
  /** pantry (own + the catalogue rows one uses) | all; the server's default follows q */
  scope?: FoodScope
  sort?: FoodSort
  limit?: number
  offset?: number
}

export interface RecipeListParams {
  q?: string
  archived?: boolean
}

/** The training screens' window presets (range '30d' | '12w' | '6m' | '1y' | 'ytd' | 'all' ...) or start/end. */
export interface NutritionStatsParams {
  range?: string
  start?: string
  end?: string
}

// ------------------------------------------------------------------------------- fetchers

export const fetchDiary = (date: string | null, signal?: AbortSignal) =>
  get<DiaryPayload>(date ? `/nutrition/diary/${date}` : '/nutrition/diary', {}, signal)
const fetchFoodSearch = (q: Query, signal?: AbortSignal) => get<FoodSearchPayload>('/nutrition/foods/search', q, signal)
const fetchFoodSuggestions = (q: Query, signal?: AbortSignal) => get<FoodSuggestionsPayload>('/nutrition/foods/suggestions', q, signal)
const fetchFoods = (q: Query, signal?: AbortSignal) => get<FoodsPayload>('/nutrition/foods', q, signal)
const fetchFood = (id: number, signal?: AbortSignal) => get<FoodDetail>(`/nutrition/foods/${id}`, {}, signal)
/** A food by barcode: own foods first, then the catalogue; null when nothing has it (the API's 404). */
async function fetchBarcode(code: string, signal?: AbortSignal): Promise<BarcodePayload | null> {
  try {
    return await get<BarcodePayload>(`/nutrition/foods/barcode/${encodeURIComponent(code)}`, {}, signal)
  } catch (error) {
    if (toApiError(error).status === 404) return null
    throw error
  }
}
const fetchRecipes = (q: Query, signal?: AbortSignal) => get<RecipesPayload>('/nutrition/recipes', q, signal)
const fetchRecipe = (id: number, signal?: AbortSignal) => get<RecipeView>(`/nutrition/recipes/${id}`, {}, signal)
export const fetchNutritionStats = (q: Query, signal?: AbortSignal) => get<NutritionStatsPayload>('/nutrition/stats', q, signal)
const fetchMealPlan = (week: string | null, signal?: AbortSignal) =>
  get<MealPlanPayload>('/nutrition/plan', week ? { week } : {}, signal)
const fetchShopping = (week: string | null, signal?: AbortSignal) =>
  get<ShoppingPayload>('/nutrition/shopping', week ? { week } : {}, signal)

// ------------------------------------------------------------------------------- hooks

/** Dnevnik: one day (null = today). Keyed by the date: never shows another day while loading. */
export function useDiaryQuery(date: MaybeRefOrGetter<string | null | undefined>) {
  const key = computed(() => nutritionKeys.diary(toValue(date) ?? null))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchDiary(queryKey[2] === 'today' ? null : queryKey[2], signal),
  })
}

/** The add flow's autosuggest (enable it from 1 character). Keeps the previous list while typing. */
export function useFoodSearchQuery(params: MaybeRefOrGetter<FoodSearchParams>) {
  const key = computed(() => nutritionKeys.search(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchFoodSearch(queryKey[3], signal),
    enabled: () => (toValue(params).q ?? '').trim().length > 0,
    placeholderData: keepPreviousData,
    staleTime: 60_000,
  })
}

/** Before anything is typed: recent, frequent, favourites and recent recipes for a slot. */
export function useFoodSuggestionsQuery(slot: MaybeRefOrGetter<MealSlot | null | undefined>) {
  const key = computed(() => nutritionKeys.suggestions(toQuery({ slot: toValue(slot) ?? undefined })))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchFoodSuggestions(queryKey[3], signal),
    placeholderData: keepPreviousData,
    staleTime: 60_000,
  })
}

/** Namirnice as an endless list (pages of `limit`, the next offset from `has_more`). */
export function useFoodsInfiniteQuery(params: MaybeRefOrGetter<Omit<FoodListParams, 'offset'>>) {
  const key = computed(() => nutritionKeys.foodsInfinite(toQuery(toValue(params))))
  return useInfiniteQuery({
    queryKey: key,
    queryFn: ({ queryKey, pageParam, signal }) => fetchFoods({ ...queryKey[3], offset: String(pageParam) }, signal),
    initialPageParam: 0,
    getNextPageParam: (last: FoodsPayload) => (last.has_more ? last.offset + last.count : undefined),
    placeholderData: keepPreviousData,
  })
}

/** One food. Keyed by id. */
export function useFoodQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  const key = computed(() => nutritionKeys.food(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchFood(queryKey[3], signal),
    enabled: () => (toValue(id) ?? 0) > 0,
  })
}

/** A food by barcode (4-14 digits); null = nothing has it. Keyed by the code; off until one is given. */
export function useBarcodeQuery(code: MaybeRefOrGetter<string | null | undefined>) {
  const key = computed(() => nutritionKeys.barcode(toValue(code) ?? ''))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchBarcode(queryKey[3], signal),
    enabled: () => /^\d{4,14}$/.test(toValue(code) ?? ''),
    staleTime: 60_000,
  })
}

/** Recepti: the book (q filters by name, folded). */
export function useRecipesQuery(params: MaybeRefOrGetter<RecipeListParams> = {}) {
  const key = computed(() => nutritionKeys.recipes(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchRecipes(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/** One recipe with its items. Keyed by id. */
export function useRecipeQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  const key = computed(() => nutritionKeys.recipe(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchRecipe(queryKey[3], signal),
    enabled: () => (toValue(id) ?? 0) > 0,
  })
}

/** Statistika -> Ishrana: a window (the training presets). Keeps the previous window while loading. */
export function useNutritionStatsQuery(params: MaybeRefOrGetter<NutritionStatsParams> = {}) {
  const key = computed(() => nutritionKeys.stats(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchNutritionStats(queryKey[2], signal),
    placeholderData: keepPreviousData,
  })
}

/**
 * Plan ishrane: the week holding `week` (any day of it; null = this week). Keyed by the date.
 * `enabled` (default on) lets a screen read a neighbouring week only when it needs it (tomorrow on
 * the week's last day).
 */
export function useMealPlanQuery(week: MaybeRefOrGetter<string | null | undefined>, enabled: MaybeRefOrGetter<boolean> = true) {
  const key = computed(() => nutritionKeys.plan(toValue(week) ?? null))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchMealPlan(queryKey[3] === 'this' ? null : queryKey[3], signal),
    enabled: () => toValue(enabled),
  })
}

/** Kupovina: the week's list (the first read of a planned week makes it). Keyed by the date. */
export function useShoppingQuery(week: MaybeRefOrGetter<string | null | undefined>) {
  const key = computed(() => nutritionKeys.shopping(toValue(week) ?? null))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchShopping(queryKey[2] === 'this' ? null : queryKey[2], signal),
  })
}
