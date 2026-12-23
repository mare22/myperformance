/**
 * TanStack Query hooks for the plan API.
 *
 * Keying rule (as in api/training): the plan is keyed by the week asked for (a view: Plan keeps
 * the previous week on screen while the next loads, so stepping weeks never flashes empty); the
 * season by its plan and end; the races are one list. Every key starts with 'plan'; writes
 * (mutations.ts) refetch by prefix, and a session write puts the answered week in the cache.
 */

import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import type { PlanPayload, PlanQueryParams, RacesPayload, SeasonPayload, SeasonQueryParams, WorkoutTrace } from './types'

type Query = Record<string, string>

/** Drop empty values, numbers via String(), keys sorted (one view, one cache entry). */
export function toQuery(params: object): Query {
  const out: Query = {}
  for (const key of Object.keys(params).sort()) {
    const value = (params as Record<string, unknown>)[key]
    if (value === undefined || value === null || value === '') continue
    out[key] = typeof value === 'boolean' ? (value ? '1' : '0') : String(value)
  }
  return out
}

export const planKeys = {
  all: ['plan'] as const,
  plan: (q: Query) => ['plan', 'plan', q] as const,
  season: (q: Query) => ['plan', 'season', q] as const,
  races: ['plan', 'races'] as const,
  trace: (session: number, activity: number) => ['plan', 'trace', session, activity] as const,
}

async function get<T>(path: string, params: Query = {}, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

function fetchPlan(params: Query, signal?: AbortSignal): Promise<PlanPayload> {
  return get<PlanPayload>('/plan', params, signal)
}

function fetchSeason(params: Query, signal?: AbortSignal): Promise<SeasonPayload> {
  return get<SeasonPayload>('/plan/season', params, signal)
}

/** Plan: the plan in force (or `plan`), the week asked for (`week` index or 'next', or `date`). */
export function usePlanQuery(params: MaybeRefOrGetter<PlanQueryParams> = {}) {
  const key = computed(() => planKeys.plan(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchPlan(queryKey[2], signal),
    placeholderData: keepPreviousData,
  })
}

/** Sezona: the season week by week (`until` extends it past the goal race). */
export function useSeasonQuery(params: MaybeRefOrGetter<SeasonQueryParams> = {}) {
  const key = computed(() => planKeys.season(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchSeason(queryKey[2], signal),
    placeholderData: keepPreviousData,
  })
}

/** Every race on file with all its fields: what Sezona lists and the race sheet edits. */
export function useRacesQuery() {
  return useQuery({
    queryKey: planKeys.races,
    queryFn: ({ signal }) => get<RacesPayload>('/plan/races', {}, signal),
  })
}

/**
 * A done session's HR against its target (one of its activities): fetched only when the card
 * draws it; an activity's stream does not change, so it stays fresh for the session.
 */
export function useWorkoutTraceQuery(session: MaybeRefOrGetter<number | null>, activity: MaybeRefOrGetter<number | null>) {
  const key = computed(() => planKeys.trace(toValue(session) ?? 0, toValue(activity) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => get<WorkoutTrace>(`/plan/sessions/${queryKey[2]}/trace`, { activity: String(queryKey[3]) }, signal),
    enabled: computed(() => !!toValue(session) && !!toValue(activity)),
    staleTime: Infinity,
  })
}
