<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RecoveryBlock } from '../../api/training'
import { MpCard, MpChart } from '../../components/ui'

/**
 * "Oporavak" (theme tpl-danas desktop column): HRV and sleep of the last six weeks in two lanes
 * (preset `sleepHrv`). A day without a check-in is a gap, never a zero. No normal band is drawn:
 * the API sends a mean, not a range, and the screen invents none. The card's action opens Telo
 * (/body: open injuries and illnesses, and the diary with the mornings): Telo belongs to Danas (route meta
 * `tab: 'home'`), and this is its doorway on the phone, where the sidebar's "Više" is not drawn -
 * the way Feed's bests card opens Rekordi.
 */
const props = defineProps<{ recovery: RecoveryBlock }>()
const { t } = useI18n()

const hrv = computed(() => props.recovery.fields.find((f) => f.key === 'hrv_rmssd'))
const sleep = computed(() => props.recovery.fields.find((f) => f.key === 'sleep_secs'))
const days = computed(() => (sleep.value ?? hrv.value)?.series.map((p) => p.date) ?? [])
const any = computed(() => [hrv.value, sleep.value].some((f) => f?.series.some((p) => p.value !== null)))
const data = computed(() => ({
  dates: days.value,
  hrv: hrv.value?.series.map((p) => p.value) ?? [],
  sleep: sleep.value?.series.map((p) => (p.value === null ? null : p.value / 3600)) ?? [],
}))
</script>

<template>
  <MpCard
    :title="t('screens.today.recovery.title')"
    icon="duotone-moon-stars"
    tone="recovery"
    :window="t('screens.today.recovery.window', { days: recovery.lane_days })"
    :action-label="t('nav.body')"
    :action-to="{ name: 'body' }"
  >
    <MpChart
      preset="sleepHrv"
      h="md"
      :data="any ? data : undefined"
      :empty="any ? undefined : t('screens.today.recovery.empty')"
      :opts="{ window: t('screens.today.recovery.window', { days: recovery.lane_days }) }"
      :label="t('screens.today.recovery.title')"
    />
  </MpCard>
</template>
