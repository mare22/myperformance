<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Metric, SessionExercise, SessionPayload, StrengthSet, TopSet } from '../../../api/strength'
import { MpBars, MpCard, MpCardNote, MpTable, type TableColumn, type Tone } from '../../../components/ui'
import { num } from '../../../lib/format'
import { amountField, liftDate, liftKg, liftName, useStrengthWords } from '../strength'

/**
 * The session's side column (theme tpl-snaga, desktop right; under the sets on phone): today
 * against last time per movement (the heaviest set of each, the change in kg or reps - never one
 * blended number), and the working sets per muscle (fractional: primary 1, secondary 0,5; the
 * muscles in words, no map).
 */
const props = defineProps<{ payload: SessionPayload }>()
const { t } = useI18n()
const words = useStrengthWords()

type CompareRow = {
  key: string
  name: string
  today: string | null
  prev: string | null
  change: string | null
  tone?: Tone
  dim: boolean
}

type Shown = Pick<StrengthSet, 'reps' | 'weight_kg' | 'seconds' | 'distance_m' | 'per_side' | 'kind'>

/**
 * The set a movement is read by: the server's top set (the heaviest weighed one), else - nothing
 * weighed (bodyweight, a band, a hold) - the working set with the most reps, seconds or metres.
 */
function leading(top: TopSet | null | undefined, sets: StrengthSet[], metric: Metric): Shown | null {
  if (top && top.kind !== 'warmup') return top
  const field = amountField(metric)
  let best: StrengthSet | null = null
  for (const s of sets) {
    if (s.kind === 'warmup' || s[field] === null) continue
    if (!best || (s[field] ?? 0) > (best[field] ?? 0)) best = s
  }
  return best
}

function change(today: Shown | null, prev: Shown | null): { text: string | null; tone?: Tone } {
  if (!today || !prev) return { text: null }
  // with a weight one time and without it the other, the two do not compare
  if ((today.weight_kg === null) !== (prev.weight_kg === null)) return { text: null }
  if (today.weight_kg !== null && prev.weight_kg !== null && today.weight_kg !== prev.weight_kg) {
    const d = today.weight_kg - prev.weight_kg
    return { text: `${d > 0 ? '▲' : '▼'} ${liftKg(Math.abs(d))} ${t('strength.units.kg')}`, tone: d > 0 ? 'better' : 'neutral' }
  }
  const field = today.seconds !== null ? 'seconds' : today.distance_m !== null ? 'distance_m' : 'reps'
  const a = today[field]
  const b = prev[field]
  if (a === null || b === null || a === b) return { text: a !== null && a === b ? '=' : null, tone: 'neutral' }
  const unit = field === 'seconds' ? t('strength.units.s') : field === 'distance_m' ? t('strength.units.m') : t('strength.units.reps')
  return { text: `${a > b ? '▲' : '▼'} ${num(Math.abs(a - b))} ${unit}`, tone: a > b ? 'better' : 'neutral' }
}

const rows = computed<CompareRow[]>(() =>
  props.payload.exercises.map((ex: SessionExercise) => {
    // a warm-up never leads: a movement with only warm-ups logged has nothing to show yet
    const top = leading(ex.top_set, ex.sets, ex.metric)
    const before = ex.previous ? leading(ex.previous.top_set, ex.previous.sets, ex.metric) : null
    const c = change(top, before)
    return {
      key: ex.client_id ?? String(ex.id),
      name: liftName(ex),
      today: top ? words.prevText(top, ex.metric) : null,
      prev: before ? words.prevText(before, ex.metric) : null,
      change: c.text,
      tone: c.tone,
      dim: !top,
    }
  }),
)
const lastDate = computed(() => {
  const dates = props.payload.exercises.map((e) => e.previous?.local_date).filter((d): d is string => !!d)
  return dates.length ? liftDate(dates.sort().at(-1)) : null
})
const columns = computed<TableColumn<CompareRow>[]>(() => [
  { key: 'name', label: t('strength.aside.exercise'), title: true },
  { key: 'today', label: t('strength.aside.today'), num: true },
  { key: 'prev', label: t('strength.aside.previous'), num: true, variant: 'previous' },
  { key: 'change', label: t('strength.aside.change'), num: true, tone: (r) => r.tone },
])

const muscles = computed(() => props.payload.muscles)
const bars = computed(() => {
  const m = muscles.value
  if (!m) return []
  const top = Math.max(1, ...m.sets.map((s) => s.sets))
  return m.sets.map((s) => ({ key: s.muscle, label: words.muscleLabel(s.muscle), value: s.sets / top, text: num(s.sets, Number.isInteger(s.sets) ? 0 : 1) }))
})
const muscleNote = computed(() => {
  const m = muscles.value
  if (!m) return ''
  const parts = [t('strength.aside.counting')]
  if (m.primary.length) parts.push(t('strength.aside.primary', { list: m.primary.map(words.muscle).join(', ') }))
  if (m.secondary.length) parts.push(t('strength.aside.secondary', { list: m.secondary.map(words.muscle).join(', ') }))
  return parts.join(' ')
})
</script>

<template>
  <MpCard v-if="rows.length" :title="t('strength.aside.compareTitle')" :window="lastDate ?? undefined" icon="duotone-arrows-left-right" tone="strength">
    <MpTable :columns="columns" :rows="rows" :row-key="(r) => r.key" :row-state="(r) => (r.dim ? 'dim' : undefined)" density="compact" />
    <MpCardNote>{{ t('strength.aside.compareNote') }}</MpCardNote>
  </MpCard>
  <MpCard v-if="muscles && bars.length" :title="t('strength.aside.musclesTitle')" :window="t('strength.aside.thisSession')" icon="duotone-chart-bar-horizontal" tone="strength">
    <MpBars :rows="bars" :label="t('strength.aside.musclesTitle')" tone="strength" wide-labels />
    <MpCardNote>{{ muscleNote }}</MpCardNote>
    <MpCardNote v-if="muscles.partial">{{ t('strength.aside.partial') }}</MpCardNote>
    <MpCardNote v-if="muscles.untagged.length">{{ t('strength.aside.untagged', { list: muscles.untagged.join(', ') }) }}</MpCardNote>
  </MpCard>
</template>
