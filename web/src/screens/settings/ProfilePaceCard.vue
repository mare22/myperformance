<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpButton, MpCard, MpDivider, MpField, MpInput, MpInputGroup, MpToggle } from '../../components/ui'
import ProfileZones from './ProfileZones.vue'
import { useAnchorsForm } from './profileForm'

/**
 * Profil i zone -> Tempo: the threshold pace, typed as min:s per km and stored as seconds per
 * km, whether pace zones are judged on grade-adjusted pace, and the pace zone sets under them.
 * Both are the derive's anchors: a change recomputes every session.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const form = useAnchorsForm(computed(() => props.profile), ['threshold_pace_s_per_km'], true)
</script>

<template>
  <MpCard :title="t('profileSettings.pace.title')" icon="duotone-gauge" tone="pace" title-tag="h2">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="form.save">
      <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
      <MpField id="profile-threshold-pace" :label="t('profileSettings.pace.threshold')" :hint="t('profileSettings.pace.thresholdHint')" :error="form.errors.threshold_pace_s_per_km">
        <MpInputGroup unit="/km" tone="pace">
          <MpInput v-model="form.text.threshold_pace_s_per_km" num inputmode="text" placeholder="4:30" autocomplete="off" />
        </MpInputGroup>
      </MpField>
      <MpToggle v-model="form.gap.value" layout="row" tone="pace" :label="t('profileSettings.pace.gap')" :hint="t('profileSettings.pace.gapHint')" :disabled="form.saving.value" />
      <MpAlert v-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="form.failure.value === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="form.dirty.value ? 'primary' : 'secondary'" :loading="form.saving.value" :disabled="form.saving.value || !form.dirty.value">
          {{ form.saving.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>
    <MpDivider />
    <ProfileZones :profile="profile" kind="pace" />
  </MpCard>
</template>
