<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpCard } from '../../components/ui'
import HrZonesFields from '../settings/HrZonesFields.vue'
import { useHrZonesForm } from '../settings/hrZonesForm'
import { useWizardStep } from './wizardStep'

/**
 * Step 2 of the first-run setup, "Zone pulsa": the maximum heart rate and the zones that follow
 * it, or the zones typed by hand. It is the form of Podešavanja -> Profil i zone -> Puls i zone
 * without that card's other heart rates, its older sets and its button: "Dalje" is the save.
 *
 * "Dalje" accepts what is on the screen. With a date of birth and no maximum on file the field
 * opens on the estimate from the age, and "Dalje" writes it as the maximum together with its
 * zones; with a maximum on file and no zones it writes the zones; with nothing typed and nothing
 * to estimate from it writes nothing and moves on. "Preskoči" writes nothing in every case.
 * `profile` is the training profile as loaded (GET /profile/training); it follows every save.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const form = useHrZonesForm(computed(() => props.profile))
useWizardStep({ form })

/** the server refused something that no field of this step shows */
const unsaid = computed(() => form.failure.value === 'invalid' && form.valid.value && !form.errors.value.max && !form.errors.value.zones)
</script>

<template>
  <MpCard><HrZonesFields :form="form" /></MpCard>
  <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
  <MpAlert v-else-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
  <MpAlert v-else-if="unsaid" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
</template>
