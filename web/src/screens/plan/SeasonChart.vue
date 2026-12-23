<script setup lang="ts">
import { computed, ref } from 'vue'
import type { SeasonPayload } from '../../api/plans'
import { MpCard, MpChart, MpLegend, MpSegmented, type Tone } from '../../components/ui'
import { date, dateSpan, num } from '../../lib/format'
import { kindTone, usePlanWords } from './plan'

/**
 * The season as one wide chart (desktop; theme preset `weeklyVolume` with its season layers): a bar
 * per week for what the athlete did (km on foot, or load), the plan as a dashed step line, this week
 * glowing, the plan's blocks as bands in their kind's colour, the races and life events as marks
 * through their week. A week that has not started has no bar (never a zero); the tooltip carries
 * the week's counts and the Tier C fitness projection, described, never a verdict.
 */
const props = defineProps<{ data: SeasonPayload }>()
const w = usePlanWords()
const { t } = w

const metric = ref<'km' | 'load'>('km')
const metricOptions = computed(() => [
  { value: 'km' as const, label: t('plan.seasonView.metric.km') },
  { value: 'load' as const, label: t('plan.seasonView.metric.load') },
])

const chart = computed(() => {
  const d = props.data
  const km = metric.value === 'km'
  const weeks = d.weeks.map((wk) => ({
    label: date(wk.start_date),
    value: wk.actual ? (km ? (wk.actual.run_distance_m !== null ? wk.actual.run_distance_m / 1000 : null) : wk.actual.load) : null,
    plan: wk.planned ? (km ? (wk.planned.run_distance_max_m !== null ? wk.planned.run_distance_max_m / 1000 : null) : wk.planned.load) : null,
    title: [wk.plan_week_index ? t('plan.week', { n: wk.plan_week_index }) : null, dateSpan(wk.start_date, wk.end_date), w.kind(wk.kind)].filter(Boolean).join(' · '),
  }))
  const phases = d.phases
    .filter((p) => p.kind !== 'outside_plan')
    .map((p) => ({ from: p.first_index, to: p.last_index, tone: kindTone(p.kind) ?? 'time', label: p.kind === 'unspecified' ? '' : (w.kind(p.kind) ?? '') }))
  // one mark per week: its races, then its life events, named shortly
  const byWeek = new Map<number, { label: string[]; tone: string }>()
  for (const r of d.races) {
    const i = d.weeks.findIndex((wk) => r.date >= wk.start_date && r.date <= wk.end_date)
    if (i < 0) continue
    const m = byWeek.get(i) ?? { label: [], tone: 'prediction' }
    m.label.push(r.priority ? t('plan.seasonView.raceMark', { p: r.priority }) : t('plan.race.title'))
    m.tone = 'prediction'
    byWeek.set(i, m)
  }
  for (const e of d.events) {
    const i = d.weeks.findIndex((wk) => e.date <= wk.end_date && (e.end_date ?? e.date) >= wk.start_date)
    if (i < 0) continue
    const m = byWeek.get(i) ?? { label: [], tone: 'time' }
    m.label.push(t(`plan.eventKind.${e.kind}`))
    byWeek.set(i, m)
  }
  const marks = [...byWeek.entries()].map(([index, m]) => ({ index, label: m.label.join(' · '), tone: m.tone }))
  const tips = d.weeks.map((wk) => {
    const rows: Array<{ label: string; value: string | null; unit?: string }> = []
    if (wk.counts) rows.push({ label: t('plan.seasonView.tipDone'), value: t('plan.counts', { done: num(wk.counts.done), of: num(wk.counts.training) }) })
    if (wk.projection) rows.push({ label: t('plan.seasonView.tipFitness'), value: num(wk.projection.ctl, 0) })
    return rows
  })
  return { weeks, current: d.focus_index ?? -1, phases, marks, tips }
})
const opts = computed(() =>
  metric.value === 'km'
    ? { window: t('plan.seasonView.title'), name: t('plan.seasonView.metric.km'), planName: t('plan.seasonView.planLine'), unit: 'km' }
    : { window: t('plan.seasonView.title'), name: t('plan.seasonView.metric.load'), planName: t('plan.seasonView.planLine'), unit: '', fmt: (v: number) => num(v, 0) },
)
/** the kinds this season has, once each: what the bands' colours mean */
const legend = computed(() => {
  const seen = new Set<string>()
  const out: Array<{ label: string; tone: Tone; shape: 'bar' }> = []
  for (const p of props.data.phases) {
    if (p.kind === 'outside_plan' || p.kind === 'unspecified' || seen.has(p.kind)) continue
    seen.add(p.kind)
    out.push({ label: w.kind(p.kind) ?? p.kind, tone: kindTone(p.kind) ?? 'time', shape: 'bar' })
  }
  return out
})
const window = computed(() => t('plan.seasonView.window', { n: props.data.window.weeks, date: date(props.data.window.end) }, props.data.window.weeks))
</script>

<template>
  <MpCard :title="t('plan.seasonView.chartTitle')" :window="window" icon="duotone-stairs" tone="fitness">
    <div class="flex flex-col gap-3">
      <div class="flex">
        <MpSegmented v-model="metric" :label="t('plan.seasonView.metric.label')" :options="metricOptions" size="sm" />
      </div>
      <MpChart preset="weeklyVolume" :data="chart" :opts="opts" h="lg" :label="t('plan.seasonView.chartTitle')" />
      <MpLegend v-if="legend.length" :items="legend" size="sm" :label="t('plan.seasonView.kinds')" />
    </div>
  </MpCard>
</template>
