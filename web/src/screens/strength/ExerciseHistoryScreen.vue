<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { useExerciseHistoryQuery, useMaxesQuery, type ExerciseHistoryPayload, type HistoryRow, type Movement } from '../../api/strength'
import { MpButton, MpCard, MpCardNote, MpChart, MpChartAverages, MpEmpty, MpKpi, MpKpiGrid, MpList, MpRow, MpSkeleton, MpTable, MpTopbarButton, type TableColumn } from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { dateWeekday, isoDay, num, pct } from '../../lib/format'
import { PageDetail } from '../../layouts/templates'
import MaxCard from './MaxCard.vue'
import MaxSheet from './MaxSheet.vue'
import { liftAlt, liftDate, liftKg, liftName, useStrengthWords } from './strength'

/**
 * `/snaga/vezba/:id` (a book entry) - one movement over time: the
 * heaviest working set of every session as a line, its reps over each point, the one-rep max on
 * file and the heavy-set threshold as reference lines (only from a single - never an estimate);
 * then the actual sets of each session as rows, newest first ("3 × 5 × 80 kg", never one blended
 * number), paged; beside it the max card with the percentage table, the heaviest weight at each
 * rep count, and "Upiši testirani maksimum".
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const words = useStrengthWords()
const today = isoDay(new Date())

const PAGE = 10
const limit = ref(PAGE)
watch(
  () => props.id,
  () => (limit.value = PAGE),
)
const query = useExerciseHistoryQuery(() => props.id, () => ({ offset: 0, limit: limit.value }))
// a longer page keeps the rows on screen while it loads (same movement, more of it)
const last = ref<ExerciseHistoryPayload | null>(null)
watch(
  () => query.data.value,
  (d) => {
    if (d) last.value = d
  },
)
watch(
  () => props.id,
  () => (last.value = null),
)
const payload = computed(() => query.data.value ?? (last.value && String(last.value.exercise.user_exercise_id) === props.id ? last.value : undefined))
const notFound = computed(() => query.isError.value && toApiError(query.error.value).status === 404)
const maxes = useMaxesQuery()

const ex = computed(() => payload.value?.exercise ?? null)
const title = computed(() => (ex.value ? liftName(ex.value) : t('strength.exercise.title')))
const sub = computed(() => (ex.value ? (liftAlt(ex.value) ?? undefined) : undefined))
const unit = computed(() => payload.value?.plot.unit ?? null)
const unitText = (u: string | null) => (u === 'kg' ? t('strength.units.kg') : u === 's' ? t('strength.units.s') : u === 'm' ? t('strength.units.m') : t('strength.units.reps'))
const fmtValue = (v: number) => (unit.value === 'kg' ? liftKg(v) : num(v, Number.isInteger(v) ? 0 : 1))

// ------------------------------------------------------------------ headline
const kpis = computed(() => {
  const p = payload.value
  if (!p) return []
  const lastRow = p.sessions[0]
  const lastTop = lastRow?.top_set ?? null
  const lastWeighed = !!lastTop && lastTop.weight_kg !== null && lastTop.reps !== null
  const best = p.plot.best
  return [
    {
      key: 'last',
      label: t('strength.history.kpi.last'),
      value: lastTop ? (lastWeighed ? `${lastTop.per_side ? `${num(lastTop.reps)}/${num(lastTop.reps)}` : num(lastTop.reps)} × ${liftKg(lastTop.weight_kg)}` : words.setText(lastTop)) : null,
      unit: lastWeighed ? t('strength.units.kg') : undefined,
      sub: lastRow?.local_date ? `${liftDate(lastRow.local_date, today)}${lastRow.days_ago !== null ? ` · ${lastRow.days_ago <= 0 ? t('strength.max.today') : t('strength.max.daysAgo', { n: lastRow.days_ago }, lastRow.days_ago)}` : ''}` : undefined,
    },
    {
      key: 'best',
      label: unit.value === 'kg' ? t('strength.history.kpi.heaviest') : t(`strength.history.kpi.best_${unit.value ?? 'reps'}`),
      value: best ? fmtValue(best.value) : null,
      unit: best ? unitText(unit.value) : undefined,
      sub: best ? [best.reps !== null && unit.value === 'kg' ? `× ${num(best.reps)}` : null, liftDate(best.local_date, today)].filter(Boolean).join(' · ') : undefined,
    },
    {
      key: 'sessions',
      label: t('strength.history.kpi.sessions'),
      value: num(p.totals.sessions),
      sub: p.totals.first_date ? t('strength.history.kpi.since', { date: liftDate(p.totals.first_date, today) }) : undefined,
    },
    {
      key: 'sets',
      label: t('strength.history.kpi.sets'),
      value: num(p.totals.working_sets),
      sub: t('strength.history.kpi.working'),
    },
  ]
})

// ------------------------------------------------------------------ the chart
const chartData = computed(() => {
  const p = payload.value
  if (!p || !p.plot.unit) return undefined
  const top = p.series.top
  const lines: Array<{ value: number; label: string; strong?: boolean }> = []
  if (p.plot.one_rm_kg !== null) lines.push({ value: p.plot.one_rm_kg, label: t('strength.history.chart.oneRm', { kg: liftKg(p.plot.one_rm_kg) }), strong: true })
  if (p.plot.heavy_kg !== null) lines.push({ value: p.plot.heavy_kg, label: t('strength.history.chart.heavy', { pct: pct((p.card?.heavy?.pct ?? 80) / 100, 0), kg: liftKg(p.plot.heavy_kg) }) })
  return {
    dates: top.map((x) => x.local_date),
    titles: top.map((x) => (x.local_date ? dateWeekday(x.local_date) : '')),
    y: top.map((x) => x.value),
    reps: p.plot.unit === 'kg' ? top.map((x) => x.reps) : [],
    lines,
    tips: top.map((x) => (x.value === null ? [] : [{ label: t('strength.history.chart.set'), value: words.setText({ reps: x.reps, weight_kg: x.weight_kg, seconds: x.seconds, distance_m: x.distance_m, per_side: x.per_side, kind: 'normal' }) }])),
  }
})
const chartOpts = computed<ChartOptions>(() => ({
  tone: 'strength',
  name: t('strength.history.chart.name'),
  unit: unitText(unit.value),
  fmt: fmtValue,
  repsName: t('strength.history.chart.reps'),
  repsFmt: (n: number) => `×${num(n)}`,
  window: t('strength.history.chart.window', { n: payload.value?.series.top.length ?? 0 }, payload.value?.series.top.length ?? 0),
  empty: t('strength.history.chart.empty'),
  axisNote: (min: string) => t('strength.history.chart.axisFrom', { v: min }),
}))
const chartAverages = computed(() => {
  const p = payload.value
  if (!p || !p.series.top.length) return []
  const vals = p.series.top.map((x) => x.value).filter((v): v is number => v !== null)
  const lastV = vals[vals.length - 1]
  const firstV = vals[0]
  return [
    { label: t('strength.history.chart.latest'), value: lastV !== undefined ? fmtValue(lastV) : null, unit: unitText(unit.value), tone: 'strength' as const },
    { label: t('strength.history.chart.first'), value: firstV !== undefined ? fmtValue(firstV) : null, unit: unitText(unit.value) },
  ]
})
const chartNotes = computed(() => {
  const p = payload.value
  if (!p) return []
  const out: string[] = []
  if (p.plot.unplotted_sets) out.push(t('strength.history.unplotted', { n: p.plot.unplotted_sets }, p.plot.unplotted_sets))
  if (p.plot.unit && p.plot.unit !== 'kg') out.push(t(`strength.history.unitNote.${p.plot.unit}`))
  if (p.caveats.some((c) => c.code === 'few_points')) out.push(t('strength.history.fewPoints'))
  return out
})

// ------------------------------------------------------------------ rows of sets
/** the working sets lead ("3 × 5 × 95 kg"); warm-ups, the day and the heaviest set under them */
function rowTitle(r: HistoryRow): string {
  const work = r.groups.filter((g) => g.kind !== 'warmup')
  if (work.length) return work.map(words.groupText).join(', ')
  return r.groups.length ? r.groups.map(words.groupText).join(', ') : t('strength.status.' + (r.status ?? 'pending'))
}
function rowSub(r: HistoryRow): string {
  const parts = [r.local_date ? dateWeekday(r.local_date) : null]
  if (r.days_ago !== null) parts.push(r.days_ago <= 0 ? t('strength.max.today') : t('strength.max.daysAgo', { n: r.days_ago }, r.days_ago))
  const warm = r.groups.filter((g) => g.kind === 'warmup')
  if (warm.length && warm.length < r.groups.length) parts.push(t('strength.history.warmups', { sets: warm.map((g) => words.groupText({ ...g, kind: 'normal' })).join(', ') }))
  return parts.filter(Boolean).join(' · ')
}

// ------------------------------------------------------------------ records
type RecordRow = { key: number; reps: string; kg: string; when: string }
const records = computed<RecordRow[]>(() =>
  [...(payload.value?.records ?? [])].sort((a, b) => a.reps - b.reps).map((r) => ({ key: r.reps, reps: num(r.reps), kg: liftKg(r.weight_kg), when: `${liftDate(r.local_date, today)}${r.tested ? ` · ${t('strength.history.test')}` : ''}` })),
)
const recordCols = computed<TableColumn<RecordRow>[]>(() => [
  { key: 'reps', label: t('strength.history.records.reps'), title: true },
  { key: 'kg', label: t('strength.history.records.kg'), num: true, unit: t('strength.units.kg') },
  { key: 'when', label: t('strength.history.records.when'), num: true, variant: 'muted' },
])

// ------------------------------------------------------------------ a tested max
const testOpen = ref(false)
const movement = computed<Movement | null>(() => {
  const e = ex.value
  return e ? { ...e } : null
})
</script>

<template>
  <PageDetail :title="title" :sub="sub" :back="{ name: 'stats', params: { tab: 'snaga' } }">
    <template v-if="payload" #actions>
      <MpButton class="hidden lg:inline-flex" variant="ghost" size="sm" icon="regular-plus" @click="testOpen = true">{{ t('strength.max.addTest') }}</MpButton>
      <MpTopbarButton class="lg:hidden" icon="regular-trophy" :label="t('strength.max.addTest')" @click="testOpen = true" />
    </template>

    <template #headline>
      <MpKpiGrid v-if="payload" :cols="4">
        <MpKpi v-for="k in kpis" :key="k.key" size="sm" tone="strength" :label="k.label" :value="k.value" :unit="k.unit" :sub="k.sub" />
      </MpKpiGrid>
    </template>

    <template v-if="!payload && query.isPending.value">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <MpEmpty v-else-if="notFound" variant="card" tone="strength" icon="duotone-barbell" :title="t('strength.exercise.notFound.title')" :text="t('strength.exercise.notFound.text')">
      <template #actions><MpButton variant="secondary" :to="{ name: 'stats', params: { tab: 'snaga' } }">{{ t('strength.exercise.notFound.back') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty v-else-if="!payload" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('strength.exercise.error.title')" :text="t('strength.exercise.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('strength.exercise.error.retry') }}</MpButton></template>
    </MpEmpty>

    <template v-else>
      <MpEmpty v-if="!payload.sessions.length" variant="card" tone="strength" icon="duotone-barbell" :title="t('strength.exercise.empty')" :text="t('strength.history.emptyText')" />
      <template v-else>
        <MpCard :title="t('strength.history.chart.title')" :window="chartOpts.window as string" icon="duotone-chart-line-up" tone="strength">
          <MpChart preset="liftTop" :data="chartData" :opts="chartOpts" h="lg" :label="t('strength.history.chart.label', { name: title })">
            <template v-if="chartAverages.length" #head><MpChartAverages :items="chartAverages" /></template>
          </MpChart>
          <MpCardNote v-for="n in chartNotes" :key="n">{{ n }}</MpCardNote>
        </MpCard>

        <MpCard :title="t('strength.history.rowsTitle')" :window="t('strength.history.rowsWindow', { n: payload.total }, payload.total)" icon="duotone-list-plus" tone="strength">
          <MpList variant="separated">
            <MpRow
              v-for="r in payload.sessions"
              :key="r.session_id"
              :title="rowTitle(r)"
              :sub="rowSub(r)"
              :trailing="r.pct_of_max !== null ? pct(r.pct_of_max / 100, 0) : undefined"
              :trailing-sub="r.pct_of_max !== null ? t('strength.history.ofMax') : undefined"
              :to="{ name: 'strength-session', params: { id: String(r.session_id) } }"
            />
          </MpList>
          <template v-if="payload.has_more" #footer>
            <MpButton variant="secondary" icon="bold-caret-down" :loading="query.isFetching.value" @click="limit = Math.min(50, limit + PAGE * 2)">{{ t('strength.history.more') }}</MpButton>
          </template>
        </MpCard>
      </template>
    </template>

    <template v-if="payload" #aside>
      <MaxCard v-if="payload.card" :card="payload.card" :today="maxes.data.value?.today ?? today" :step="maxes.data.value?.rounding.step_kg" open />
      <MpCard v-else :title="t('strength.max.title')" icon="duotone-trophy" tone="strength">
        <MpCardNote>{{ unit === 'kg' ? t('strength.max.noCard') : t('strength.max.noWeight') }}</MpCardNote>
        <template #footer><MpButton variant="secondary" size="sm" icon="regular-plus" @click="testOpen = true">{{ t('strength.max.addTest') }}</MpButton></template>
      </MpCard>
      <MpCard v-if="records.length" :title="t('strength.history.records.title')" icon="duotone-medal" tone="strength">
        <MpTable :columns="recordCols" :rows="records" :row-key="(r) => r.key" density="compact" />
        <MpCardNote>{{ t('strength.history.records.note') }}</MpCardNote>
      </MpCard>
    </template>
  </PageDetail>

  <MaxSheet v-model:open="testOpen" :exercises="movement ? [movement] : []" :fixed="movement" />
</template>
