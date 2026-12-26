<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { NutritionGoalPayload } from '../../api/profile'
import { MpAlert } from '../../components/ui'
import GoalFields from '../settings/GoalFields.vue'
import { useGoalForm } from '../settings/goalForm'
import { useWizardStep } from './wizardStep'

/**
 * Step 3 of the first-run setup, "Nutrition goal": what the athlete wants (lose, keep, gain, or a
 * number of calories to eat) and what that comes to in a day. It is the form of Settings ->
 * Profile and zones -> Nutrition goal without that card's "More options" and its button: "Next" is the
 * save, and it writes only the adjustment, so everything else of a goal on file stays.
 *
 * "Next" accepts what is on the screen. An account without a goal gets the one that is chosen,
 * "Keep my weight" when nothing was touched; while the profile is too empty for the estimate a
 * direction can still be saved and the own number, which is kept as a distance from the estimate,
 * is closed. "Skip" writes nothing, so the account stays without a goal.
 * `goal` is the goal as loaded (GET /profile/nutrition-goal); it is read again after the profile
 * step saved, so its estimate counts with the body typed there.
 */
const props = defineProps<{ goal: NutritionGoalPayload }>()
const { t } = useI18n()
const form = useGoalForm(computed(() => props.goal))
useWizardStep({ form })

/** the server refused something that no field of this step shows (the own number is the only field, and only while it is chosen) */
const unsaid = computed(() => form.failure.value === 'invalid' && form.valid.value && !(form.state.kind === 'own' && form.errors.value.own))
</script>

<template>
  <GoalFields :form="form" />
  <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.goal.stale')" />
  <MpAlert v-else-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
  <MpAlert v-else-if="unsaid" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
</template>
