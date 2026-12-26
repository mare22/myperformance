<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TrainingProfilePayload } from '../../api/profile'
import { MpAlert, MpButton, MpCard, MpDisclosure, MpField, MpInfoSheet, MpInput, MpInputGroup, MpSheet } from '../../components/ui'
import HrZonesFields from './HrZonesFields.vue'
import ProfileZoneSets from './ProfileZoneSets.vue'
import { useHrZonesForm, type MoreHeartRate } from './hrZonesForm'

/**
 * Profile and zones -> Heart rate and zones: the maximum heart rate with the zones that follow it (or the
 * zones typed by hand), and under "More options" the resting and the threshold heart rate, which
 * the load of a session is computed with and the zones are not. One button saves all of it; the
 * older zone sets are listed under it once there is more than one.
 */
const props = defineProps<{ profile: TrainingProfilePayload }>()
const { t } = useI18n()
const form = useHrZonesForm(computed(() => props.profile), { more: true })
const unit = computed(() => t('screens.feed.units.hr'))

const more = ref(false)
const info = ref<MoreHeartRate | null>(null)
// a field under "More options" that has an error is never left folded away
watch(
  () => form.errors.value.resting_hr ?? form.errors.value.lthr,
  (error) => {
    if (error) more.value = true
  },
)
</script>

<template>
  <MpCard :title="t('profileSettings.heart.title')" icon="duotone-heartbeat" tone="hr" title-tag="h2">
    <form class="flex flex-col gap-4" novalidate @submit.prevent="form.save">
      <MpAlert v-if="form.failure.value === 'stale'" tone="info" variant="compact" :text="t('profileSettings.stale')" />
      <HrZonesFields :form="form" />
      <MpDisclosure v-model:open="more" :label="t('profileSettings.heart.more')">
        <MpField
          id="profile-resting-hr"
          :label="t('profileSettings.heart.resting')"
          :error="form.errors.value.resting_hr"
          :info="t('profileSettings.heart.info.resting.label')"
          :info-open="info === 'resting_hr'"
          @info="info = 'resting_hr'"
        >
          <MpInputGroup :unit="unit" tone="hr">
            <MpInput v-model="form.more.resting_hr" num inputmode="numeric" autocomplete="off" />
          </MpInputGroup>
        </MpField>
        <MpField
          id="profile-lthr"
          :label="t('profileSettings.heart.threshold')"
          :error="form.errors.value.lthr"
          :info="t('profileSettings.heart.info.threshold.label')"
          :info-open="info === 'lthr'"
          @info="info = 'lthr'"
        >
          <MpInputGroup :unit="unit" tone="hr">
            <MpInput v-model="form.more.lthr" num inputmode="numeric" autocomplete="off" />
          </MpInputGroup>
        </MpField>
      </MpDisclosure>
      <MpAlert v-if="form.failure.value === 'failed'" tone="watch" variant="compact" :text="t('profileSettings.failed')" />
      <MpAlert v-if="form.failure.value === 'invalid'" tone="watch" variant="compact" :text="t('profileSettings.invalid')" />
      <div>
        <MpButton type="submit" :variant="form.dirty.value ? 'primary' : 'secondary'" :loading="form.saving.value" :disabled="form.saving.value || !form.dirty.value || !form.valid.value">
          {{ form.saving.value ? t('profileSettings.saving') : t('profileSettings.save') }}
        </MpButton>
      </div>
    </form>
    <ProfileZoneSets :profile="profile" kind="hr" />

    <MpSheet :open="info === 'resting_hr'" variant="info" :title="t('profileSettings.heart.resting')" @update:open="info = null">
      <MpInfoSheet :term="t('profileSettings.heart.resting')" icon="duotone-heartbeat" tone="hr" :def="t('profileSettings.heart.info.resting.def')" />
    </MpSheet>
    <MpSheet :open="info === 'lthr'" variant="info" :title="t('profileSettings.heart.threshold')" @update:open="info = null">
      <MpInfoSheet :term="t('profileSettings.heart.threshold')" icon="duotone-heartbeat" tone="hr" :def="t('profileSettings.heart.info.threshold.def')" />
    </MpSheet>
  </MpCard>
</template>
