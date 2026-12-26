/**
 * TanStack Query hooks for the strength read API. Keys: ['strength', ...]
 * (`strengthKeys`). A query keyed by an id never keeps the previous answer while the next loads
 * (one activity's sets under another's title would be a lie). Parameters may be refs or getters.
 */

import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { nextOffset } from '../../lib/strengthPage'
import { http } from '../http'
import type { ActivityStrengthPayload, ExercisePickerPayload, ExerciseProgressPayload, StrengthOverviewPayload } from './types'

type Query = Record<string, string>

/** Drop empties, stringify the rest, sort the keys: the same view is always the same cache entry. */
function toQuery(params: Record<string, string | number | boolean | null | undefined>): Query {
  const out: Query = {}
  for (const key of Object.keys(params).sort()) {
    const v = params[key]
    if (v === null || v === undefined || v === '') continue
    out[key] = typeof v === 'boolean' ? (v ? '1' : '0') : String(v)
  }
  return out
}

/** A row in a path: its server id or its client id (a session made offline has only the latter). */
export type RowRef = number | string

export const strengthKeys = {
  /** every exercise screen */
  exercises: () => ['strength', 'exercises'] as const,
  activity: (id: number) => ['strength', 'activity', id] as const,
  activities: () => ['strength', 'activity'] as const,
  overview: () => ['strength', 'overview'] as const,
  /** under `exercises()`, so a strength write refetches the open exercise screen too */
  progress: (id: RowRef) => ['strength', 'exercises', 'progress', String(id)] as const,
  /** the picker's rows for a search; also under `exercises()`: what was just trained moves to the top */
  picker: (q: string) => ['strength', 'exercises', 'picker', q] as const,
}

async function get<T>(path: string, params: Query, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

// ------------------------------------------------------------------------------- fetchers

const fetchActivityStrength = (id: number, signal?: AbortSignal) => get<ActivityStrengthPayload>(`/strength/activities/${id}`, {}, signal)
const fetchOverview = (signal?: AbortSignal) => get<StrengthOverviewPayload>('/strength/overview', {}, signal)
const fetchProgress = (id: RowRef, q: Query, signal?: AbortSignal) => get<ExerciseProgressPayload>(`/strength/exercises/${id}/progress`, q, signal)

// ------------------------------------------------------------------------------- hooks

/** The strength block of an activity (/training/:id: the sentence to type, the one that waits, or its sets). */
export function useActivityStrengthQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  const key = computed(() => strengthKeys.activity(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchActivityStrength(queryKey[2], signal),
    enabled: () => (toValue(id) ?? 0) > 0,
  })
}

/** How many rows the picker asks for: the trained ones, or what a search finds. */
const PICKER_ROWS = 50

/**
 * The exercise picker: without a search the trained exercises, most recent first; with one what it
 * finds in the athlete's book and in the catalogue. The rows of the previous search stay while the
 * next ones load.
 */
export function useExercisePickerQuery(q: MaybeRefOrGetter<string>, enabled: MaybeRefOrGetter<boolean> = true) {
  const key = computed(() => strengthKeys.picker(toValue(q).trim()))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => get<ExercisePickerPayload>('/strength/exercises', toQuery({ q: queryKey[3], limit: PICKER_ROWS }), signal),
    enabled: () => toValue(enabled),
    placeholderData: keepPreviousData,
  })
}

/** The Strength page: muscles, the last session, new records and every exercise with a set. */
export function useStrengthOverviewQuery(enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: strengthKeys.overview(),
    queryFn: ({ signal }) => fetchOverview(signal),
    enabled: () => toValue(enabled),
  })
}

/**
 * One exercise's screen, by its book entry's id (`user_exercise_id`), in pages. The first page is
 * the screen: the last session, the records, the line and the first earlier sessions. Each next
 * page only adds older sessions and starts after the ones already loaded. The pages are one
 * answer: a strength write, or a return to the screen, asks for all of them again in order, so an
 * older page never comes from a history the first page no longer shows. A page that fails leaves
 * the loaded ones as they are and can be asked for again (`isFetchNextPageError`).
 * Keyed by the exercise: another one never shows under this one's name.
 */
export function useExerciseProgressQuery(id: MaybeRefOrGetter<RowRef | null | undefined>) {
  const key = computed(() => strengthKeys.progress(toValue(id) ?? 0))
  return useInfiniteQuery({
    queryKey: key,
    queryFn: ({ queryKey, pageParam, signal }) => fetchProgress(queryKey[3], toQuery({ offset: pageParam || null }), signal),
    initialPageParam: 0,
    getNextPageParam: (_last: ExerciseProgressPayload, pages: ExerciseProgressPayload[]) => nextOffset(pages),
    enabled: () => !!toValue(id),
  })
}
