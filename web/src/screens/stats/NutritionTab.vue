<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNutritionStatsQuery, type NutritionStatsPayload, type StatsWeek } from '../../api/nutrition'
import {
  MpButton,
  MpCard,
  MpCardNote,
  MpChart,
  MpChartAverages,
  MpEmpty,
  MpKpi,
  MpKpiGrid,
  MpMacro,
  MpMacroList,
  MpRange,
  MpSegmented,
  MpSkeleton,
  MpSpinner,
  MpTable,
  type TableColumn,
  type Tone,
} from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { date, dateLong, grams, kcal, kg, num, signed } from '../../lib/format'
import { PageAnalytics } from '../../layouts/templates'
import { DESKTOP, useMedia } from '../training/useMedia'
import StatsInfo from './StatsInfo.vue'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import { WINDOWS, useViewParam, useWindowWords, windowRange, type InfoContent, type StatsWindow } from './stats'

/**
 * Statistics -> Nutrition (`/stats/nutrition?range=&bucket=`; NutritionStatsPayload):
 * kcal against the goal by day or by week, what the window was made of
 * (macro shares against the goal's), and the weight with its 7-day mean - over the same window
 * presets as the other tabs. Only whole days count: an unlogged day is a gap (never 0), a day with a
 * meal still waiting is a floor drawn hatched and left out of every mean, and every average says how
 * many days are behind it. Over the goal is the same hue hatched, never red; the balance in kg is a
 * convention (7,700 kcal per kg), said so behind the "i".
 */
const { t } = useI18n()
const desktop = useMedia(DESKTOP)
const windows = useWindowWords()

const range = useViewParam<StatsWindow>('range', WINDOWS, () => '4w')
const bucket = useViewParam('bucket', ['day', 'week'] as const, () => (range.value === '4w' ? 'day' : 'week'))

const query = useNutritionStatsQuery(() => ({ range: range.value }))
const data = computed<NutritionStatsPayload | undefined>(() => query.data.value)
const loading = computed(() => query.isPending.value)
const refreshing = computed(() => query.isPlaceholderData.value && query.isFetching.value)

const days = (n: number) => t('nutrition.stats.days', { n: num(n) }, n)
const bal = computed(() => data.value?.balance)
const compared = computed(() => bal.value?.days_compared ?? 0)

const windowText = computed(() => {
  const p = data.value
  if (!p) return windows.long(range.value)
  return `${windowRange(p.window.start, p.window.end)} · ${t('nutrition.stats.wholeDays', { n: num(compared.value), of: num(p.window.days) }, compared.value)}`
})

/** nothing logged in the window (or the window is before the first meal) */
const empty = computed(() => !!data.value && (data.value.window_unavailable || data.value.balance.days_logged === 0))

/* ---- KPIs ------------------------------------------------------------------------------------ */
const kpis = computed(() => {
  const b = bal.value
  const w = data.value?.weight
  const out: Array<{ key: string; label: string; value: string | null; unit?: string; tone: Tone; sub?: string }> = []
  out.push({
    key: 'intake',
    label: t('nutrition.stats.kpi.intake'),
    value: b?.mean_intake_kcal == null ? null : kcal(b.mean_intake_kcal),
    unit: 'kcal',
    tone: 'kcal',
    sub: b ? t('nutrition.stats.kpi.intakeSub', { n: num(b.days_compared), of: num(b.days) }, b.days_compared) : undefined,
  })
  let goalSub: string | undefined
  if (b?.target_range_source === 'athlete') goalSub = t('nutrition.stats.kpi.goalOwn')
  else if (b && b.target_low_kcal !== null && b.target_high_kcal !== null && b.target_low_kcal !== b.target_high_kcal && b.days_compared > 0)
    goalSub = t('nutrition.stats.kpi.goalRange', { low: kcal(b.target_low_kcal / b.days_compared), high: kcal(b.target_high_kcal / b.days_compared) })
  else if (b?.target_range_source) goalSub = t('nutrition.stats.kpi.goalEstimate')
  out.push({ key: 'goal', label: t('nutrition.stats.kpi.goal'), value: b?.mean_target_kcal == null ? null : kcal(b.mean_target_kcal), unit: 'kcal', tone: 'kcal', sub: goalSub })
  let balanceSub: string | undefined
  if (b?.mass_equivalent_kg != null) balanceSub = t('nutrition.stats.kpi.balanceSub', { kg: signed(b.mass_equivalent_kg, 1) })
  out.push({ key: 'balance', label: t('nutrition.stats.kpi.balance'), value: b?.balance_kcal == null ? null : signed(b.balance_kcal), unit: 'kcal', tone: 'fatigue', sub: balanceSub })
  let weightSub: string | undefined
  if (w?.last && w.change_kg !== null && w.first) weightSub = t('nutrition.stats.kpi.weightChange', { kg: signed(w.change_kg, 1), date: date(w.first.date) })
  else if (w && w.n === 0) weightSub = t('nutrition.stats.kpi.noWeight')
  out.push({ key: 'weight', label: t('nutrition.stats.kpi.weight'), value: w?.last ? kg(w.last.kg) : null, unit: 'kg', tone: 'weight', sub: weightSub })
  return out
})

/* ---- kcal against the goal ------------------------------------------------------------------ */
const bucketOptions = computed(() => (['day', 'week'] as const).map((b) => ({ value: b, label: t(`nutrition.stats.bucket.${b}`) })))
const weekTitle = (w: StatsWeek) => t('nutrition.stats.weekOf', { date: dateLong(w.start) })

const kcalData = computed(() => {
  const p = data.value
  if (!p) return undefined
  if (bucket.value === 'week') {
    return {
      labels: p.weeks.map((w) => date(w.start)),
      titles: p.weeks.map(weekTitle),
      kcal: p.weeks.map((w) => w.kcal_mean),
      goal: p.weeks.map((w) => w.goal_mean),
      tips: p.weeks.map((w) => [
        { label: t('nutrition.stats.tip.wholeDays'), value: t('nutrition.stats.tip.of', { n: num(w.days_complete), of: num(w.days) }) },
        ...(w.days_logged > w.days_complete ? [{ label: t('nutrition.stats.tip.leftOut'), value: num(w.days_logged - w.days_complete) }] : []),
      ]),
    }
  }
  return {
    dates: p.days.map((d) => d.date),
    kcal: p.days.map((d) => (d.logged ? d.kcal : null)),
    goal: p.days.map((d) => d.goal_kcal),
    floor: p.days.map((d) => d.logged && !d.complete),
    tips: p.days.map((d) => (d.in_progress ? [{ label: t('nutrition.stats.tip.today'), value: t('nutrition.stats.tip.inProgress') }] : [])),
  }
})
const kcalOpts = computed<ChartOptions>(() => ({
  tone: 'kcal',
  window: windows.long(range.value),
  empty: t('nutrition.stats.emptyChart'),
  labels: bucket.value === 'week' ? 'auto' : undefined,
}))
const overDays = computed(() => (data.value?.days ?? []).filter((d) => d.complete && d.kcal !== null && d.goal_kcal !== null && d.kcal > d.goal_kcal).length)
const averages = computed(() => {
  const b = bal.value
  if (!b) return []
  return [
    { label: t('nutrition.stats.avg.intake', { n: num(b.days_compared) }, b.days_compared), value: b.mean_intake_kcal == null ? null : kcal(b.mean_intake_kcal), unit: 'kcal', tone: 'kcal' as Tone },
    { label: t('nutrition.stats.avg.goal'), value: b.mean_target_kcal == null ? null : kcal(b.mean_target_kcal), unit: 'kcal' },
    { label: t('nutrition.stats.avg.over'), value: b.days_compared ? num(overDays.value) : null, unit: t('nutrition.stats.avg.of', { n: num(b.days_compared) }) },
  ]
})

/* ---- macros ---------------------------------------------------------------------------------- */
const MACRO_ROWS = [
  { key: 'protein_g', pct: 'protein', tone: 'protein', label: 'protein' },
  { key: 'carb_g', pct: 'carb', tone: 'carbs', label: 'carbs' },
  { key: 'fat_g', pct: 'fat', tone: 'fat', label: 'fat' },
] as const
const stated = computed(() => data.value?.macro_shares.stated)
const donut = computed(() => {
  const s = stated.value
  if (!s || !s.days) return undefined
  const per = (v: number | null) => (v === null ? null : v / s.days)
  return { protein: per(s.intake.protein_g), carbs: per(s.intake.carb_g), fat: per(s.intake.fat_g), kcal: s.kcal === null ? null : s.kcal / s.days, goal: bal.value?.mean_target_kcal ?? undefined }
})
const macroRows = computed(() => {
  const s = stated.value
  if (!s || !s.days) return []
  return MACRO_ROWS.map((m) => {
    const got = s.intake[m.key] === null ? null : (s.intake[m.key] as number) / s.days
    const goal = s.target[m.key] === null ? null : (s.target[m.key] as number) / s.days
    const share = s.intake.percent?.[m.pct]
    const aim = s.target.percent?.[m.pct]
    const note = [share !== undefined ? t('nutrition.stats.macros.share', { pct: num(share) }) : null, aim !== undefined ? t('nutrition.stats.macros.aim', { pct: num(aim) }) : null].filter(Boolean).join(' · ')
    return {
      key: m.key,
      tone: m.tone,
      label: t(`nutrition.stats.macros.${m.label}`),
      value: got === null ? null : grams(got),
      goal: goal === null ? ' g' : `/ ${grams(goal)} g`,
      progress: got !== null && goal ? got / goal : 0,
      over: got !== null && goal !== null && got > goal,
      note: note || undefined,
    }
  })
})
const macroWindow = computed(() => (stated.value ? t('nutrition.stats.macros.window', { n: num(stated.value.days) }, stated.value.days) : ''))

/* ---- weight ---------------------------------------------------------------------------------- */
const weight = computed(() => data.value?.weight)
const weightData = computed(() => {
  const w = weight.value
  if (!w) return undefined
  const byDate = new Map(w.points.map((p) => [p.date, p.kg]))
  return {
    dates: w.rolling.map((r) => r.date),
    weight: w.rolling.map((r) => byDate.get(r.date) ?? null),
    avg7: w.rolling.map((r) => r.kg),
  }
})
const weightAverages = computed(() => {
  const w = weight.value
  if (!w || !w.n) return []
  return [
    { label: t('nutrition.stats.weight.last'), value: w.last ? kg(w.last.kg) : null, unit: 'kg', tone: 'weight' as Tone },
    { label: t('nutrition.stats.weight.change'), value: w.change_kg === null ? null : signed(w.change_kg, 1), unit: 'kg' },
    { label: t('nutrition.stats.weight.n'), value: num(w.n) },
  ]
})

/* ---- weeks: kcal beside the weight ----------------------------------------------------------- */
/** a type alias (not the interface), so the table's row constraint holds */
type WeekRow = { [K in keyof StatsWeek]: StatsWeek[K] }
const weekColumns = computed<TableColumn<WeekRow>[]>(() => [
  { key: 'start', label: t('nutrition.stats.weeks.week'), title: true, format: (w) => date(w.start), sub: (w) => (w.partial ? t('nutrition.stats.weeks.partial') : undefined) },
  { key: 'kcal', label: t('nutrition.stats.weeks.kcal'), num: true, format: (w) => (w.kcal_mean === null ? null : kcal(w.kcal_mean)), sub: (w) => (w.goal_mean === null ? undefined : t('nutrition.stats.weeks.goal', { kcal: kcal(w.goal_mean) })) },
  { key: 'days', label: t('nutrition.stats.weeks.days'), num: true, format: (w) => `${num(w.days_complete)}/${num(w.days)}` },
  { key: 'weight', label: t('nutrition.stats.weeks.weight'), num: true, unit: 'kg', format: (w) => (w.weight_mean_kg === null ? null : kg(w.weight_mean_kg)) },
])
const weekRows = computed<WeekRow[]>(() => [...(data.value?.weeks ?? [])].reverse())

/* ---- what the payload does not know ------------------------------------------------------------ */
const notes = computed(() => {
  const p = data.value
  if (!p) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  if (p.window.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: p.window.unreadable.join(', ') }), tone: 'watch' })
  if (p.window.clamped_to_first_meal && p.window.first_meal) out.push({ key: 'clamped', text: t('nutrition.stats.clamped', { date: dateLong(p.window.first_meal) }) })
  const b = p.balance
  const left = b.days_not_logged + b.days_partial
  if (left > 0 && !empty.value) out.push({ key: 'left', text: t('nutrition.stats.leftOut', { n: num(b.days_not_logged), p: num(b.days_partial) }) })
  return out
})

/* ---- the "i" --------------------------------------------------------------------------------- */
const infoOpen = ref(false)
const infoKind = ref<'kcal' | 'balance' | 'macros' | 'weight'>('kcal')
function openInfo(kind: 'kcal' | 'balance' | 'macros' | 'weight'): void {
  infoKind.value = kind
  infoOpen.value = true
}
const infoContent = computed<InfoContent | null>(() => {
  const p = data.value
  if (!p) return null
  const kind = infoKind.value
  const caveats: string[] = []
  for (const c of p.caveats) {
    if (kind === 'weight' && c !== 'few_weights') continue
    if (kind !== 'weight' && c === 'few_weights') continue
    if (kind !== 'balance' && c === 'kcal_per_kg_is_a_convention') continue
    caveats.push(t(`nutrition.stats.caveat.${c}`))
  }
  if (kind === 'macros' && stated.value?.days_left_out) caveats.push(t('nutrition.stats.macros.leftOut', { n: num(stated.value.days_left_out) }, stated.value.days_left_out))
  if (kind === 'macros' && p.macro_shares.intake.ethanol_g) caveats.push(t('nutrition.stats.macros.alcohol', { g: grams(p.macro_shares.intake.ethanol_g) }))
  const icon = kind === 'weight' ? 'duotone-scales' : kind === 'macros' ? 'duotone-chart-pie-slice' : kind === 'balance' ? 'duotone-scales' : 'duotone-chart-bar'
  const tone: Tone = kind === 'weight' ? 'weight' : kind === 'macros' ? 'protein' : 'kcal'
  return {
    term: t(`nutrition.stats.info.${kind}.term`),
    def: t(`nutrition.stats.info.${kind}.def`),
    icon,
    tone,
    how: t(`nutrition.stats.info.${kind}.how`, { kcal: num(p.balance.kcal_per_kg) }),
    caveats,
  }
})
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="kcal" :heading="t('screens.stats.nutrition')" :window="windowText" wide>
    <template #header-actions>
      <MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" />
    </template>
    <template #tabs><StatsTabs current="nutrition" /></template>
    <template #filters>
      <div class="lg:hidden"><MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" /></div>
      <StatsNotes :notes="notes" />
    </template>

    <template #kpis>
      <MpKpiGrid v-if="!empty && !(query.isError.value && !data)" :cols="4">
        <MpKpi v-for="k in kpis" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :sub="k.sub" :loading="loading" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpEmpty v-if="query.isError.value && !data" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="empty" variant="card" tone="kcal" icon="duotone-bowl-food" :title="t('nutrition.stats.empty.title')" :text="t('nutrition.stats.empty.text')">
        <template #actions>
          <MpButton v-if="range !== '1y'" variant="secondary" icon="regular-arrows-horizontal" @click="range = '1y'">{{ t('screens.stats.wider') }}</MpButton>
          <MpButton variant="ghost" icon="regular-notebook" :to="{ name: 'nutrition' }">{{ t('nutrition.stats.empty.toDiary') }}</MpButton>
        </template>
      </MpEmpty>
      <MpCard v-else tone="kcal" icon="duotone-chart-bar" :title="t('nutrition.stats.kcal.title')" :window="windows.long(range)" :info="t('nutrition.stats.kcal.info')" @info="openInfo('kcal')">
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <div class="flex flex-col gap-4 min-w-0">
          <MpChart preset="kcalVsGoal" :data="kcalData" :opts="kcalOpts" :h="desktop ? 'lg' : 'md'" :label="t('nutrition.stats.kcal.title')">
            <template #head><MpChartAverages :items="averages" /></template>
          </MpChart>
          <div class="flex"><MpSegmented v-model="bucket" :label="t('nutrition.stats.bucket.label')" :options="bucketOptions" size="sm" /></div>
        </div>
      </MpCard>
    </template>

    <template v-if="loading">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <template v-else-if="data && !empty">
      <MpCard tone="protein" icon="duotone-chart-pie-slice" :title="t('nutrition.stats.macros.title')" :window="macroWindow" :info="t('nutrition.stats.macros.info')" @info="openInfo('macros')">
        <template v-if="donut">
          <MpChart preset="macroDonut" :data="donut" :opts="{ window: macroWindow, legend: false }" h="md" :label="t('nutrition.stats.macros.title')" />
          <MpMacroList>
            <MpMacro v-for="m in macroRows" :key="m.key" :tone="m.tone" :label="m.label" :value="m.value" :goal="m.goal" :progress="m.progress" :over="m.over" :note="m.note" />
          </MpMacroList>
          <MpCardNote v-if="stated && stated.days_left_out">{{ t('nutrition.stats.macros.leftOut', { n: num(stated.days_left_out) }, stated.days_left_out) }}</MpCardNote>
        </template>
        <MpEmpty v-else size="sm" icon="duotone-chart-pie-slice" tone="protein" :title="t('nutrition.stats.macros.empty')" />
      </MpCard>

      <MpCard tone="weight" icon="duotone-scales" :title="t('nutrition.stats.weight.title')" :window="windows.long(range)" :info="t('nutrition.stats.weight.info')" @info="openInfo('weight')">
        <MpChart preset="weightTrend" :data="weightData" :opts="{ connect: false, window: windows.long(range) }" h="md" :label="t('nutrition.stats.weight.title')" :empty="weight && !weight.n ? t('nutrition.stats.weight.empty') : undefined">
          <template #head><MpChartAverages :items="weightAverages" /></template>
        </MpChart>
      </MpCard>

      <MpCard tone="kcal" icon="duotone-scales" :title="t('nutrition.stats.balance.title')" :window="days(bal?.days_compared ?? 0)" :info="t('nutrition.stats.balance.info')" @info="openInfo('balance')">
        <MpTable :columns="weekColumns" :rows="weekRows" :row-key="(w) => w.start" density="compact" />
        <MpCardNote>{{ t('nutrition.stats.balance.note') }}</MpCardNote>
      </MpCard>
    </template>
  </PageAnalytics>

  <StatsInfo v-model:open="infoOpen" :content="infoContent" />
</template>
