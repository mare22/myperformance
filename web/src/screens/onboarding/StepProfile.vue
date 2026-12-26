<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import type { Sex, TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpCard, MpField, MpInput, MpInputGroup, MpSegmented, MpWizardFields } from '../../components/ui'
import { num } from '../../lib/format'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from '../auth/describeError'
import { useAnchorsForm } from '../settings/profileForm'
import { useWizardStep } from './wizardStep'

/**
 * Step 1 of the first-run setup, "About you": the name (PATCH /user) and the body the calculations
 * start from (sex, date of birth, height, weight: PUT /profile/anchors), with the fields and
 * the validation of Settings -> Profile and zones -> Basics. Nothing is required: "Next" saves
 * what was changed and an empty field stays empty.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const auth = useAuthStore()
const FIELDS = ['sex', 'birthdate', 'height_cm', 'weight_kg'] as const
const anchors = useAnchorsForm(computed(() => props.profile), [...FIELDS])

// a field's error is about what was in it: it goes when the field is edited
for (const field of FIELDS) watch(() => anchors.text[field], () => (anchors.errors[field] = undefined))

const name = ref(auth.user?.name ?? '')
const nameError = ref('')
const savingName = ref(false)
const nameDirty = computed(() => name.value.trim() !== (auth.user?.name ?? ''))

const SEXES: Sex[] = ['M', 'F', 'X']
const sexOptions = computed(() => SEXES.map((value) => ({ value: value as string, label: t(`profileSettings.basics.sexOptions.${value}`) })))
const sex = computed<string | undefined>({
  get: () => anchors.text.sex || undefined,
  set: (value) => (anchors.text.sex = value ?? ''),
})

/** Full years from the typed date of birth to the athlete's today; null while there is no such date. */
const age = computed(() => {
  const born = /^(\d{4})-(\d{2})-(\d{2})$/.exec(anchors.text.birthdate ?? '')
  const today = /^(\d{4})-(\d{2})-(\d{2})$/.exec(props.profile.today)
  if (!born || !today) return null
  const hadBirthday = `${today[2]}-${today[3]}` >= `${born[2]}-${born[3]}`
  const years = Number(today[1]) - Number(born[1]) - (hadBirthday ? 0 : 1)
  return years >= 0 ? years : null
})

async function saveName(): Promise<boolean> {
  const next = name.value.trim()
  if (next === '') {
    nameError.value = t('profileSettings.errors.required')
    return false
  }
  savingName.value = true
  try {
    await auth.updateProfile({ name: next })
    name.value = next
    return true
  } catch (error) {
    const api = toApiError(error)
    nameError.value = api.status === 422 ? t('profileSettings.errors.other') : describeCommonError(api, t)
    return false
  } finally {
    savingName.value = false
  }
}

/** Saves what was changed; false leaves the step open with the reason on the field or under the card. */
async function save(): Promise<boolean> {
  nameError.value = ''
  if (nameDirty.value && !(await saveName())) return false
  if (!anchors.dirty.value) return true
  await anchors.save()
  return anchors.failure.value === null
}

useWizardStep({
  form: {
    dirty: computed(() => nameDirty.value || anchors.dirty.value),
    saving: computed(() => savingName.value || anchors.saving.value),
    save,
  },
})
</script>

<template>
  <MpCard>
    <MpWizardFields :cols="2">
      <MpField :label="t('onboarding.profile.name')" :error="nameError || undefined">
        <MpInput v-model="name" autocomplete="given-name" autocapitalize="words" maxlength="255" />
      </MpField>
      <MpField :label="t('profileSettings.basics.sex')" label-tag="span" :error="anchors.errors.sex">
        <MpSegmented v-model="sex" :label="t('profileSettings.basics.sex')" :options="sexOptions" block clearable />
      </MpField>
      <MpField :label="t('profileSettings.basics.birthdate')" :aside="age === null ? undefined : t('onboarding.profile.age', { n: num(age) })" :error="anchors.errors.birthdate">
        <MpInput v-model="anchors.text.birthdate" type="date" num :min="profile.limits.birthdate[0]" :max="profile.limits.birthdate[1]" autocomplete="bday" />
      </MpField>
      <MpWizardFields variant="pair">
        <MpField :label="t('profileSettings.basics.height')" :error="anchors.errors.height_cm">
          <MpInputGroup unit="cm">
            <MpInput v-model="anchors.text.height_cm" num inputmode="decimal" autocomplete="off" />
          </MpInputGroup>
        </MpField>
        <MpField :label="t('profileSettings.basics.weight')" :error="anchors.errors.weight_kg">
          <MpInputGroup unit="kg">
            <MpInput v-model="anchors.text.weight_kg" num inputmode="decimal" autocomplete="off" />
          </MpInputGroup>
        </MpField>
      </MpWizardFields>
    </MpWizardFields>
  </MpCard>
  <MpAlert v-if="anchors.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
  <MpAlert v-else-if="anchors.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
</template>
