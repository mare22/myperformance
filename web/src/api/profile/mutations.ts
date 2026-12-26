/**
 * The profile writes. Straight to the server, not through the offline outbox: each is made
 * against a version of what was read ("About me": `version`; anchors and the goal: `updated_at`),
 * so a save that waited offline would only come back as a conflict.
 * Refusals: 409 `stale` (with `current`, the state as it is now), 422 with field codes.
 */

import { useMutation, useQueryClient } from '@tanstack/vue-query'
import axios from 'axios'
import { http } from '../http'
import { writeAnswer } from '../writeAnswer'
import { profileKeys } from './queries'
import type {
  AboutPayload,
  AnchorsPatch,
  HrZonePut,
  NutritionGoalPatch,
  NutritionGoalPayload,
  PaceZonePut,
  TrainingProfilePayload,
  ZoneWriteMode,
} from './types'

/** Replace the "About me" text (PUT /profile/about with the version that was read). */
export function usePutAboutMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: { text: string; version: number }) => (await http.put<AboutPayload>('/profile/about', body)).data,
    onSuccess: async (data) => {
      await writeAnswer(qc, profileKeys.about(), data)
      // the text lives on the profile's row: its `updated_at`, which an anchors save names, moved
      void qc.invalidateQueries({ queryKey: profileKeys.training() })
    },
  })
}

/** The text as it is now, from a 409 (the save named an older version). */
export function staleAbout(error: unknown): AboutPayload | null {
  if (!axios.isAxiosError(error) || error.response?.status !== 409) return null
  return ((error.response.data as { current?: AboutPayload } | undefined)?.current ?? null) as AboutPayload | null
}

/**
 * After the anchors or a zone set changed: the answer is the new profile, and whatever was
 * computed from the old one is read again (training figures and zones, the plan's workout zones,
 * the nutrition goal's estimate, the strength maxes' bodyweight ratio).
 */
async function profileWritten(qc: ReturnType<typeof useQueryClient>, data: TrainingProfilePayload): Promise<void> {
  await writeAnswer(qc, profileKeys.training(), data)
  void qc.invalidateQueries({ queryKey: profileKeys.nutritionGoal() })
  for (const root of ['training', 'plan', 'nutrition', 'strength']) void qc.invalidateQueries({ queryKey: [root] })
}

/** Write the anchors the patch names (PUT /profile/anchors with the `updated_at` that was read). */
export function usePutAnchorsMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: AnchorsPatch) => (await http.put<TrainingProfilePayload>('/profile/anchors', body)).data,
    onSuccess: (data) => profileWritten(qc, data),
  })
}

/** Write a whole zone set (PUT /profile/zones/{kind}). */
export function usePutZonesMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (v: { kind: 'hr'; mode: ZoneWriteMode; zones: HrZonePut[] } | { kind: 'pace'; mode: ZoneWriteMode; zones: PaceZonePut[] }) =>
      (await http.put<TrainingProfilePayload>(`/profile/zones/${v.kind}`, { mode: v.mode, zones: v.zones })).data,
    onSuccess: (data) => profileWritten(qc, data),
  })
}

/** Delete one zone set by its date (DELETE /profile/zones/{kind}/{valid_from}); the only set stays (409 `last_set`). */
export function useDeleteZonesMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (v: { kind: 'hr' | 'pace'; validFrom: string }) =>
      (await http.delete<TrainingProfilePayload>(`/profile/zones/${v.kind}/${v.validFrom}`)).data,
    onSuccess: (data) => profileWritten(qc, data),
  })
}

/** Write the nutrition goal's fields the patch names (PUT /profile/nutrition-goal). */
export function usePutNutritionGoalMutation() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (body: NutritionGoalPatch) => (await http.put<NutritionGoalPayload>('/profile/nutrition-goal', body)).data,
    onSuccess: async (data) => {
      await writeAnswer(qc, profileKeys.nutritionGoal(), data)
      // the diary, the meal plan and the nutrition statistics all carry the day's goal
      void qc.invalidateQueries({ queryKey: ['nutrition'] })
    },
  })
}

/** The state as it is now, from a 409 `stale` of an anchors or goal write. */
export function staleCurrent<T>(error: unknown): T | null {
  if (!axios.isAxiosError(error) || error.response?.status !== 409) return null
  const body = error.response.data as { code?: string; current?: T } | undefined
  return body?.code === 'stale' ? (body.current ?? null) : null
}
