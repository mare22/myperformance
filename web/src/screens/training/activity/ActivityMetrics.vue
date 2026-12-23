<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpAlert, MpCard, MpInfoSheet, MpList, MpRow, MpSheet, type IconName, type Tone } from '../../../components/ui'
import type { ActivityPayload } from '../../../api/training/types'
import { climb, num, pace, signed } from '../../../lib/format'

/**
 * The computed figures of one session, each a row that opens its explanation (the "i" sheet):
 * load and where it came from, IF, EF, decoupling, GAP, NGP, VAM, descent, climb per km. A figure
 * the sport cannot have is not listed (blank); one that could exist but was not computed is a
 * dash. The load's evidence tier comes from the API.
 */
const props = defineProps<{ payload: ActivityPayload }>()
const { t } = useI18n()
const open = ref<string | null>(null)

type Item = { key: string; icon: IconName; tone: Tone; value: string | null; unit?: string; sub?: string }
const items = computed<Item[]>(() => {
  const m = props.payload.metrics
  const na = new Set(props.payload.not_applicable)
  const list: Item[] = [
    {
      key: 'load',
      icon: 'duotone-fire',
      tone: 'fatigue',
      value: m.load === null ? null : num(m.load),
      sub: t(`screens.activity.metrics.sources.${m.load_source}`),
    },
    { key: 'if', icon: 'duotone-lightning', tone: 'fatigue', value: m.intensity_factor === null ? null : num(m.intensity_factor, 2) },
  ]
  // EF is grade-adjusted speed per heartbeat: no pace, no EF (blank, not a dash)
  if (!na.has('pace')) list.push({ key: 'ef', icon: 'duotone-heartbeat', tone: 'hr', value: m.efficiency_factor === null ? null : num(m.efficiency_factor, 2) })
  if (!na.has('decoupling')) list.push({ key: 'decoupling', icon: 'duotone-pulse', tone: 'hr', value: m.decoupling_pct === null ? null : signed(m.decoupling_pct, 1), unit: '%' })
  if (!na.has('gap')) {
    list.push({ key: 'gap', icon: 'duotone-mountains', tone: 'pace', value: m.gap_s_per_km === null ? null : pace(m.gap_s_per_km), unit: '/km' })
    list.push({ key: 'ngp', icon: 'duotone-gauge', tone: 'pace', value: m.ngp_s_per_km === null ? null : pace(m.ngp_s_per_km), unit: '/km' })
  }
  if (!na.has('elevation') && props.payload.activity.elevation_gain_m !== null) {
    list.push({ key: 'vam', icon: 'duotone-stairs', tone: 'climb', value: m.vam_m_per_h === null ? null : num(m.vam_m_per_h), unit: t('screens.activity.metrics.units.vam') })
    list.push({ key: 'descent', icon: 'duotone-trend-down', tone: 'climb', value: m.elevation_loss_m === null ? null : climb(m.elevation_loss_m), unit: 'm' })
  }
  return list
})

const term = computed(() => (open.value ? t(`screens.activity.metrics.info.${open.value}.term`) : ''))
const current = computed(() => items.value.find((i) => i.key === open.value))
const source = computed(() => {
  if (open.value !== 'load') return undefined
  return t('screens.activity.metrics.tier', { tier: props.payload.metrics.tiers.load.tier })
})
const sheet = computed({ get: () => open.value !== null, set: (v: boolean) => !v && (open.value = null) })
</script>

<template>
  <MpCard :title="t('screens.activity.sections.metrics')" icon="duotone-chart-bar-horizontal" tone="fatigue">
    <MpAlert v-if="!payload.metrics.available" tone="info" variant="compact" :text="t('screens.activity.metrics.pending')" />
    <MpList variant="plain">
      <MpRow
        v-for="item in items"
        :key="item.key"
        as="button"
        :icon="item.icon"
        :tone="item.tone"
        :title="t(`screens.activity.metrics.${item.key}`)"
        :sub="item.sub"
        :trailing="item.value"
        :trailing-unit="item.unit"
        :trailing-tone="item.tone"
        :aria-haspopup="'dialog'"
        @click="open = item.key"
      />
    </MpList>
  </MpCard>
  <MpSheet v-model:open="sheet" :title="term" variant="info">
    <MpInfoSheet v-if="current" :term="term" :icon="current.icon" :tone="current.tone" :def="t(`screens.activity.metrics.info.${current.key}.def`)" :source="source" :how-label="t('screens.activity.metrics.howLabel')">
      <template v-if="current.key === 'load'" #how>{{ t('screens.activity.metrics.info.load.how', { source: current.sub }) }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
