/**
 * Nutrition writes, every one through the offline outbox
 * (lib/useOutbox.ts): a create carries a client_id (minted here when the caller gave none), an
 * edit sends only the fields that changed plus the `updated_at` it was made against, and a write
 * resolves as
 *   { status: 'sent', data }  the server has it (data = its answer), or
 *   { status: 'queued' }      kept on the device, sent on reconnect ("waiting to be sent").
 * A refusal (422 with codes per field, 409 stale with `current`, 403, 404) rejects with
 * OutboxRejected (`error.error.status`, `.code`, `.data`); writeErrorFields() reads the codes.
 *
 * Optimistic updates (the diary only): adding a meal draws it in its slot at once (`optimistic`,
 * then `queued` while it waits), deleting one takes it out; the slot and day sums are never added
 * up here - the slot is flagged `optimistic` until the server's day replaces the cache.
 */

import { useMutation, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { http } from '../http'
import { newClientId, OutboxRejected, type OutboxRequest } from '../../lib/outbox'
import { submitWrite } from '../../lib/useOutbox'
import { nutritionKeys } from './queries'
import type {
  AddMealBody,
  CopySlotBody,
  DiaryPayload,
  FoodBody,
  FoodWriteResult,
  Meal,
  MealItem,
  MealItemPatch,
  MealPatch,
  MealPhotosResult,
  MealPlanPayload,
  MealWriteResult,
  PhotoRef,
  PhotoUploadResult,
  PhotoWriteResult,
  PlanEntryBody,
  RecipeBody,
  RecipeView,
  ShoppingItem,
  ShoppingItemBody,
  ShoppingItemPatch,
  ShoppingPayload,
  Wish,
  WishBody,
} from './types'

export type WriteOutcome<T> = { status: 'sent'; data: T } | { status: 'queued' }

/** What a refusal says per field (422 codes), or {} for any other failure. */
export function writeErrorFields(error: unknown): Record<string, string[]> {
  if (!(error instanceof OutboxRejected)) return {}
  const data = error.error.data as { errors?: unknown } | undefined
  return data && typeof data.errors === 'object' && data.errors !== null ? (data.errors as Record<string, string[]>) : {}
}

/** The row as it is now, from a 409 (the edit was made against an older version). */
export function staleCurrent<T>(error: unknown): T | null {
  if (!(error instanceof OutboxRejected) || error.error.status !== 409) return null
  return ((error.error.data as { current?: T } | undefined)?.current ?? null) as T | null
}

const DIARY_LANDS: unknown[][] = [
  [...nutritionKeys.diaryAll],
  ['nutrition', 'stats'],
  [...nutritionKeys.planAll],
  ['nutrition', 'foods', 'suggestions'],
]

async function write<T>(request: Omit<OutboxRequest, 'scope'>): Promise<WriteOutcome<T>> {
  const r = await submitWrite({ scope: 'nutrition', ...request })
  return r.status === 'sent' ? { status: 'sent', data: r.data as T } : { status: 'queued' }
}

function withClientId<B extends object>(body: B & { client_id?: string }): B & { client_id: string } {
  return { ...body, client_id: body.client_id || newClientId() }
}

// ------------------------------------------------------------------------------- the diary cache

type DiarySnapshot = Array<[readonly unknown[], DiaryPayload | undefined]>

/** Every cached diary day that is `date` (the 'today' entry included). */
function diaries(qc: QueryClient, date: string | null): DiarySnapshot {
  return qc
    .getQueriesData<DiaryPayload>({ queryKey: nutritionKeys.diaryAll })
    .filter(([, d]) => d !== undefined && (date === null ? d.is_today : d.date === date))
}

function editDiaries(qc: QueryClient, date: string | null, edit: (d: DiaryPayload) => DiaryPayload): DiarySnapshot {
  const before = diaries(qc, date)
  for (const [key, d] of before) if (d) qc.setQueryData(key, edit(structuredClone(d)))
  return before
}

function restore(qc: QueryClient, snapshot: DiarySnapshot | undefined): void {
  for (const [key, d] of snapshot ?? []) qc.setQueryData(key, d)
}

/** Put the server's day in every cache of that date. */
function landDay(qc: QueryClient, day: DiaryPayload | undefined): void {
  if (!day) return
  for (const [key] of diaries(qc, day.date)) qc.setQueryData(key, day)
  if (day.is_today) qc.setQueryData(nutritionKeys.diary(null), day)
  qc.setQueryData(nutritionKeys.diary(day.date), day)
}

let tempId = -1

/** An optimistic meal: what the screen already knows (name, amount, its preview kcal) until the server answers. */
export interface MealPreview {
  name?: string
  amount?: number | null
  unit?: string | null
  grams?: number | null
  /** a recipe logged by weight: the share of a serving the grams are */
  servings?: number | null
  kcal?: number | null
}

function optimisticMeal(body: AddMealBody, preview: MealPreview | undefined, date: string): Meal {
  const id = tempId--
  const parsed = body.kind !== 'sentence'
  const item: MealItem | null = parsed
    ? {
        id,
        meal_id: id,
        kind: body.kind === 'food' ? 'food' : body.kind === 'quick' ? 'quick' : 'recipe',
        name: preview?.name ?? (body.kind === 'quick' ? (body.label ?? '') : ''),
        food_id: body.kind === 'food' ? body.food_id : null,
        recipe_id: body.kind === 'recipe' ? body.recipe_id : null,
        amount: preview?.amount ?? (body.kind === 'food' ? body.amount : body.kind === 'recipe' ? (body.servings ?? 1) : null),
        unit: preview?.unit ?? (body.kind === 'food' ? (body.unit ?? 'g') : body.kind === 'recipe' ? 'porcija' : null),
        grams: preview?.grams ?? null,
        servings: body.kind === 'recipe' ? (body.servings ?? preview?.servings ?? 1) : null,
        kcal: preview?.kcal ?? (body.kind === 'quick' ? body.kcal : 0),
        protein_g: body.kind === 'quick' ? (body.protein_g ?? null) : null,
        carb_g: body.kind === 'quick' ? (body.carb_g ?? null) : null,
        fat_g: body.kind === 'quick' ? (body.fat_g ?? null) : null,
        fiber_g: null,
        sugar_g: null,
        ethanol_g: null,
        basis: null,
        confidence: null,
        line: null,
        assumption: null,
        updated_at: null,
      }
    : null
  const empty = { kcal: null, protein_g: null, carb_g: null, fat_g: null, fiber_g: null, sugar_g: null, ethanol_g: null }
  return {
    id,
    client_id: body.client_id,
    local_date: date,
    time: body.time ?? null,
    slot: body.slot ?? null,
    status: parsed ? 'parsed' : 'pending',
    kind: body.kind,
    sentence: body.kind === 'sentence' ? body.sentence : (preview?.name ?? ''),
    source: body.kind === 'sentence' ? 'app' : 'manual',
    note: body.note ?? null,
    question: null,
    totals: item ? { ...empty, kcal: item.kcal } : empty,
    recipe: null,
    plan_entry_id: null,
    plan_match: null,
    items: item ? [item] : [],
    photos: [],
    created_at: null,
    updated_at: null,
    optimistic: true,
  }
}

function addToDay(d: DiaryPayload, meal: Meal): DiaryPayload {
  let slot = d.slots.find((s) => s.slot === meal.slot)
  if (!slot) {
    slot = { slot: meal.slot, logged: false, totals: { kcal: null, protein_g: null, carb_g: null, fat_g: null, fiber_g: null, sugar_g: null, ethanol_g: null }, unparsed: 0, floor: false, meal_ids: [], meals: [] }
    d.slots.push(slot)
  }
  slot.meals.push(meal)
  slot.meal_ids.push(meal.id)
  slot.logged = true
  slot.optimistic = true
  return d
}

function removeFromDay(d: DiaryPayload, mealId: number, itemId?: number): DiaryPayload {
  for (const s of d.slots) {
    const i = s.meals.findIndex((m) => m.id === mealId)
    if (i < 0) continue
    const meal = s.meals[i]
    if (itemId !== undefined && meal && meal.items.length > 1) {
      meal.items = meal.items.filter((it) => it.id !== itemId)
      meal.optimistic = true
    } else {
      s.meals.splice(i, 1)
      s.meal_ids = s.meal_ids.filter((id) => id !== mealId)
    }
    s.optimistic = true
  }
  return d
}

function markQueued(qc: QueryClient, clientId: string): void {
  for (const [key, d] of qc.getQueriesData<DiaryPayload>({ queryKey: nutritionKeys.diaryAll })) {
    if (!d) continue
    const next = structuredClone(d)
    let hit = false
    for (const s of next.slots) for (const m of s.meals) if (m.client_id === clientId) ((m.queued = true), (hit = true))
    if (hit) qc.setQueryData(key, next)
  }
}

// ------------------------------------------------------------------------------- meals

/** A create body whose client_id may be left out (it is minted). */
export type WithoutClientId<T> = T extends unknown ? Omit<T, 'client_id'> & { client_id?: string } : never

export interface AddMealVariables {
  /** a client_id is minted when missing (and kept on this object, so a retry repeats it) */
  body: WithoutClientId<AddMealBody>
  /** what to draw until the server answers */
  preview?: MealPreview
}

/** Log a food, a quick add, a recipe serving or a sentence (optimistic: drawn in its slot at once). */
export function useAddMealMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (vars: AddMealVariables) => {
      const body = ensureClientId(vars)
      return write<MealWriteResult>({
        method: 'POST',
        url: '/nutrition/meals',
        body: body as unknown as Record<string, unknown>,
        clientId: body.client_id,
        invalidate: DIARY_LANDS,
        label: body.kind === 'sentence' ? body.sentence.trim() || vars.preview?.name : vars.preview?.name,
      })
    },
    onMutate: async (vars) => {
      const body = ensureClientId(vars)
      await qc.cancelQueries({ queryKey: nutritionKeys.diaryAll })
      const date = body.date ?? null
      const meal = optimisticMeal(body, vars.preview, date ?? '')
      const snapshot = editDiaries(qc, date, (d) => addToDay(d, { ...meal, local_date: d.date }))
      return { snapshot }
    },
    onError: (_e, _v, ctx) => restore(qc, ctx?.snapshot),
    onSuccess: (outcome, vars) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
      else markQueued(qc, ensureClientId(vars).client_id)
    },
  })
}

/** The body with its client_id, minted once and kept on the variables (onMutate and mutationFn see the same object). */
function ensureClientId(vars: AddMealVariables): AddMealBody {
  if (!vars.body.client_id) vars.body.client_id = newClientId()
  return vars.body as AddMealBody
}

/** Move a meal (slot, time, day) or edit its note: only the fields that changed, plus updated_at. */
export function usePatchMealMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: MealPatch }) =>
      write<MealWriteResult & { from_day?: DiaryPayload }>({
        method: 'PATCH', url: `/nutrition/meals/${id}`, body: { ...patch }, invalidate: DIARY_LANDS, versionPath: 'meal.updated_at',
      }),
    onSuccess: (outcome) => {
      if (outcome.status !== 'sent') return
      landDay(qc, outcome.data.day)
      landDay(qc, outcome.data.from_day)
    },
  })
}

/** Delete a meal (optimistic: it leaves its slot at once). */
export function useDeleteMealMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: number; date?: string | null }) =>
      write<{ deleted: number; day: DiaryPayload }>({ method: 'DELETE', url: `/nutrition/meals/${id}`, invalidate: DIARY_LANDS }),
    onMutate: async ({ id, date }) => {
      await qc.cancelQueries({ queryKey: nutritionKeys.diaryAll })
      return { snapshot: editDiaries(qc, date ?? null, (d) => removeFromDay(d, id)) }
    },
    onError: (_e, _v, ctx) => restore(qc, ctx?.snapshot),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
    },
  })
}

/**
 * Copy a slot of one day into another (e.g. yesterday's breakfast into today), or only some of its
 * items (`item_ids`: a row of the diary, or the ticked part of a meal). Not drawn ahead: the copies
 * appear with the server's day (queued offline, the toast says so and its undo drops the write).
 */
export function useCopySlotMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (body: WithoutClientId<CopySlotBody>) =>
      write<{ meals: Meal[]; day: DiaryPayload; replayed: boolean }>({
        method: 'POST', url: '/nutrition/meals/copy-slot', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: DIARY_LANDS,
      }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
    },
  })
}

/** Change one item's amount / unit / servings, or a quick add's numbers. */
export function usePatchMealItemMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: MealItemPatch }) =>
      write<{ item: MealItem; meal: Meal; day: DiaryPayload }>({
        method: 'PATCH', url: `/nutrition/meal-items/${id}`, body: { ...patch }, invalidate: DIARY_LANDS, versionPath: 'item.updated_at',
      }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
    },
  })
}

/** Delete one item (the meal goes with its last one). Optimistic. */
export function useDeleteMealItemMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: number; mealId: number; date?: string | null }) =>
      write<{ deleted_item: number; deleted_meal: number | null; day: DiaryPayload }>({
        method: 'DELETE', url: `/nutrition/meal-items/${id}`, invalidate: DIARY_LANDS,
      }),
    onMutate: async ({ id, mealId, date }) => {
      await qc.cancelQueries({ queryKey: nutritionKeys.diaryAll })
      return { snapshot: editDiaries(qc, date ?? null, (d) => removeFromDay(d, mealId, id)) }
    },
    onError: (_e, _v, ctx) => restore(qc, ctx?.snapshot),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
    },
  })
}

// ------------------------------------------------------------------------------- foods

const FOOD_LANDS: unknown[][] = [[...nutritionKeys.foodsAll], [...nutritionKeys.recipesAll]]

/** A food of one's own (composition per 100 g, portions). */
export function useCreateFoodMutation() {
  return useMutation({
    mutationFn: (body: FoodBody) =>
      write<FoodWriteResult>({ method: 'POST', url: '/nutrition/foods', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: FOOD_LANDS, label: body.name }),
  })
}

/** Edit a food: only the fields that changed (+ updated_at). `refused` lists what a weaker source could not change. */
export function usePatchFoodMutation() {
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: FoodBody }) =>
      write<FoodWriteResult>({ method: 'PATCH', url: `/nutrition/foods/${id}`, body: { ...patch }, invalidate: FOOD_LANDS, versionPath: 'food.updated_at' }),
  })
}

/**
 * Copy on write: one's own copy of a shared food, with the edit applied to it (the fields that
 * changed). Asking again answers the copy already made (replayed).
 */
export function useCopyFoodMutation() {
  return useMutation({
    mutationFn: ({ id, edit }: { id: number; edit: FoodBody }) =>
      write<FoodWriteResult & { copied_from_id: number }>({
        method: 'POST', url: `/nutrition/foods/${id}/copy`, body: withClientId(edit) as unknown as Record<string, unknown>, invalidate: FOOD_LANDS, label: edit.name,
      }),
  })
}

/** Retire a food (archived) or bring it back. */
export function useArchiveFoodMutation() {
  return useMutation({
    mutationFn: ({ id, archived }: { id: number; archived: boolean }) =>
      write<FoodWriteResult>({ method: archived ? 'DELETE' : 'POST', url: archived ? `/nutrition/foods/${id}` : `/nutrition/foods/${id}/restore`, invalidate: FOOD_LANDS }),
  })
}

/** The favourite star (idempotent both ways). */
export function useFavouriteFoodMutation() {
  return useMutation({
    mutationFn: ({ id, favourite }: { id: number; favourite: boolean }) =>
      write<{ food_id: number; favourite: boolean }>({
        method: favourite ? 'PUT' : 'DELETE', url: `/nutrition/foods/${id}/favourite`, invalidate: [[...nutritionKeys.foodsAll]], coalesce: false,
      }),
  })
}

// ------------------------------------------------------------------------------- recipes

const RECIPE_LANDS: unknown[][] = [[...nutritionKeys.recipesAll], [...nutritionKeys.planAll], ['nutrition', 'foods', 'search']]

export function useCreateRecipeMutation() {
  return useMutation({
    mutationFn: (body: RecipeBody) =>
      write<{ recipe: RecipeView; replayed: boolean }>({ method: 'POST', url: '/nutrition/recipes', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: RECIPE_LANDS, label: body.name }),
  })
}

/** Edit a recipe (name, servings, cooked_g, note, archived, or the whole ingredient list). */
export function usePatchRecipeMutation() {
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: RecipeBody }) =>
      write<{ recipe: RecipeView }>({ method: 'PATCH', url: `/nutrition/recipes/${id}`, body: { ...patch }, invalidate: RECIPE_LANDS, versionPath: 'recipe.updated_at' }),
  })
}

export function useArchiveRecipeMutation() {
  return useMutation({
    mutationFn: ({ id }: { id: number }) => write<{ recipe: RecipeView }>({ method: 'DELETE', url: `/nutrition/recipes/${id}`, invalidate: RECIPE_LANDS }),
  })
}

/** The heart on a recipe: a wish for next week (idempotent), or take it back. */
export function useWishRecipeMutation() {
  return useMutation({
    mutationFn: ({ id, wished, servings }: { id: number; wished: boolean; servings?: number }) =>
      write<{ wish?: Wish }>({
        method: wished ? 'PUT' : 'DELETE',
        url: `/nutrition/recipes/${id}/wish`,
        body: wished ? withClientId({ servings }) : null,
        invalidate: RECIPE_LANDS,
        coalesce: false,
      }),
  })
}

// ------------------------------------------------------------------------------- meal plan

const PLAN_LANDS: unknown[][] = [[...nutritionKeys.planAll], [...nutritionKeys.shoppingAll]]

/** Add a recipe or a dish in words to a day and slot (the week's plan is made when there is none). */
export function useAddPlanEntryMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (body: WithoutClientId<PlanEntryBody>) =>
      write<{ entry_id: number; week: MealPlanPayload }>({ method: 'POST', url: '/nutrition/plan/entries', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: PLAN_LANDS }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') qc.setQueryData(nutritionKeys.plan(outcome.data.week.week_start), outcome.data.week)
    },
  })
}

/**
 * Every cached plan week, changed by `edit` on a copy; returns what was there for a rollback.
 */
function editPlanWeeks(qc: QueryClient, edit: (week: MealPlanPayload) => void): Array<[readonly unknown[], unknown]> {
  const before = qc.getQueriesData<unknown>({ queryKey: nutritionKeys.planAll })
  for (const [key, data] of before) {
    if (!data || typeof data !== 'object' || !Array.isArray((data as MealPlanPayload).days)) continue
    const next = structuredClone(data as MealPlanPayload)
    edit(next)
    qc.setQueryData(key, next)
  }
  return before
}

/**
 * Take a dish out of a day (optimistic: the line goes at once, an undo toast puts it back). The
 * slot's planned figures stay the server's until the refetch - a slot is never re-summed here;
 * only a slot left with no planned line loses its planned side.
 */
export function useDeletePlanEntryMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: number }) =>
      write<{ deleted: number; week: MealPlanPayload }>({ method: 'DELETE', url: `/nutrition/plan/entries/${id}`, invalidate: PLAN_LANDS }),
    onMutate: async ({ id }) => {
      await qc.cancelQueries({ queryKey: nutritionKeys.planAll })
      const before = editPlanWeeks(qc, (week) => {
        for (const day of week.days) {
          if (!day.entries.some((e) => e.id === id)) continue
          day.entries = day.entries.filter((e) => e.id !== id)
          for (const b of day.slots) {
            if (!b.planned?.entries.includes(id)) continue
            b.planned.entries = b.planned.entries.filter((e) => e !== id)
            if (!b.planned.entries.length) Object.assign(b, { planned: null, delta: null, delta_kcal_range: null })
          }
          day.slots = day.slots.filter((b) => b.planned || b.eaten)
        }
      })
      return { before }
    },
    onError: (_e, _v, ctx) => {
      for (const [key, data] of ctx?.before ?? []) qc.setQueryData(key, data)
    },
  })
}

/** A wish for next week: words and servings, or a recipe. */
export function useAddWishMutation() {
  return useMutation({
    mutationFn: (body: WithoutClientId<WishBody>) =>
      write<{ wish: Wish; replayed: boolean }>({ method: 'POST', url: '/nutrition/plan/wishes', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: [...PLAN_LANDS, [...nutritionKeys.recipesAll]] }),
  })
}

/** Take a wish back (optimistic, with the undo toast on the screen). */
export function useDeleteWishMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: number }) =>
      write<{ deleted: number }>({ method: 'DELETE', url: `/nutrition/plan/wishes/${id}`, invalidate: [...PLAN_LANDS, [...nutritionKeys.recipesAll]] }),
    onMutate: async ({ id }) => {
      await qc.cancelQueries({ queryKey: nutritionKeys.planAll })
      const before = editPlanWeeks(qc, (week) => {
        week.wishes = week.wishes.filter((w) => w.id !== id)
      })
      return { before }
    },
    onError: (_e, _v, ctx) => {
      for (const [key, data] of ctx?.before ?? []) qc.setQueryData(key, data)
    },
  })
}

// ------------------------------------------------------------------------------- shopping

const SHOP_LANDS: unknown[][] = [[...nutritionKeys.shoppingAll]]

/** Follow the plan again (checks on lines that stay and every own line are kept). */
export function useRegenerateShoppingMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ week }: { week?: string | null }) =>
      write<{ list: ShoppingPayload }>({ method: 'POST', url: '/nutrition/shopping/regenerate', body: week ? { week } : {}, invalidate: SHOP_LANDS }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') qc.setQueryData(nutritionKeys.shopping(outcome.data.list.week_start), outcome.data.list)
    },
  })
}

export function useAddShoppingItemMutation() {
  return useMutation({
    mutationFn: (body: WithoutClientId<ShoppingItemBody>) =>
      write<{ item: ShoppingItem; replayed: boolean }>({ method: 'POST', url: '/nutrition/shopping/items', body: withClientId(body) as unknown as Record<string, unknown>, invalidate: SHOP_LANDS, label: body.name }),
  })
}

/** Check or uncheck a line (optimistic: in a shop the network comes and goes), or edit one's own. */
export function usePatchShoppingItemMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, patch }: { id: number; patch: ShoppingItemPatch }) =>
      write<{ item: ShoppingItem }>({ method: 'PATCH', url: `/nutrition/shopping/items/${id}`, body: { ...patch }, invalidate: SHOP_LANDS, versionPath: 'item.updated_at' }),
    onMutate: async ({ id, patch }) => {
      if (patch.checked === undefined) return {}
      await qc.cancelQueries({ queryKey: nutritionKeys.shoppingAll })
      const before = qc.getQueriesData<ShoppingPayload>({ queryKey: nutritionKeys.shoppingAll })
      for (const [key, list] of before) {
        if (!list) continue
        const next = structuredClone(list)
        for (const g of next.groups) for (const it of g.items) if (it.id === id) it.checked = patch.checked
        qc.setQueryData(key, next)
      }
      return { before }
    },
    onError: (_e, _v, ctx) => {
      for (const [key, list] of ctx?.before ?? []) qc.setQueryData(key, list)
    },
  })
}

export function useDeleteShoppingItemMutation() {
  return useMutation({
    mutationFn: ({ id }: { id: number }) => write<{ deleted: number }>({ method: 'DELETE', url: `/nutrition/shopping/items/${id}`, invalidate: SHOP_LANDS }),
  })
}

// ------------------------------------------------------------------------------- photos

/**
 * Upload one picture (multipart, `file` + `kind`). Never through the outbox: a picture needs the
 * network, and its bytes are never kept on the device. `onProgress` gets 0-1 as it goes up.
 * Rejects with the axios error (toApiError reads it: 422 codes per field, 413 above nginx's limit).
 */
export async function uploadPhoto(
  file: Blob,
  kind: 'meal' | 'food_label',
  opts: { onProgress?: (fraction: number) => void; signal?: AbortSignal } = {},
): Promise<PhotoUploadResult> {
  const form = new FormData()
  form.append('file', file, file.type === 'image/png' ? 'photo.png' : file.type === 'image/webp' ? 'photo.webp' : 'photo.jpg')
  form.append('kind', kind)
  const { data } = await http.post<PhotoUploadResult>('/photos', form, {
    signal: opts.signal,
    timeout: 120_000,
    onUploadProgress: (e) => {
      if (e.total) opts.onProgress?.(Math.min(1, e.loaded / e.total))
    },
  })
  return data
}

/** Throw away an upload no meal took (best effort: the server sweeps what is left after a day). */
export function discardPhoto(id: number): void {
  void http.delete(`/photos/${id}`).catch(() => undefined)
}

/** Take a meal's photo out of every cached day (a delete, drawn at once). */
function dropPhoto(d: DiaryPayload, photoId: number): DiaryPayload {
  for (const s of d.slots) for (const m of s.meals) if (m.photos?.some((p) => p.id === photoId)) m.photos = m.photos.filter((p) => p.id !== photoId)
  return d
}

/** Add uploaded photos to a meal that exists (the diary's edit sheet). */
export function useAttachPhotosMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ mealId, photos }: { mealId: number; photos: PhotoRef[] }) =>
      write<MealPhotosResult>({ method: 'POST', url: `/nutrition/meals/${mealId}/photos`, body: { photos }, invalidate: DIARY_LANDS, label: 'Photo' }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day)
    },
  })
}

/** Say what a photo is: the dish or a nutrition label. */
export function usePatchPhotoMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id, kind }: { id: number; kind: 'meal' | 'food_label' }) =>
      write<PhotoWriteResult>({ method: 'PATCH', url: `/photos/${id}`, body: { kind }, invalidate: DIARY_LANDS }),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day ?? undefined)
    },
  })
}

/** Delete a photo (from its meal, or an upload no meal took). Optimistic: it leaves the day at once. */
export function useDeletePhotoMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ id }: { id: number; date?: string | null }) =>
      write<PhotoWriteResult>({ method: 'DELETE', url: `/photos/${id}`, invalidate: DIARY_LANDS }),
    onMutate: async ({ id, date }) => {
      await qc.cancelQueries({ queryKey: nutritionKeys.diaryAll })
      return { snapshot: editDiaries(qc, date ?? null, (d) => dropPhoto(d, id)) }
    },
    onError: (_e, _v, ctx) => restore(qc, ctx?.snapshot),
    onSuccess: (outcome) => {
      if (outcome.status === 'sent') landDay(qc, outcome.data.day ?? undefined)
    },
  })
}
