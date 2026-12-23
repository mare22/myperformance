<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useEffortHistoryQuery, type DistanceBests, type RecordsPayload } from '../../api/training'
import { MpButton, MpCard, MpChart, MpChipRow, MpEmpty, MpList, MpRow } from '../../components/ui'
import { date, duration, monthShort, num, pace } from '../../lib/format'
import { bestEffortName, monthlyBest } from './records'

/**
 * One distance's history (GET /training/records/efforts?name=): the fastest effort of every
 * month as a line (a month without an effort is a gap, never a zero), the all-time record as the
 * dashed line it is measured against, then the three fastest efforts as doorways to their
 * activities. The distance is a view (`?d=` in the URL), picked here or by a medal above.
 */
const props = defineProps<{ data: RecordsPayload; name: string }>()
const emit = defineEmits<{ pick: [name: string] }>()
const { t, te } = useI18n()
const history = useEffortHistoryQuery(() => props.name)

const bests = computed<DistanceBests | null>(() => props.data.bests.find((b) => b.name === props.name) ?? null)
const label = computed(() => bestEffortName(t, te, props.name))
const options = computed(() => props.data.bests.filter((b) => b.best).map((b) => ({ value: b.name, label: bestEffortName(t, te, b.name) })))
const model = computed({
  get: () => props.name,
  set: (v: string | string[] | null) => {
    if (typeof v === 'string') emit('pick', v)
  },
})

const series = computed(() => {
  const h = history.data.value
  if (!h || h.name !== props.name) return undefined
  return monthlyBest(h.efforts, props.data.today)
})
const chartData = computed(() => {
  const s = series.value
  const best = history.data.value?.best_s
  if (!s) return undefined
  return { x: s.dates.map((d) => monthShort(d)), y: s.y, ...(best ? { goal: best, goalLabel: t('screens.records.history.goal') } : {}) }
})
const empty = computed(() => (history.data.value && history.data.value.name === props.name && history.data.value.count === 0 ? t('screens.records.history.empty') : undefined))
const opts = computed(() => {
  const b = bests.value
  return {
    tone: 'gold',
    name: t('screens.records.history.time'),
    fmt: (v: number) => duration(v),
    window: t('screens.records.history.chartWindow'),
    averages: [
      { label: t('screens.records.history.best'), value: b?.best ? duration(b.best.elapsed_time_s) : null, tone: 'gold' },
      { label: t('screens.records.history.recent', { days: props.data.form_days }), value: b?.recent_best ? duration(b.recent_best.elapsed_time_s) : null },
      { label: t('screens.records.history.count'), value: b ? num(b.efforts, 0) : null },
    ],
  }
})

const MEDAL = ['gold', 'silver', 'bronze'] as const
const top = computed(() =>
  (bests.value?.top ?? []).map((e, i) => ({
    key: `${e.activity_id}-${i}`,
    tone: MEDAL[i] ?? 'bronze',
    title: duration(e.elapsed_time_s),
    sub: [date(e.local_date), e.activity_name].filter(Boolean).join(' · '),
    trailing: pace(e.pace_s_per_km),
    to: { name: 'activity', params: { id: e.activity_id } },
  })),
)
</script>

<template>
  <MpCard
    :title="t('screens.records.history.title', { d: label })"
    icon="duotone-chart-line-up"
    tone="gold"
    :window="bests ? t('screens.records.history.window', { n: bests.efforts }, bests.efforts) : undefined"
  >
    <MpChipRow v-model="model" :label="t('screens.records.history.pick')" :options="options" size="sm" />
    <MpEmpty v-if="history.isError.value" size="sm" icon="duotone-wifi-slash" tone="gold" :title="t('screens.records.history.error')">
      <template #actions><MpButton variant="secondary" size="sm" icon="regular-arrow-clockwise" @click="history.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>
    <MpChart v-else preset="area" h="md" :data="chartData" :empty="empty" :opts="opts" :label="t('screens.records.history.chart', { d: label })" />
    <MpList v-if="top.length" :title="t('screens.records.history.top')">
      <MpRow v-for="r in top" :key="r.key" icon="fill-medal" :tone="r.tone" :title="r.title" :sub="r.sub" :trailing="r.trailing" trailing-unit="/km" :to="r.to" />
    </MpList>
  </MpCard>
</template>
