import type { LocationQuery, LocationQueryRaw, RouteLocationNormalized, RouteLocationRaw, RouteRecordRaw } from 'vue-router'
import type { MealSlot } from '../api/nutrition/types'
import { newEntryLink, statsLink, type EntryKind, type MealPlanView, type StatsTab } from './links.ts'

/**
 * The Serbian addresses, each redirected to the English one. Bookmarks, home-screen icons, open
 * tabs, sign-in links and the coach's stored answers hold them, and nothing can rewrite those, so
 * they are never removed. An address missing here fails nothing: the catch-all shows Today
 * instead. scripts/test-addresses.mjs opens every one of them.
 *
 * A redirect that gives only a name keeps the params, the query and the hash. This is the one file
 * of the app that knows the Serbian words.
 */

// Maps, not objects: the keys are looked up with whatever an address holds ("constructor" too)
const TABS = new Map<string, StatsTab>([
  ['trcanje', 'running'],
  ['opterecenje', 'load'],
  ['zone', 'zones'],
  ['efikasnost', 'efficiency'],
  ['snaga', 'strength'],
  ['ishrana', 'nutrition'],
])
const KINDS = new Map<string, EntryKind>([
  ['povreda', 'injury'],
  ['bolest', 'illness'],
  ['beleska', 'note'],
])
const VIEWS = new Map<string, MealPlanView>([
  ['dan', 'day'],
  ['nedelja', 'week'],
  ['kuvanje', 'cooking'],
])
const MEALS = new Map<string, MealSlot>([
  ['dorucak', 'breakfast'],
  ['rucak', 'lunch'],
  ['uzina', 'snack'],
  ['vecera', 'dinner'],
])

/** A word of an old path. Its record matches a capital letter too ("/Telo", as a phone types it), and the lists are in small ones. */
const word = (param: unknown) => String(param).toLowerCase()

/** A query with some keys under a new name or with new words in them; everything else as it is, in its order. */
function renamed(query: LocationQuery, changes: Record<string, { key?: string; words?: Map<string, string> }>): LocationQueryRaw {
  return Object.fromEntries(
    Object.entries(query).map(([key, value]) => {
      const { key: name = key, words } = changes[key] ?? {}
      const said = (v: string | null) => (v === null ? v : (words?.get(v) ?? v))
      return [name, Array.isArray(value) ? value.map(said) : said(value)]
    }),
  )
}

export const oldAddresses: RouteRecordRaw[] = [
  { path: '/trening', redirect: { name: 'feed' } },
  { path: '/trening/:id(\\d+)', redirect: { name: 'activity' } },
  // the address without a tab, and one that names no tab it has, open the first
  { path: '/statistika/:tab(.*)?', redirect: (to) => statsLink(TABS.get(word(to.params.tab)) ?? 'running') },
  { path: '/snaga/vezba/:id(\\d+)', redirect: { name: 'strength-exercise' } },
  { path: '/rekordi', redirect: { name: 'records' } },
  { path: '/ishrana', redirect: { name: 'nutrition' } },
  { path: '/ishrana/:date(\\d{4}-\\d{2}-\\d{2})', redirect: { name: 'nutrition-day' } },
  { path: '/ishrana/plan', redirect: (to) => ({ name: 'nutrition-plan', query: renamed(to.query, { view: { words: VIEWS }, meal: { words: MEALS } }) }) },
  { path: '/ishrana/kupovina', redirect: { name: 'nutrition-shopping' } },
  { path: '/ishrana/namirnice', redirect: { name: 'nutrition-foods' } },
  { path: '/ishrana/namirnice/nova', redirect: { name: 'nutrition-food-new' } },
  { path: '/ishrana/namirnice/:id(\\d+)', redirect: { name: 'nutrition-food' } },
  { path: '/ishrana/recepti', redirect: { name: 'nutrition-recipes' } },
  { path: '/ishrana/recepti/novi', redirect: { name: 'nutrition-recipe-new' } },
  { path: '/ishrana/recepti/:id(\\d+)', redirect: { name: 'nutrition-recipe' } },
  { path: '/trener', redirect: { name: 'coach' } },
  { path: '/trener/:id(\\d{1,18})', redirect: { name: 'coach-thread' } },
  { path: '/plan/sezona', redirect: { name: 'plan-season' } },
  // its ?dan= is left to oldQuery
  { path: '/plan/nedelja/:n(\\d{1,3})', redirect: { name: 'plan-week' } },
  { path: '/telo', redirect: (to) => ({ name: 'body', query: renamed(to.query, { prikaz: { key: 'filter' } }) }) },
  { path: '/telo/:id(\\d+)', redirect: { name: 'body-entry' } },
  { path: '/telo/proslo', redirect: { name: 'body-closed' } },
  { path: '/telo/novo', redirect: { name: 'body-new' } },
  { path: `/telo/novo/:kind(${[...KINDS.keys()].join('|')})`, redirect: (to) => newEntryLink(KINDS.get(word(to.params.kind)) ?? 'note') },
  { path: '/telo/:id(\\d+)/zapis', redirect: { name: 'body-log' } },
  { path: '/telo/:id(\\d+)/izmena', redirect: { name: 'body-entry-edit' } },
  { path: '/telo/jutro', redirect: { name: 'body-morning' } },
]

/**
 * The plan's day, `?dan=` for `?day=`. /plan keeps its path, so no redirect record can tell the old
 * address from the new one: the router asks this before every navigation (routes.ts).
 */
export function oldQuery(to: RouteLocationNormalized): RouteLocationRaw | true {
  if ((to.name !== 'plan' && to.name !== 'plan-week') || !('dan' in to.query)) return true
  const location = { path: to.path, query: renamed(to.query, { dan: { key: 'day' } }), hash: to.hash }
  // Back or Forward stands on the old address already: a new entry after it would lead Back here for ever.
  // Followed as a link it is not in the history yet, and replacing would drop the page it was followed from.
  const standing = typeof window !== 'undefined' && (window.history.state as { current?: unknown } | null)?.current === to.fullPath
  return standing ? { ...location, replace: true } : location
}
