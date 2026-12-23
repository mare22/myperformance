<script setup lang="ts">
import type { NutritionGoalPayload } from '../../api/profile'

/**
 * Step 3 of the first-run setup, "Cilj ishrane".
 *
 * PLACEHOLDER: this step has its address, its title, its place in the run and both buttons, and
 * no fields yet. Its body is the nutrition-goal form shared with Podešavanja -> Profil i zone,
 * mounted here:
 *
 *   const form = useGoalForm(computed(() => props.goal))
 *   useWizardStep({ form })
 *   <GoalFields :form="form" />
 *
 * `useWizardStep` (wizardStep.ts) is all the shell needs: "Dalje" calls `form.save()` while
 * `form.dirty` is true and moves on when it answers true; "Preskoči" moves on and saves nothing.
 * `goal` is the goal as loaded (GET /profile/nutrition-goal); it is read again after the profile
 * step saved, so its estimate counts with the body typed there.
 */
defineProps<{ goal: NutritionGoalPayload }>()
</script>

<template>
  <div data-step-placeholder="goal" />
</template>
