import { computed } from 'vue'
import { useRoute, useRouter, type LocationQuery, type LocationQueryRaw } from 'vue-router'
import type { FoodListParams, FoodSort, FoodSource } from '../../../api/nutrition'
import { SOURCES } from './pantry'

/**
 * Namirnice keeps what it shows in the URL query, in the API's own spelling (q, source,
 * has_portions, used_days, favourite, archived, sort), so a filtered pantry is a link, the back
 * button from a food returns to it and a reload keeps it. Absent keys are the server's defaults
 * (every food, A-Z). "Korišćeno nedavno" is the last 30 days.
 */

export const FOOD_SORTS: readonly FoodSort[] = ['name', 'recent', 'uses', 'kcal'] as const
const RECENT_DAYS = 30
const PAGE = 40

export interface PantryState {
  q: string
  sources: FoodSource[]
  hasPortions: boolean
  recent: boolean
  favourite: boolean
  /** the retired foods instead of the pantry (to bring one back) */
  archived: boolean
  sort: FoodSort
}

function one(query: LocationQuery, key: string): string | undefined {
  const raw = query[key]
  const value = Array.isArray(raw) ? raw[0] : raw
  return value === null || value === undefined || value === '' ? undefined : String(value)
}

function readPantryQuery(query: LocationQuery): PantryState {
  const sort = one(query, 'sort') as FoodSort | undefined
  return {
    q: one(query, 'q') ?? '',
    sources: (one(query, 'source') ?? '').split(',').filter((s): s is FoodSource => (SOURCES as readonly string[]).includes(s)),
    hasPortions: one(query, 'has_portions') === '1',
    recent: one(query, 'used_days') !== undefined,
    favourite: one(query, 'favourite') === '1',
    archived: one(query, 'archived') === '1',
    sort: sort && FOOD_SORTS.includes(sort) ? sort : 'name',
  }
}

function pantryQueryOf(state: PantryState): LocationQueryRaw {
  const q: Record<string, string> = {}
  if (state.q.trim()) q.q = state.q.trim()
  if (state.sources.length) q.source = SOURCES.filter((s) => state.sources.includes(s)).join(',')
  if (state.hasPortions) q.has_portions = '1'
  if (state.recent) q.used_days = String(RECENT_DAYS)
  if (state.favourite) q.favourite = '1'
  if (state.archived) q.archived = '1'
  if (state.sort !== 'name') q.sort = state.sort
  return q
}

/** The list request for a state (one page size; the infinite query adds the offset). */
export function listParams(state: PantryState): Omit<FoodListParams, 'offset'> {
  return {
    q: state.q.trim() || undefined,
    source: state.sources.length ? SOURCES.filter((s) => state.sources.includes(s)).join(',') : undefined,
    has_portions: state.hasPortions || undefined,
    used_days: state.recent ? RECENT_DAYS : undefined,
    favourite: state.favourite || undefined,
    archived: state.archived || undefined,
    sort: state.sort,
    limit: PAGE,
  }
}

/** How many narrowings are on (beyond the search text). */
export function narrowings(state: PantryState): number {
  return state.sources.length + Number(state.hasPortions) + Number(state.recent) + Number(state.favourite) + Number(state.archived)
}

export function usePantryQuery() {
  const route = useRoute()
  const router = useRouter()
  const state = computed(() => readPantryQuery(route.query))
  /** Change part of the state; the URL is replaced (scroll and the previous answer stay). */
  function update(patch: Partial<PantryState>): void {
    void router.replace({ query: pantryQueryOf({ ...state.value, ...patch }) })
  }
  return { state, update }
}
