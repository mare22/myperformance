<script setup lang="ts">
import { computed, ref } from 'vue'
import type { PlanCaveat, PlanProjection } from '../../api/plans'
import { MpCard, MpCardNote, MpChart, MpInfoSheet, MpSheet } from '../../components/ui'
import { date, num } from '../../lib/format'
import { usePlanWords } from './plan'

/**
 * The fitness projection (Tier C): measured fitness on the last day with a curve, carried over the
 * plan's own loads - a description of where the plan leads if it happens as written, never a
 * forecast or a verdict. It stops at the first day the plan gives no load (a dash is not a zero)
 * and never runs past the plan; both are said in words. Drawn as a line with its ends labelled.
 */
const props = defineProps<{ projection: PlanProjection | null; caveats: PlanCaveat[] }>()
const { t } = usePlanWords()
const info = ref(false)

const p = computed(() => props.projection)
const days = computed(() => p.value?.days ?? [])
const chart = computed(() => (days.value.length >= 2 ? { dates: days.value.map((d) => d.date), y: days.value.map((d) => d.ctl) } : undefined))
const words = computed(() => {
  const pr = p.value
  if (!pr || !pr.available || !days.value.length) return [t('plan.projection.none')]
  const last = days.value[days.value.length - 1]!
  const out = [
    t('plan.projection.line', {
      from: num(pr.anchor_ctl, 0),
      fromDate: date(pr.anchor_date),
      to: num(last.ctl, 0),
      toDate: date(last.date),
    }),
  ]
  if (pr.stops_at && pr.stops_reason === 'load_not_given') out.push(t('plan.projection.stops', { date: date(pr.stops_at) }))
  if (props.caveats.includes('projection_ends_with_plan')) out.push(t('plan.caveat.projection_ends_with_plan'))
  return out
})
</script>

<template>
  <MpCard :title="t('plan.projection.title')" :window="t('plan.projection.tier')" icon="duotone-trend-up" tone="fitness" :info="t('plan.projection.info')" :info-open="info" @info="info = true">
    <div class="flex flex-col gap-3">
      <MpChart v-if="chart" preset="area" :data="chart" :opts="{ tone: 'fitness', name: t('plan.projection.series'), labels: 'ends', fmt: (v: number) => num(v, 0) }" h="sm" :label="t('plan.projection.title')" />
      <MpCardNote v-for="line in words" :key="line">{{ line }}</MpCardNote>
    </div>
  </MpCard>
  <MpSheet v-model:open="info" variant="info" :title="t('plan.projection.title')">
    <MpInfoSheet
      :term="t('plan.projection.title')"
      :def="t('plan.projection.def')"
      icon="duotone-trend-up"
      tone="fitness"
      :how-label="t('plan.info.how')"
      :caveats-label="t('plan.info.caveats')"
      :caveats="[t('plan.projection.tierC')]"
      :source="t('plan.projection.source')"
    >
      <template #how>{{ t('plan.projection.how') }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
