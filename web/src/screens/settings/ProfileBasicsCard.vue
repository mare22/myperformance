<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Sex, TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpButton, MpCard, MpCardNote, MpField, MpFieldRow, MpInput, MpInputGroup, MpLink, MpSelect } from '../../components/ui'
import { date, kg } from '../../lib/format'
import { numberText, useAnchorsForm } from './profileForm'

/**
 * Profile and zones -> Basics: sex, date of birth, height and the profile weight. The profile
 * weight is the one the calculations use (the calorie estimate, the macros per kilogram, the
 * ratio of a strength max to body weight, the coach's profile); weights logged in the morning
 * check-in are a series of their own, so the last of them is shown beside the field and can be
 * copied into it, never taken over silently. The link under it opens the check-in, where a weight
 * is typed.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const form = useAnchorsForm(computed(() => props.profile), ['sex', 'birthdate', 'height_cm', 'weight_kg'])

const SEXES: Sex[] = ['M', 'F', 'X']
const sexOptions = computed<Array<{ value: string; label: string }>>(() => [
  { value: '', label: t('profileSettings.basics.sexOptions.none') },
  ...SEXES.map((value) => ({ value, label: t(`profileSettings.basics.sexOptions.${value}`) })),
])
const yearOnly = computed(() => (props.profile.anchors.birthdate === null && props.profile.anchors.birth_year !== null ? props.profile.anchors.birth_year : null))
const logged = computed(() => props.profile.logged_weight)
/** the logged weight differs from the one in the field: worth offering */
const canCopy = computed(() => logged.value !== null && numberText(logged.value.kg) !== (form.text.weight_kg ?? '').trim())
function copyLogged(): void {
  if (logged.value) form.text.weight_kg = numberText(logged.value.kg)
}
</script>

<template>
  <MpCard :title="t('profileSettings.basics.title')" icon="duotone-user-circle" tone="weight" title-tag="h2">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="form.save">
      <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
      <MpFieldRow>
        <MpField id="profile-sex" :label="t('profileSettings.basics.sex')" :error="form.errors.sex">
          <MpSelect v-model="form.text.sex" :options="sexOptions" autocomplete="sex" />
        </MpField>
        <MpField
          id="profile-birthdate"
          :label="t('profileSettings.basics.birthdate')"
          :hint="yearOnly !== null ? t('profileSettings.basics.birthYearOnly', { year: yearOnly }) : undefined"
          :error="form.errors.birthdate"
        >
          <MpInput v-model="form.text.birthdate" type="date" num :min="profile.limits.birthdate[0]" :max="profile.limits.birthdate[1]" autocomplete="bday" />
        </MpField>
      </MpFieldRow>
      <MpFieldRow>
        <MpField id="profile-height" :label="t('profileSettings.basics.height')" :error="form.errors.height_cm">
          <MpInputGroup unit="cm">
            <MpInput v-model="form.text.height_cm" num inputmode="decimal" autocomplete="off" />
          </MpInputGroup>
        </MpField>
        <MpField id="profile-weight" :label="t('profileSettings.basics.weight')" :error="form.errors.weight_kg">
          <MpInputGroup unit="kg">
            <MpInput v-model="form.text.weight_kg" num inputmode="decimal" autocomplete="off" />
          </MpInputGroup>
        </MpField>
      </MpFieldRow>
      <MpCardNote>{{ t('profileSettings.basics.weightHint') }}</MpCardNote>
      <MpCardNote>
        <template v-if="logged">{{ t('profileSettings.basics.logged', { kg: kg(logged.kg), date: date(logged.date) }) }}&nbsp;</template>
        {{ t('profileSettings.basics.loggedNote') }}
        <MpLink :to="{ name: 'checkin' }" icon="bold-arrow-right">{{ t('profileSettings.basics.loggedLink') }}</MpLink>
      </MpCardNote>
      <div v-if="logged && canCopy">
        <MpButton variant="ghost" size="sm" icon="regular-arrow-down" @click="copyLogged">{{ t('profileSettings.basics.copyLogged', { kg: kg(logged.kg) }) }}</MpButton>
      </div>
      <MpAlert v-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="form.failure.value === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="form.dirty.value ? 'primary' : 'secondary'" :loading="form.saving.value" :disabled="form.saving.value || !form.dirty.value">
          {{ form.saving.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>
  </MpCard>
</template>
