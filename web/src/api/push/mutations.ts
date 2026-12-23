/**
 * The Web Push writes. Straight to the server, not through the offline outbox:
 * subscribing and the test notification need the network anyway. Refusals: 409
 * `not_configured`, 422 `endpoint_not_allowed` / `invalid_subscription` / `too_many_devices`,
 * 409 `stale` (with `current`) on the morning settings, 429 throttled.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { http } from '../http'
import { disablePush, enablePush } from './client'
import { pushKeys } from './queries'
import type { MorningPatch, PushPayload, PushSendResult } from './types'

/** Turn notifications on in this browser (call from a tap: the permission prompt needs one). */
export function useEnablePushMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (config: Pick<PushPayload, 'public_key'>) => enablePush(config),
    onSuccess: ({ result }) => {
      if (result) qc.setQueryData(pushKeys.settings(), result)
    },
  })
}

/** Turn notifications off in this browser. */
export function useDisablePushMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: () => disablePush(),
    onSuccess: () => void qc.invalidateQueries({ queryKey: pushKeys.settings() }),
  })
}

/** Remove another device from the list (DELETE /push/subscriptions/{id}). */
export function useRemoveDeviceMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (id: number) => (await http.delete<PushPayload>(`/push/subscriptions/${id}`)).data,
    onSuccess: (data) => qc.setQueryData(pushKeys.settings(), data),
  })
}

/** PATCH /push/morning: only the fields that changed, with the updated_at GET sent. */
export function useMorningPushMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (patch: MorningPatch) => (await http.patch<PushPayload>('/push/morning', patch)).data,
    onSuccess: (data) => qc.setQueryData(pushKeys.settings(), data),
  })
}

/** POST /push/test: one notification to every device of this account, now. */
export function useTestPushMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => (await http.post<PushSendResult>('/push/test')).data,
    onSuccess: () => void qc.invalidateQueries({ queryKey: pushKeys.settings() }),
  })
}
