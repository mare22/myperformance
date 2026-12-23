<script setup lang="ts">
import type { TrainingProfilePayload } from '../../api/profile'

/**
 * Step 2 of the first-run setup, "Zone pulsa".
 *
 * PLACEHOLDER: this step has its address, its title, its place in the run and both buttons, and
 * no fields yet. Its body is the heart-rate form shared with Podešavanja -> Profil i zone,
 * mounted here in a card:
 *
 *   const form = useHrZonesForm(computed(() => props.profile))
 *   useWizardStep({ form })
 *   <MpCard><HrZonesFields :form="form" /></MpCard>
 *
 * `useWizardStep` (wizardStep.ts) is all the shell needs: "Dalje" calls `form.save()` while
 * `form.dirty` is true and moves on when it answers true; "Preskoči" moves on and saves nothing.
 * `profile` is the training profile as loaded (GET /profile/training); it follows every save.
 */
defineProps<{ profile: TrainingProfilePayload }>()
</script>

<template>
  <div data-step-placeholder="zones" />
</template>
