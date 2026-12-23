<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpButton, MpCard, MpCardNote, MpDivider, MpField, MpFieldRow, MpInput, MpInputGroup } from '../../components/ui'
import ProfileZones from './ProfileZones.vue'
import { useAnchorsForm } from './profileForm'

/**
 * Profil i zone -> Puls: maximum, resting and threshold heart rate (bpm), with the heart-rate
 * zone sets under them. The three numbers are the derive's anchors: a change recomputes every
 * session's load and effort. The zones are edited apart and are never derived from the anchors
 * by themselves.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const form = useAnchorsForm(computed(() => props.profile), ['max_hr', 'resting_hr', 'lthr'])
const unit = computed(() => t('screens.feed.units.hr'))
</script>

<template>
  <MpCard :title="t('profileSettings.heart.title')" icon="duotone-heartbeat" tone="hr" title-tag="h2">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="form.save">
      <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
      <MpFieldRow>
        <MpField id="profile-max-hr" :label="t('profileSettings.heart.max')" :error="form.errors.max_hr">
          <MpInputGroup :unit="unit" tone="hr">
            <MpInput v-model="form.text.max_hr" num inputmode="numeric" autocomplete="off" />
          </MpInputGroup>
        </MpField>
        <MpField id="profile-resting-hr" :label="t('profileSettings.heart.resting')" :error="form.errors.resting_hr">
          <MpInputGroup :unit="unit" tone="hr">
            <MpInput v-model="form.text.resting_hr" num inputmode="numeric" autocomplete="off" />
          </MpInputGroup>
        </MpField>
      </MpFieldRow>
      <MpField id="profile-lthr" :label="t('profileSettings.heart.threshold')" :hint="t('profileSettings.heart.thresholdHint')" :error="form.errors.lthr">
        <MpInputGroup :unit="unit" tone="hr">
          <MpInput v-model="form.text.lthr" num inputmode="numeric" autocomplete="off" />
        </MpInputGroup>
      </MpField>
      <MpCardNote>{{ t('profileSettings.heart.note') }}</MpCardNote>
      <MpAlert v-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="form.failure.value === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="form.dirty.value ? 'primary' : 'secondary'" :loading="form.saving.value" :disabled="form.saving.value || !form.dirty.value">
          {{ form.saving.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>
    <MpDivider />
    <ProfileZones :profile="profile" kind="hr" />
  </MpCard>
</template>
