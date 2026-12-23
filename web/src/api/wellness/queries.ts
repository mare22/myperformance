/**
 * TanStack Query hooks for the wellness API.
 *
 * Keying rule: a check-in is keyed by its date and a rating by its activity (never show another
 * day's answers while loading); the journal by its window and filters (a view: keep the previous
 * answer while the next loads); Telo by its window (the same: "Starije" widens it); an injury's or
 * illness's page by its id. Za upis is one key, refetched when the app comes back to the
 * front. Every key starts with 'wellness'; writes (mutations.ts) refetch by prefix.
 */

import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import { toQuery } from '../plans/queries'
import type { BodyPayload, CheckinDayPayload, InboxPayload, JournalClosedPayload, JournalEntryDetail, JournalPayload, JournalQueryParams, RpePayload } from './types'

type Query = Record<string, string>

export const wellnessKeys = {
  all: ['wellness'] as const,
  /** 'today' until the server says which date today is for the user */
  checkin: (date: string | null) => ['wellness', 'checkin', date ?? 'today'] as const,
  rpe: (activityId: number) => ['wellness', 'rpe', 'activity', activityId] as const,
  journal: (q: Query) => ['wellness', 'journal', q] as const,
  body: (q: Query) => ['wellness', 'body', q] as const,
  entry: (id: number) => ['wellness', 'journal', 'entry', id] as const,
  closed: () => ['wellness', 'journal', 'closed'] as const,
  inbox: () => ['wellness', 'inbox'] as const,
}

async function get<T>(path: string, params: Query = {}, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

export const fetchInbox = (signal?: AbortSignal) => get<InboxPayload>('/wellness/inbox', {}, signal)
/** Telo with its default window (the last 14 days): what is open, and the diary. */
export const fetchBody = (signal?: AbortSignal) => get<BodyPayload>('/wellness/body', {}, signal)

/** The morning check-in of a day (null = today), with the registry and the 30-day baselines. */
export function useCheckinQuery(date: MaybeRefOrGetter<string | null | undefined>) {
  const key = computed(() => wellnessKeys.checkin(toValue(date) ?? null))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => get<CheckinDayPayload>(queryKey[2] === 'today' ? '/wellness/checkin' : `/wellness/checkin/${queryKey[2]}`, {}, signal),
  })
}

/** One activity's debrief (Borg CR10, note, sRPE). */
export function useRpeQuery(activityId: MaybeRefOrGetter<number | null | undefined>) {
  return useQuery({
    queryKey: computed(() => wellnessKeys.rpe(toValue(activityId) ?? 0)),
    queryFn: ({ signal }) => get<RpePayload>(`/wellness/rpe/${toValue(activityId)}`, {}, signal),
    enabled: () => !!toValue(activityId),
  })
}

/** The journal: injuries, illnesses, notes, weights (filters: type, dates, open, words). */
export function useJournalQuery(params: MaybeRefOrGetter<JournalQueryParams> = {}) {
  const key = computed(() => wellnessKeys.journal(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => get<JournalPayload>('/wellness/journal', queryKey[2], signal),
    placeholderData: keepPreviousData,
  })
}

/** Telo: the open injuries and illnesses with their day bars, and the diary of a window, day by day (`from` reaches further back). */
export function useBodyQuery(params: MaybeRefOrGetter<{ from?: string | null; to?: string | null }> = {}, options: { enabled?: MaybeRefOrGetter<boolean> } = {}) {
  const key = computed(() => wellnessKeys.body(toQuery(toValue(params))))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => get<BodyPayload>('/wellness/body', queryKey[2], signal),
    placeholderData: keepPreviousData,
    enabled: () => toValue(options.enabled ?? true),
  })
}

/** One injury or illness: its thread, the daily ratings and what its forms offer. */
export function useJournalEntryQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  return useQuery({
    queryKey: computed(() => wellnessKeys.entry(toValue(id) ?? 0)),
    queryFn: ({ signal }) => get<JournalEntryDetail>(`/wellness/journal/${toValue(id)}`, {}, signal),
    enabled: () => !!toValue(id),
  })
}

/** Every closed injury and illness, the most recently closed first. */
export function useClosedJournalQuery() {
  return useQuery({
    queryKey: wellnessKeys.closed(),
    queryFn: ({ signal }) => get<JournalClosedPayload>('/wellness/journal/closed', {}, signal),
  })
}

/** Za upis: what is open, settled and in the backlog, with the rules as data. */
export function useInboxQuery(options: { enabled?: MaybeRefOrGetter<boolean> } = {}) {
  return useQuery({
    queryKey: wellnessKeys.inbox(),
    queryFn: ({ signal }) => fetchInbox(signal),
    enabled: () => toValue(options.enabled ?? true),
    refetchOnWindowFocus: true,
    staleTime: 30_000,
  })
}
