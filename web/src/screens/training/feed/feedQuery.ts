import { computed } from 'vue'
import { useRoute, useRouter, type LocationQuery, type LocationQueryRaw } from 'vue-router'
import { toQuery, type TrainingFilters } from '../../../api/training/filters'
import type { ActivitySort, ExtentKey } from '../../../api/training/types'

/**
 * The feed's state lives in the URL query, in the API's own spelling (min_km, has_rpe, sport...),
 * so a filtered feed is a link, the back button undoes a change and a reload keeps it. The feed
 * opens on the last four weeks (theme tpl-training: the period's numbers then have a period before
 * them to compare with); that one default is the feed's own and is always sent to the server as
 * `range=4w`, and the whole history is `range=all` in the URL. Every other absent key is the
 * server's default (every sport, newest first). Values are raw numbers in the units the key names,
 * never formatted text.
 */

export type FeedView = 'list' | 'calendar'

export interface FeedState {
  filters: TrainingFilters
  sort: ActivitySort
  dir: 'asc' | 'desc'
  view: FeedView
  /** the calendar's month, 'YYYY-MM'; null = this month */
  month: string | null
}

/** Range dimensions in the order the filter sheet lists them: [extent key, min key, max key]. */
export const RANGE_KEYS: Array<[ExtentKey, keyof TrainingFilters, keyof TrainingFilters]> = [
  ['km', 'min_km', 'max_km'],
  ['min', 'min_min', 'max_min'],
  ['up', 'min_up', 'max_up'],
  ['hr', 'min_hr', 'max_hr'],
  ['load', 'min_load', 'max_load'],
  ['if', 'min_if', 'max_if'],
  ['dcpl', 'min_dcpl', 'max_dcpl'],
]

const NUMBER_KEYS = ['workout_type', ...RANGE_KEYS.flatMap(([, lo, hi]) => [lo, hi])] as const
const BOOL_KEYS = ['has_gps', 'has_rpe', 'include_commute'] as const
const TEXT_KEYS = ['range', 'start', 'end', 'sport', 'q'] as const
export const SORTS: ActivitySort[] = ['date', 'distance', 'time', 'pace', 'climb', 'hr', 'load', 'if', 'decoupling', 'span']

/** Window presets the feed offers (the server reads any `Nd/Nw/Nm/Ny`, `ytd`, `all`). */
export const WINDOWS = ['all', '7d', '4w', '3m', '6m', '1y', 'ytd'] as const
export type FeedWindow = (typeof WINDOWS)[number]
/** The window the feed opens on (and returns to when its chip is removed). */
export const DEFAULT_WINDOW: FeedWindow = '4w'

function one(query: LocationQuery, key: string): string | undefined {
  const raw = query[key]
  const value = Array.isArray(raw) ? raw[0] : raw
  return value === null || value === undefined || value === '' ? undefined : String(value)
}

function readFeedQuery(query: LocationQuery): FeedState {
  const filters: TrainingFilters = {}
  const bag = filters as Record<string, unknown>
  for (const key of TEXT_KEYS) {
    const v = one(query, key)
    if (v !== undefined) bag[key] = v
  }
  if (filters.range === undefined && filters.start === undefined && filters.end === undefined) filters.range = DEFAULT_WINDOW
  for (const key of NUMBER_KEYS) {
    const v = one(query, key)
    // a value the URL cannot give as a number is passed on as written: the server drops it and
    // names it in `filters.unreadable`, which the screen shows
    if (v !== undefined) bag[key] = Number.isFinite(Number(v)) ? Number(v) : v
  }
  for (const key of BOOL_KEYS) {
    const v = one(query, key)
    if (v === '1' || v === 'true') bag[key] = true
    else if (v === '0' || v === 'false') bag[key] = false
  }
  const sort = one(query, 'sort') as ActivitySort | undefined
  const dir = one(query, 'dir')
  const month = one(query, 'month')
  return {
    filters,
    sort: sort && SORTS.includes(sort) ? sort : 'date',
    dir: dir === 'asc' ? 'asc' : 'desc',
    view: one(query, 'view') === 'calendar' ? 'calendar' : 'list',
    month: month && /^\d{4}-\d{2}$/.test(month) ? month : null,
  }
}

/** The state as a query (defaults left out, keys sorted: one URL per state). */
function feedQueryOf(state: FeedState): LocationQueryRaw {
  const q: Record<string, string> = { ...toQuery(state.filters) }
  if (q.range === DEFAULT_WINDOW && q.start === undefined && q.end === undefined) delete q.range
  if (state.sort !== 'date') q.sort = state.sort
  if (state.dir !== 'desc') q.dir = state.dir
  if (state.view !== 'list') q.view = state.view
  if (state.month) q.month = state.month
  return q
}

/** How many narrowings beyond sport and window are on (the Filters button's count). */
export function activeCount(filters: TrainingFilters): number {
  const bag = filters as Record<string, unknown>
  let n = 0
  for (const key of [...NUMBER_KEYS, ...BOOL_KEYS, 'q'] as string[]) if (bag[key] !== undefined) n++
  return n
}

export function useFeedQuery() {
  const route = useRoute()
  const router = useRouter()
  const state = computed(() => readFeedQuery(route.query))

  /** Change part of the state; the URL is replaced (scroll and the previous answer stay). */
  function update(patch: Partial<FeedState>): void {
    const next = { ...state.value, ...patch }
    void router.replace({ query: feedQueryOf(next) })
  }
  function setFilters(filters: TrainingFilters): void {
    update({ filters })
  }
  function patchFilters(patch: Partial<Record<keyof TrainingFilters, unknown>>): void {
    const next = { ...state.value.filters } as Record<string, unknown>
    for (const [key, value] of Object.entries(patch)) {
      if (value === undefined || value === null || value === '') delete next[key]
      else next[key] = value
    }
    setFilters(next as TrainingFilters)
  }

  return { state, update, patchFilters }
}
