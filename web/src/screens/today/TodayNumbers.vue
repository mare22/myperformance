<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TodayPayload } from '../../api/training'
import { MpKpi, MpKpiGrid, MpSection, MpSpark, type DeltaProps } from '../../components/ui'
import { hoursMinutes, num } from '../../lib/format'
import { trendChange, useLoadDelta } from '../../lib/load'
import { card } from './today'

/**
 * "Brojevi" (theme tpl-danas): the key metrics as doorways - fitness and fatigue with their
 * 42-day trend (to Statistika -> Opterećenje), this week's time and load against the same days of
 * last week (time to Trčanje, load to Opterećenje). Every pill names its baseline; load-family
 * changes are described (`better: 'none'`), never judged.
 */
const props = defineProps<{ data: TodayPayload }>()
const { t } = useI18n()
const loadDelta = useLoadDelta()

const form = computed(() => (props.data.form.available ? props.data.form : null))
const trend = computed(() => form.value?.trend ?? [])
const trendDays = computed(() => trend.value.length)
const sameDays = computed(() => (props.data.week.compare.unavailable ? null : t('screens.today.week.sameDays')))

function weekDelta(key: 'moving_time_s' | 'load', format: (v: number) => string): DeltaProps | undefined {
  const c = card(props.data.week, key)
  if (!c || c.delta === null || c.previous === null || !sameDays.value) return undefined
  return { change: c.delta, better: 'none', format, base: sameDays.value }
}

const tiles = computed(() => {
  const f = form.value
  const load = (tab: string) => ({ name: 'stats', params: { tab } })
  const ctl28 = f?.ctl_change_28d ?? null
  const atl7 = trendChange(trend.value, 'atl', 7)
  const time = card(props.data.week, 'moving_time_s')
  const weekLoad = card(props.data.week, 'load')
  const target = props.data.week_strip.plan?.week
  return [
    {
      key: 'fitness',
      label: t('screens.today.kpi.fitness'),
      tone: 'fitness' as const,
      value: f && f.ctl !== null ? num(f.ctl, 0) : null,
      delta: loadDelta(ctl28, 28),
      spark: trend.value.map((r) => r.ctl),
      sparkLabel: t('screens.today.kpi.spark', { name: t('screens.today.kpi.fitness'), days: trendDays.value }),
      to: load('opterecenje'),
    },
    {
      key: 'fatigue',
      label: t('screens.today.kpi.fatigue'),
      tone: 'fatigue' as const,
      value: f && f.atl !== null ? num(f.atl, 0) : null,
      delta: loadDelta(atl7, 7),
      spark: trend.value.map((r) => r.atl),
      sparkLabel: t('screens.today.kpi.spark', { name: t('screens.today.kpi.fatigue'), days: trendDays.value }),
      to: load('opterecenje'),
    },
    {
      key: 'time',
      label: t('screens.today.kpi.time'),
      tone: 'time' as const,
      value: time?.value === null || time?.value === undefined ? null : hoursMinutes(time.value),
      unit: 'h',
      delta: weekDelta('moving_time_s', hoursMinutes),
      sub: t('screens.today.kpi.sessions', { n: props.data.week.sessions }, props.data.week.sessions),
      to: load('trcanje'),
    },
    {
      key: 'load',
      label: t('screens.today.kpi.load'),
      tone: 'fatigue' as const,
      value: weekLoad?.value === null || weekLoad?.value === undefined ? null : num(weekLoad.value, 0),
      delta: weekDelta('load', (v) => num(v, 0)),
      sub:
        target && target.load_target_min !== null && target.load_target_max !== null
          ? t('screens.today.kpi.planLoad', { min: num(target.load_target_min, 0), max: num(target.load_target_max, 0) })
          : undefined,
      to: load('opterecenje'),
    },
  ]
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <MpSection size="sm" :eyebrow="t('screens.today.kpi.eyebrow')" :action-label="t('screens.today.kpi.action')" :action-to="{ name: 'stats', params: { tab: 'trcanje' } }" />
    <MpKpiGrid :cols="2">
      <MpKpi v-for="k in tiles" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :delta="k.delta" :sub="k.sub" :to="k.to">
        <template v-if="k.spark" #spark><MpSpark :values="k.spark" :tone="k.tone" :label="k.sparkLabel" /></template>
      </MpKpi>
    </MpKpiGrid>
  </div>
</template>
