<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SpikeBlock, SpikeSession } from '../../api/training'
import { MpAlert, MpButton, MpInfo, MpInfoSheet, MpSheet } from '../../components/ui'
import { date, distance, num, pct, weekday } from '../../lib/format'
import { capital } from './today'

/**
 * The spike rule when it fires (the one load rule with strong evidence: one session on foot
 * longer than the longest of the 30 days before it, Frandsen 2025). Described in words and in
 * the info tone - never a red alarm; the study's bands and hazard ratios sit behind the "i".
 */
const props = defineProps<{ session: SpikeSession; block: SpikeBlock }>()
const { t } = useI18n()
const sheet = ref(false)

const text = computed(() => {
  const d = props.session.distance!
  return t('screens.today.spike.text', {
    day: capital(weekday(props.session.local_date)),
    value: distance(d.value),
    pct: pct((d.ratio ?? 1) - 1),
    days: props.block.lookback_days,
    max: distance(d.max30),
    date: date(d.max30_date),
  })
})
const bands = computed(() =>
  props.block.bands.map((b) => ({
    label: t(`screens.today.spike.band.${b.key}`),
    value: t('screens.today.spike.bandValue', { hr: num(b.hr, 2) }),
    tone: b.key === props.session.distance?.band ? ('info' as const) : ('neutral' as const),
  })),
)
</script>

<template>
  <MpAlert tone="info" :title="t('screens.today.spike.title', { days: block.lookback_days })" :text="text">
    <template #actions>
      <MpButton variant="ghost" size="sm" icon-end="regular-caret-right" :to="{ name: 'activity', params: { id: session.id } }">{{ t('screens.today.spike.open') }}</MpButton>
    </template>
    <template #end><MpInfo :label="t('screens.today.spike.info')" :expanded="sheet" @click="sheet = true" /></template>
  </MpAlert>

  <MpSheet v-model:open="sheet" variant="info" :title="t('screens.today.spike.term')">
    <MpInfoSheet
      :term="t('screens.today.spike.term')"
      icon="duotone-sneaker-move"
      tone="volume"
      :def="t('screens.today.spike.def', { days: block.lookback_days })"
      :bands-label="t('screens.today.spike.bandsLabel')"
      :bands="bands"
      :caveats-label="t('screens.today.spike.caveatsLabel')"
      :caveats="[t('screens.today.spike.others')]"
      :source="t('screens.today.spike.source')"
    />
  </MpSheet>
</template>
