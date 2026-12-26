/**
 * The AI API's writes. They go straight to the server, not through the offline
 * outbox: each starts (or stops) a run that needs the network anyway, and a refusal is shown at
 * once - 409 `ai_not_configured` / `run_in_progress` / `not_processable` / `stale`, 402
 * `budget_exceeded`, 429 `rate_limited` / `queue_full` (toApiError() reads `code` and
 * Retry-After). A chat message carries a client_id, so a retry after a lost answer is the same
 * message and the same run.
 */

import { useMutation, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { toApiError } from '../errors'
import { http } from '../http'
import { writeAnswer } from '../writeAnswer'
import { newClientId } from '../../lib/outbox'
import { aiKeys } from './queries'
import type {
  AcceptResult,
  AiRun,
  AiSettingsPatch,
  AiSettingsPayload,
  ChatThread,
  NewThreadBody,
  ProcessingAllBody,
  ProcessingAllResult,
  ProcessingResult,
  Proposal,
  SendBody,
  SendResult,
} from './types'

/** What a processing run may change when it ends: the diary, the gym log, the run lists. */
export function invalidateAfterProcessing(qc: QueryClient): void {
  void qc.invalidateQueries({ queryKey: aiKeys.processing() })
  void qc.invalidateQueries({ queryKey: ['nutrition'] })
  void qc.invalidateQueries({ queryKey: ['strength'] })
  void qc.invalidateQueries({ queryKey: aiKeys.settings() })
}

// ------------------------------------------------------------------------------- settings

export function useUpdateAiSettingsMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (patch: AiSettingsPatch) => (await http.put<AiSettingsPayload>('/ai/settings', patch)).data,
    onSuccess: (data) => writeAnswer(qc, aiKeys.settings(), data),
  })
}

/** Paste a credential (write-only: the answer shows its last four characters at most). */
export function useSetAiSecretMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (secret: string) => (await http.put<AiSettingsPayload>('/ai/settings/secret', { secret })).data,
    onSuccess: (data) => writeAnswer(qc, aiKeys.settings(), data),
  })
}

export function useForgetAiSecretMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => (await http.delete<AiSettingsPayload>('/ai/settings/secret')).data,
    onSuccess: (data) => writeAnswer(qc, aiKeys.settings(), data),
  })
}

/** A tiny real run on the credential; follow the returned run (useRunStream / useRunQuery). */
export function useTestAiMutation() {
  return useMutation({
    mutationFn: async () => (await http.post<{ run: AiRun }>('/ai/settings/test')).data.run,
  })
}

// ------------------------------------------------------------------------------- chat

/** A new conversation, empty or with its first message (then the answer has a run to follow). */
export function useCreateThreadMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: NewThreadBody) => {
      const payload = body.message ? { ...body, client_id: body.client_id ?? newClientId() } : body
      return (await http.post<SendResult | { thread: ChatThread }>('/ai/threads', payload)).data
    },
    onSuccess: () => void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() }),
  })
}

export function useUpdateThreadMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, ...patch }: { id: number; title?: string | null; archived?: boolean }) =>
      (await http.patch<{ thread: ChatThread }>(`/ai/threads/${id}`, patch)).data.thread,
    onSuccess: (thread) => {
      void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() })
      void qc.invalidateQueries({ queryKey: aiKeys.thread(thread.id) })
    },
  })
}

/** Send a message: the athlete's message and the coach's (empty, streaming) come back with the run. */
export function useSendMessageMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ threadId, ...body }: SendBody & { threadId: number }) =>
      (await http.post<SendResult>(`/ai/threads/${threadId}/messages`, { ...body, client_id: body.client_id ?? newClientId() })).data,
    onSuccess: (data) => {
      void qc.invalidateQueries({ queryKey: aiKeys.thread(data.thread.id) })
      void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() })
    },
  })
}

/**
 * "Ponovi": the thread's last answer asked again - the old answer is replaced by a new run on
 * the same message (409 `run_in_progress`, `nothing_to_regenerate`, `proposal_accepted`,
 * `thread_archived`; 402 / 429 as every run).
 */
export function useRegenerateMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (threadId: number) => (await http.post<SendResult>(`/ai/threads/${threadId}/regenerate`)).data,
    onSuccess: (data) => {
      void qc.invalidateQueries({ queryKey: aiKeys.thread(data.thread.id) })
      void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() })
      void qc.invalidateQueries({ queryKey: aiKeys.proposalsAll() })
    },
  })
}

// ------------------------------------------------------------------------------- runs

/** Stop a run: a queued one ends at once, a running one when the worker has stopped it. */
export function useCancelRunMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (id: number) => (await http.delete<{ run: AiRun }>(`/ai/runs/${id}`)).data.run,
    onSuccess: (run) => qc.setQueryData(aiKeys.run(run.id), run),
  })
}

// ------------------------------------------------------------------------------- processing

/** Process one meal (with `answer`: run it again with the athlete's answer to its question). */
export function useProcessMealMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, answer }: { id: number | string; answer?: string }) =>
      (await http.post<ProcessingResult>(`/ai/processing/meals/${id}`, answer ? { answer } : {})).data,
    onSuccess: () => void qc.invalidateQueries({ queryKey: aiKeys.processing() }),
  })
}

export function useProcessStrengthMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, answer }: { id: number | string; answer?: string }) =>
      (await http.post<ProcessingResult>(`/ai/processing/strength/${id}`, answer ? { answer } : {})).data,
    onSuccess: () => void qc.invalidateQueries({ queryKey: aiKeys.processing() }),
  })
}

/** "Process all": every waiting sentence of a day (or of all days), one run each, in a queue. */
export function useProcessAllMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: ProcessingAllBody = {}) => (await http.post<ProcessingAllResult>('/ai/processing/all', body)).data,
    onSuccess: () => void qc.invalidateQueries({ queryKey: aiKeys.processing() }),
  })
}

// ------------------------------------------------------------------------------- proposals

function afterDecision(qc: QueryClient, proposal: Proposal): void {
  void qc.invalidateQueries({ queryKey: aiKeys.proposalsAll() })
  if (proposal.thread_id) void qc.invalidateQueries({ queryKey: aiKeys.thread(proposal.thread_id) })
  void qc.invalidateQueries({ queryKey: aiKeys.threadsAll() })
}

/** Refused as it stands (409): decided or changed in another tab, so the cards show what it is now. */
function afterRefusal(qc: QueryClient, error: unknown): void {
  if (toApiError(error).status === 409) void qc.invalidateQueries({ queryKey: aiKeys.proposalsAll() })
}

/** Prihvati: applies the change (409 `stale` / `day_is_over` when the plan moved since). */
export function useAcceptProposalMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (id: number) => (await http.post<AcceptResult>(`/ai/proposals/${id}/accept`)).data,
    onSuccess: (data) => {
      afterDecision(qc, data.proposal)
      // the plan screens read what changed
      void qc.invalidateQueries({ queryKey: data.proposal.kind === 'meal_plan' ? ['nutrition'] : ['training'] })
    },
    onError: (e) => afterRefusal(qc, e),
  })
}

/** Odbij, with an optional note. */
export function useRejectProposalMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, note }: { id: number; note?: string }) =>
      (await http.post<{ proposal: Proposal }>(`/ai/proposals/${id}/reject`, note ? { note } : {})).data.proposal,
    onSuccess: (proposal) => afterDecision(qc, proposal),
    onError: (e) => afterRefusal(qc, e),
  })
}
