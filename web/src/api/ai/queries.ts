/**
 * TanStack Query hooks for the AI API's reads. Keys: ['ai', ...] (`aiKeys`).
 * A run that is still going is polled only as a fallback (followRun streams it); the chat screen
 * follows a run with useRunStream and refetches the thread when it ends.
 */

import { useQuery } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { http } from '../http'
import type {
  AiRun,
  AiSettingsPayload,
  ProcessingRunsPayload,
  Proposal,
  ProposalsPayload,
  ProposalStatus,
  ThreadPayload,
  ThreadsPayload,
} from './types'

export const aiKeys = {
  settings: () => ['ai', 'settings'] as const,
  threadsAll: () => ['ai', 'threads'] as const,
  threads: (archived: boolean) => ['ai', 'threads', 'list', archived] as const,
  thread: (id: number) => ['ai', 'threads', 'detail', id] as const,
  run: (id: number) => ['ai', 'runs', id] as const,
  processing: () => ['ai', 'processing'] as const,
  proposalsAll: () => ['ai', 'proposals'] as const,
  proposals: (status: ProposalStatus | 'all', threadId: number | null) => ['ai', 'proposals', 'list', status, threadId] as const,
  proposal: (id: number) => ['ai', 'proposals', 'detail', id] as const,
}

async function get<T>(path: string, params: Record<string, string> = {}, signal?: AbortSignal): Promise<T> {
  const { data } = await http.get<T>(path, { params, signal })
  return data
}

// ------------------------------------------------------------------------------- fetchers

const fetchAiSettings = (signal?: AbortSignal) => get<AiSettingsPayload>('/ai/settings', {}, signal)
const fetchThreads = (archived: boolean, signal?: AbortSignal) =>
  get<ThreadsPayload>('/ai/threads', archived ? { archived: '1' } : {}, signal)
export const fetchThread = (id: number, before?: number, signal?: AbortSignal) =>
  get<ThreadPayload>(`/ai/threads/${id}`, before ? { before: String(before) } : {}, signal)
const fetchRun = async (id: number, signal?: AbortSignal) => (await get<{ run: AiRun }>(`/ai/runs/${id}`, {}, signal)).run
const fetchProcessingRuns = (signal?: AbortSignal) => get<ProcessingRunsPayload>('/ai/processing', {}, signal)
export const fetchProposals = (status: ProposalStatus | 'all', threadId: number | null, signal?: AbortSignal) =>
  get<ProposalsPayload>('/ai/proposals', { status, ...(threadId ? { thread_id: String(threadId) } : {}) }, signal)
export const fetchProposal = async (id: number, signal?: AbortSignal) =>
  (await get<{ proposal: Proposal }>(`/ai/proposals/${id}`, {}, signal)).proposal

// ------------------------------------------------------------------------------- hooks

/** Podešavanja -> AI: provider, model, effort, budget, the secret's hint and this month's usage. */
export function useAiSettingsQuery() {
  return useQuery({ queryKey: aiKeys.settings(), queryFn: ({ signal }) => fetchAiSettings(signal) })
}

/** The coach chat's conversations, newest first. */
export function useThreadsQuery(archived: MaybeRefOrGetter<boolean> = false) {
  const key = computed(() => aiKeys.threads(toValue(archived)))
  return useQuery({ queryKey: key, queryFn: ({ queryKey, signal }) => fetchThreads(queryKey[3], signal) })
}

/** One conversation: its newest page of messages (older pages: fetchThread(id, before)). */
export function useThreadQuery(id: MaybeRefOrGetter<number | null | undefined>) {
  const key = computed(() => aiKeys.thread(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchThread(queryKey[3], undefined, signal),
    enabled: () => !!toValue(id),
  })
}

/**
 * One run's state. While it is active it is refetched every few seconds - a fallback for a
 * screen that does not follow the stream (a processing badge); a chat follows useRunStream instead.
 */
export function useRunQuery(id: MaybeRefOrGetter<number | null | undefined>, pollMs: MaybeRefOrGetter<number | false> = 3000) {
  const key = computed(() => aiKeys.run(toValue(id) ?? 0))
  return useQuery({
    queryKey: key,
    queryFn: ({ queryKey, signal }) => fetchRun(queryKey[2], signal),
    enabled: () => !!toValue(id),
    refetchInterval: (query) => (query.state.data?.active ? toValue(pollMs) : false),
  })
}

/** Processing runs waiting or running, and those that ended in the last day; polled while any is active. */
export function useProcessingRunsQuery(pollMs = 3000) {
  return useQuery({
    queryKey: aiKeys.processing(),
    queryFn: ({ signal }) => fetchProcessingRuns(signal),
    refetchInterval: (query) => (query.state.data?.runs.some((r) => r.active) ? pollMs : false),
  })
}

/** Plan changes the coach proposed (default: those waiting for Prihvati / Odbij). */
export function useProposalsQuery(params: MaybeRefOrGetter<{ status?: ProposalStatus | 'all'; threadId?: number | null }> = {}) {
  const key = computed(() => aiKeys.proposals(toValue(params).status ?? 'pending', toValue(params).threadId ?? null))
  return useQuery({ queryKey: key, queryFn: ({ queryKey, signal }) => fetchProposals(queryKey[3], queryKey[4], signal) })
}
