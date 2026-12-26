/** TanStack Query hooks for the profile API. Keys: ['profile', ...]. */

import { useQuery } from '@tanstack/vue-query'
import { http } from '../http'
import type { AboutPayload, NutritionGoalPayload, TrainingProfilePayload } from './types'

export const profileKeys = {
  about: () => ['profile', 'about'] as const,
  training: () => ['profile', 'training'] as const,
  nutritionGoal: () => ['profile', 'nutrition-goal'] as const,
}

/** Settings -> About me: the text and its version. */
export function useAboutQuery() {
  return useQuery({
    queryKey: profileKeys.about(),
    queryFn: async ({ signal }) => (await http.get<AboutPayload>('/profile/about', { signal })).data,
  })
}

/** Settings -> Profile and zones: the anchors, the zone sets in force and their suggestions. */
export function useTrainingProfileQuery() {
  return useQuery({
    queryKey: profileKeys.training(),
    queryFn: async ({ signal }) => (await http.get<TrainingProfilePayload>('/profile/training', { signal })).data,
  })
}

/** Settings -> Profile and zones: the nutrition goal in force and the estimate beside it. */
export function useNutritionGoalQuery() {
  return useQuery({
    queryKey: profileKeys.nutritionGoal(),
    queryFn: async ({ signal }) => (await http.get<NutritionGoalPayload>('/profile/nutrition-goal', { signal })).data,
  })
}
