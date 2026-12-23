/**
 * The one training write: the athlete's
 * name, distance and climb of a treadmill session. Straight to the server (not the offline
 * outbox): the session is derived again there, and the screen waits for the new figures.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import { http } from '../http'
import { trainingKeys } from './queries'
import type { ActivityEditBody, ActivityEditResult } from './types'

export function useEditActivityMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async ({ id, body }: { id: number; body: ActivityEditBody }) =>
      (await http.patch<ActivityEditResult>(`/training/activities/${id}`, body)).data,
    onSuccess: () => {
      // every training view reads the corrected figures (feed, stats, records), and the plan its link
      void qc.invalidateQueries({ queryKey: trainingKeys.all })
      void qc.invalidateQueries({ queryKey: ['plan'] })
    },
  })
}
