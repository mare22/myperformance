/**
 * TanStack Query hooks for the training read API.
 *
 * Keying rule: a query keyed by a view or filter (the feed's filters and sort, a Statistics
 * window, a zone model) keeps showing the previous answer while the next one loads
 * (keepPreviousData), so a filter change never blanks the screen. A query keyed by an id or a
 * date (one activity, its streams, one distance's history, a calendar month) never does: showing
 * the previous activity under the next one's title would be a lie.
 *
 * Every parameter may be a ref or a getter; the query key is the normalised query object
 * (toQuery), so the same filter is always the same cache entry.
 */

import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import {
  toQuery,
  type ActivityListParams,
  type CalendarParams,
  type EfficiencyParams,
  type LoadParams,
  type RecordsParams,
  type StreamsParams,
  type VolumeParams,
  type ZonesParams,
} from './filters'
import type {
  ActivitiesPayload,
  ActivityPayload,
  CalendarPayload,
  EfficiencyPayload,
  EffortHistoryPayload,
  LoadPayload,
  RecordsPayload,
  StreamsPayload,
  TodayPayload,
  VolumePayload,
  ZonesPayload,
} from './types'

type Query = Record<string, string>

export const trainingKeys = {
  all: ['training'] as const,
  today: () => ['training', 'today'] as const,
  activities: (q: Query) => ['training', 'activities', 'list', q] as const,
  activitiesInfinite: (q: Query) => ['training', 'activities', 'feed', q] as const,
  calendar: (q: Query) => ['training', 'activities', 'calendar', q] as const,
  activity: (id: number) => ['training', 'activities', 'detail', id] as const,
  streams: (id: number, q: Query) => ['training', 'activities', 'streams', id, q] as const,
  volume: (q: Query) => ['training', 'stats', 'volume', q] as const,
  load: (q: Query) => ['training', 'stats', 'load', q] as const,
  zones: (q: Query) => ['training', 'stats', 'zones', q] as const,
  efficiency: (q: Query) => ['training', 'stats', 'efficiency', q] as const,
  records: (q: Query) => ['training', 'records', q] as const,
  efforts: (name: string) => ['training', 'records', 'efforts', name] as const,
}

async function get<T>(path: string, params: Query, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

// ------------------------------------------------------------------------------- fetchers

export const fetchToday = (signal?: AbortSignal) => get<TodayPayload>('/training/today', {}, signal)
const fetchActivities = (q: Query, signal?: AbortSignal) => get<ActivitiesPayload>('/training/activities', q, signal)
const fetchCalendar = (q: Query, signal?: AbortSignal) => get<CalendarPayload>('/training/activities/calendar', q, signal)
const fetchActivity = (id: number, signal?: AbortSignal) => get<ActivityPayload>(`/training/activities/${id}`, {}, signal)
const fetchStreams = (id: number, q: Query, signal?: AbortSignal) =>
  get<StreamsPayload>(`/training/activities/${id}/streams`, q, signal)
const fetchVolume = (q: Query, signal?: AbortSignal) => get<VolumePayload>('/training/stats/volume', q, signal)
const fetchLoad = (q: Query, signal?: AbortSignal) => get<LoadPayload>('/training/stats/load', q, signal)
const fetchZones = (q: Query, signal?: AbortSignal) => get<ZonesPayload>('/training/stats/zones', q, signal)
const fetchEfficiency = (q: Query, signal?: AbortSignal) => get<EfficiencyPayload>('/training/stats/efficiency', q, signal)
const fetchRecords = (q: Query, signal?: AbortSignal) => get<RecordsPayload>('/training/records', q, signal)
const fetchEffortHistory = (name: string, signal?: AbortSignal) =>
  get<EffortHistoryPayload>('/training/records/efforts', { name }, signal)

// ------------------------------------------------------------------------------- hooks

/** The Today screen. */
export function useTodayQuery() {
  return useQuery({
    queryKey: trainingKeys.today(),
    queryFn: ({ signal }) => fetchToday(signal),
  })
}

/** One page of the feed (filters, sort, offset/limit). Keeps the previous page while filtering. */
export function useActivitiesQuery(params: MaybeRefOrGetter<ActivityListParams>) {
  const key = computed(() => trainingKeys.activities(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchActivities(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/**
 * The feed as an endless list: pages of `limit` (offset ignored), the next offset from the
 * server's `has_more`. A filter change keeps the old pages until the new first page arrives.
 */
export function useActivitiesInfiniteQuery(params: MaybeRefOrGetter<Omit<ActivityListParams, 'offset'>>) {
  const key = computed(() => trainingKeys.activitiesInfinite(toQuery(toValue(params))))
  return useInfiniteQuery({
    queryKey: key,
    queryFn: ({ queryKey, pageParam, signal }) =>
      fetchActivities({ ...queryKey[3], offset: String(pageParam) }, signal),
    initialPageParam: 0,
    getNextPageParam: (last: ActivitiesPayload) => (last.has_more ? last.offset + last.count : undefined),
    placeholderData: keepPreviousData,
  })
}

/**
 * A month of the calendar. A filter change keeps the grid on screen; moving to another month
 * does not (that is a date, and the previous month's cells under the next one's title would lie).
 */
export function useActivityCalendarQuery(params: MaybeRefOrGetter<CalendarParams>) {
  const key = computed(() => trainingKeys.calendar(toQuery(toValue(params))))
  return useQuery<CalendarPayload, Error, CalendarPayload, ReturnType<typeof trainingKeys.calendar>>({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchCalendar(queryKey[3], signal),
    placeholderData: (previous: CalendarPayload | undefined) =>
      previous && previous.month === (toValue(params).month ?? previous.month) ? previous : undefined,
  })
}

/** One activity's screen. Keyed by id: never shows the previous activity while loading. */
export function useActivityQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  const key = computed(() => trainingKeys.activity(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchActivity(queryKey[3], signal),
    enabled: () => (toValue(id) ?? 0) > 0,
    staleTime: 5 * 60_000,
  })
}

/**
 * The chart series of one activity (binned streams with the HR zone per bin). Ask only when the
 * activity payload says `streams.available`.
 */
export function useActivityStreamsQuery(
  id: MaybeRefOrGetter<number | null | undefined>,
  params: MaybeRefOrGetter<StreamsParams> = {},
  enabled: MaybeRefOrGetter<boolean> = true,
) {
  const key = computed(() => trainingKeys.streams(toValue(id) ?? 0, toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchStreams(queryKey[3], queryKey[4], signal),
    enabled: () => (toValue(id) ?? 0) > 0 && toValue(enabled),
    staleTime: 10 * 60_000,
  })
}

/** Statistics -> volume (totals, comparison, buckets, by sport, this week, cumulative). */
export function useVolumeQuery(params: MaybeRefOrGetter<VolumeParams>) {
  const key = computed(() => trainingKeys.volume(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchVolume(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/** Statistics -> load lanes, recovery, spikes, fitness change, target race. */
export function useLoadQuery(params: MaybeRefOrGetter<LoadParams> = {}) {
  const key = computed(() => trainingKeys.load(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchLoad(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/** Statistics -> time in zone, in total and per week or month. */
export function useZonesQuery(params: MaybeRefOrGetter<ZonesParams> = {}) {
  const key = computed(() => trainingKeys.zones(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchZones(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/** Statistics -> efficiency by month (EF, decoupling, pace at a fixed HR band). */
export function useEfficiencyQuery(params: MaybeRefOrGetter<EfficiencyParams> = {}) {
  const key = computed(() => trainingKeys.efficiency(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchEfficiency(queryKey[3], signal),
    placeholderData: keepPreviousData,
  })
}

/** Records: bests, progression, races with predictions. */
export function useRecordsQuery(params: MaybeRefOrGetter<RecordsParams> = {}) {
  const key = computed(() => trainingKeys.records(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchRecords(queryKey[2], signal),
    placeholderData: keepPreviousData,
  })
}

/** Every effort of one distance over time. Keyed by the distance's name: no previous data. */
export function useEffortHistoryQuery(name: MaybeRefOrGetter<string | null | undefined>) {
  const key = computed(() => trainingKeys.efforts(toValue(name) ?? ''))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchEffortHistory(queryKey[3], signal),
    enabled: () => (toValue(name) ?? '') !== '',
  })
}
