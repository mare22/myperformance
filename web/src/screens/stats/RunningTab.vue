<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useVolumeQuery, type VolumeBucketRow, type VolumeMetric, type VolumePayload } from '../../api/training'
import {
  MpButton,
  MpCard,
  MpChart,
  MpChartAverages,
  MpChipRow,
  MpEmpty,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpRange,
  MpRow,
  MpSegmented,
  MpSkeleton,
  MpSpinner,
  type DeltaProps,
  type IconName,
  type Tone,
} from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { climb, dateLong, distance, hoursMinutes, num, pace, shareNumbers } from '../../lib/format'
import { isGym, sportIcon, sportName, sportTone } from '../../lib/sport'
import { volumeDelta } from '../../lib/volume'
import { PageAnalytics } from '../../layouts/templates'
import { DESKTOP, useMedia } from '../training/useMedia'
import StatsInfo from './StatsInfo.vue'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import { WINDOWS, bucketLabel, bucketTitle, useFreshnessWords, useViewParam, useWindowWords, windowRange, type InfoContent, type StatsWindow } from './stats'

/**
 * Statistika -> Trčanje (`/statistika/trcanje`, theme tpl-statistika): volume over a window, by
 * week or month, against the period before or the same days a year earlier; totals and averages
 * that follow the window; the split by sport. One request (`stats/volume`); the view is the URL
 * (`range`, `bucket`, `compare`, `metric`, `sport`). Sums leave unmeasured sessions out and say how
 * many; a bucket before the first activity is a gap, a week without running a real zero.
 */
const { t, te } = useI18n()
const desktop = useMedia(DESKTOP)
const windows = useWindowWords()
const freshnessWords = useFreshnessWords()

const METRICS = ['distance', 'time', 'climb', 'load'] as const
type Metric = (typeof METRICS)[number]
const SPORTS = ['runs', 'foot', 'all'] as const
type Sport = (typeof SPORTS)[number]

const range = useViewParam<StatsWindow>('range', WINDOWS, () => '12w')
const bucket = useViewParam('bucket', ['week', 'month'] as const, () => (range.value === '6m' || range.value === '1y' ? 'month' : 'week'))
const compare = useViewParam('compare', ['prior', 'last_year', 'none'] as const, () => 'prior')
const metric = useViewParam<Metric>('metric', METRICS, () => 'distance')
const sport = useViewParam<Sport>('sport', SPORTS, () => 'runs')

const query = useVolumeQuery(() => ({ range: range.value, bucket: bucket.value, compare: compare.value, sport: sport.value }))
const data = computed<VolumePayload | undefined>(() => query.data.value)
const loading = computed(() => query.isPending.value)
const refreshing = computed(() => query.isPlaceholderData.value && query.isFetching.value)

/* ---- one measure: its key in the payload, its tone, how it reads ---------------------------- */
interface MetricSpec {
  key: VolumeMetric
  tone: Tone
  icon: IconName
  unit: string
  /** SI -> the chart's number (km, hours, m, load) */
  chart: (v: number) => number
  /** SI -> text (no unit) */
  text: (v: number | null | undefined) => string
  /** the chart's number -> text, for the tooltip */
  chartText: (v: number) => string
}
const SPEC: Record<Metric, MetricSpec> = {
  distance: { key: 'distance_m', tone: 'volume', icon: 'duotone-path', unit: 'km', chart: (m) => m / 1000, text: (m) => distance(m, 1), chartText: (km) => num(km, 1) },
  time: { key: 'moving_time_s', tone: 'time', icon: 'duotone-timer', unit: 'h', chart: (s) => s / 3600, text: (s) => hoursMinutes(s), chartText: (h) => hoursMinutes(h * 3600) },
  climb: { key: 'elevation_gain_m', tone: 'climb', icon: 'duotone-mountains', unit: 'm', chart: (m) => m, text: (m) => climb(m), chartText: (m) => num(m, 0) },
  load: { key: 'load', tone: 'fatigue', icon: 'duotone-lightning', unit: '', chart: (v) => v, text: (v) => num(v, 0), chartText: (v) => num(v, 0) },
}
const spec = computed(() => SPEC[metric.value])
const unit = (m: Metric) => SPEC[m].unit

const metricOptions = computed(() => METRICS.map((m) => ({ value: m, label: t(`screens.stats.runningTab.metrics.${m}`) })))
const bucketOptions = computed(() => (['week', 'month'] as const).map((b) => ({ value: b, label: t(`screens.stats.runningTab.buckets.${b}`) })))
const compareOptions = computed(() => (['prior', 'last_year', 'none'] as const).map((c) => ({ value: c, label: t(`screens.stats.runningTab.compare.${c}`) })))
const sportOptions = computed(() => SPORTS.map((s) => ({ value: s, label: t(`screens.stats.runningTab.sports.${s}`) })))

/* ---- the window and its baseline in words ------------------------------------------------------ */
const sessionsText = (n: number) => t('screens.stats.sessions', { n: num(n) }, n)
const windowText = computed(() => {
  const p = data.value
  if (!p) return windows.long(range.value)
  return `${windowRange(p.filters.start, p.filters.end)} · ${sessionsText(p.totals.activities)}`
})
/** What every delta on this tab is measured against ("od prethodnih 12 nedelja"). */
const base = computed(() => {
  const mode = data.value?.compare.mode ?? compare.value
  if (mode === 'prior') return t(`screens.stats.windows.${range.value}.prior`)
  if (mode === 'last_year') return t('screens.stats.runningTab.base.lastYear')
  return t('screens.stats.runningTab.base.twoYears')
})
const comparing = computed(() => !!data.value && data.value.compare.mode !== 'none' && !data.value.compare.previous_unavailable && !!data.value.compare.previous)
/** Volume is described, never judged: the direction is the payload's (lib/volume.ts, the feed's rule too). */
const delta = (key: string, format: (v: number) => string): DeltaProps | undefined =>
  comparing.value ? volumeDelta(data.value?.compare.delta?.[key], format, base.value) : undefined

/* ---- KPIs: the window's totals ---------------------------------------------------------------- */
const kpis = computed(() => {
  const tt = data.value?.totals
  const missing = (key: VolumeMetric) => (tt && tt.missing[key] > 0 ? t('screens.stats.runningTab.unmeasured', { n: num(tt.missing[key]) }, tt.missing[key]) : undefined)
  return [
    { key: 'distance', label: t('screens.stats.runningTab.kpi.distance'), tone: 'volume' as Tone, value: tt ? distance(tt.distance_m, 1) : null, unit: 'km', delta: delta('distance_m', (v) => distance(v, 1)), sub: missing('distance_m') },
    { key: 'time', label: t('screens.stats.runningTab.kpi.time'), tone: 'time' as Tone, value: tt ? hoursMinutes(tt.moving_time_s) : null, unit: 'h', delta: delta('moving_time_s', hoursMinutes), sub: missing('moving_time_s') },
    { key: 'climb', label: t('screens.stats.runningTab.kpi.climb'), tone: 'climb' as Tone, value: tt ? climb(tt.elevation_gain_m) : null, unit: 'm', delta: delta('elevation_gain_m', climb), sub: missing('elevation_gain_m') },
    { key: 'sessions', label: t('screens.stats.runningTab.kpi.sessions'), tone: 'run' as Tone, value: tt ? num(tt.activities) : null, unit: undefined, delta: delta('activities', (v) => num(v)), sub: undefined },
  ]
})

/* ---- the hero chart ------------------------------------------------------------------------------ */
const kind = computed(() => data.value?.volume.bucket ?? bucket.value)
const buckets = computed<VolumeBucketRow[]>(() => data.value?.volume.buckets ?? [])
const current = computed(() => buckets.value.findIndex((b) => b.partial))
const valueOf = (v: number | null | undefined) => (typeof v === 'number' && Number.isFinite(v) ? spec.value.chart(v) : null)

function title(b: VolumeBucketRow): string {
  const parts = [bucketTitle(kind.value, b.start, (d) => t('screens.stats.runningTab.weekOf', { date: d }))]
  if (b.unavailable === 'before_first_activity') parts.push(t('screens.stats.runningTab.beforeData'))
  else if (b.partial) parts.push(t('screens.stats.runningTab.stillRunning'))
  else if (b.clipped && b.days) parts.push(t('screens.stats.runningTab.clipped', { range: windowRange(b.days[0], b.days[1]) }))
  return parts.join(' · ')
}
const chartData = computed(() => {
  const p = data.value
  if (!p) return undefined
  const key = spec.value.key
  const withPrev = comparing.value
  return {
    current: current.value,
    weeks: buckets.value.map((b) => ({
      label: bucketLabel(kind.value, b.start),
      title: title(b),
      value: valueOf(b.values[key]),
      prev: withPrev ? valueOf(b.previous?.values[key]) : undefined,
      faint: b.clipped && !b.partial,
    })),
    tips: buckets.value.map((b) => {
      const rows: Array<{ label: string; value: string | null }> = [{ label: t('screens.stats.runningTab.tip.sessions'), value: b.sessions === null ? null : num(b.sessions) }]
      if (b.missing[key] > 0) rows.push({ label: t('screens.stats.runningTab.tip.unmeasured'), value: num(b.missing[key]) })
      return rows
    }),
  }
})
const chartOpts = computed<ChartOptions>(() => ({
  tone: spec.value.tone,
  unit: unit(metric.value),
  fmt: spec.value.chartText,
  short: (v: number) => num(v, 0),
  name: t(`screens.stats.runningTab.metrics.${metric.value}`),
  currentName: t(`screens.stats.runningTab.current.${kind.value === 'month' ? 'month' : 'week'}`),
  prevName: t(`screens.stats.runningTab.compare.${data.value?.compare.mode ?? compare.value}`),
  prevDiffName: t('screens.stats.runningTab.tip.diff'),
  window: windows.long(range.value),
  empty: t('screens.stats.runningTab.emptyChart'),
}))
const heroTitle = computed(() => t(`screens.stats.runningTab.hero.${metric.value}.${kind.value === 'month' ? 'month' : 'week'}`))

/**
 * Averages above the chart, following the window: this bucket so far, per bucket now and before.
 * "Now" and "before" are the same two totals the KPI deltas compare (`totals`, `compare.previous`),
 * each over its own days, so the line above the chart and the delta under a KPI never disagree.
 */
const averages = computed(() => {
  const p = data.value
  if (!p) return []
  const key = spec.value.key
  const per = kind.value === 'month' ? 365.25 / 12 : 7
  const avg = (total: number | null | undefined, days: number) => (typeof total === 'number' && days > 0 ? spec.value.text(total / (days / per)) : null)
  const out: Array<{ label: string; value: string | null; unit?: string; tone?: Tone }> = []
  const cur = current.value >= 0 ? buckets.value[current.value] : undefined
  if (cur) out.push({ label: t(`screens.stats.runningTab.current.${kind.value === 'month' ? 'month' : 'week'}`), value: spec.value.text(cur.values[key]), unit: unit(metric.value), tone: spec.value.tone })
  out.push({ label: t(`screens.stats.runningTab.avg.${kind.value === 'month' ? 'month' : 'week'}`), value: avg(p.totals[key], p.totals.days), unit: unit(metric.value) })
  const before = comparing.value ? p.compare.previous : null
  if (before) {
    out.push({ label: t(`screens.stats.runningTab.avgBefore.${p.compare.mode}`), value: avg(before[key], before.days), unit: unit(metric.value) })
  }
  return out
})

/* ---- by sport ----------------------------------------------------------------------------------- */
const bySport = computed(() => {
  const p = data.value
  if (!p) return []
  const key = spec.value.key
  // a gym session has no distance or climb: blank (left out), not a dash
  const rows = p.by_sport.filter((s) => !(isGym(s.sport_type) && (metric.value === 'distance' || metric.value === 'climb') && s[key] === null))
  // shares of time over every sport, rounded together so they add up to 100 (lib/format shareNumbers)
  const shareNums = shareNumbers(p.by_sport.map((s) => (s.share_of_time_pct === null ? null : s.share_of_time_pct / 100)))
  const shareText = new Map(p.by_sport.map((s, i) => [s.sport_type, shareNums[i]]))
  return rows
    .slice()
    .sort((a, b) => (b[key] ?? -1) - (a[key] ?? -1))
    .map((s) => ({
      key: s.sport_type,
      title: sportName(t, te, s.sport_type),
      sub: [sessionsText(s.sessions), s.share_of_time_pct === null ? null : t('screens.stats.runningTab.bySport.share', { pct: shareText.get(s.sport_type) })].filter(Boolean).join(' · '),
      trailing: s[key] === null ? null : spec.value.text(s[key]),
      icon: sportIcon(s.sport_type),
      tone: sportTone(s.sport_type) as Tone,
    }))
})

/* ---- averages of the window (pace, heart rate, longest...) --------------------------------------- */
const before = (v: string | null) => (comparing.value && v && v !== '—' ? t('screens.stats.runningTab.before', { v }) : undefined)
const means = computed(() => {
  const tt = data.value?.totals
  const pv = comparing.value ? data.value?.compare.previous : null
  if (!tt) return []
  return [
    { key: 'pace', label: t('screens.stats.runningTab.means.pace'), tone: 'pace' as Tone, value: pace(tt.pace_s_per_km), unit: '/km', sub: before(pv ? pace(pv.pace_s_per_km) : null) },
    { key: 'gap', label: t('screens.stats.runningTab.means.gap'), tone: 'pace' as Tone, value: pace(tt.gap_s_per_km), unit: '/km', sub: before(pv ? pace(pv.gap_s_per_km) : null) },
    { key: 'hr', label: t('screens.stats.runningTab.means.hr'), tone: 'hr' as Tone, value: num(tt.avg_hr, 0), unit: t('screens.stats.units.bpm'), sub: before(pv ? num(pv.avg_hr, 0) : null) },
    { key: 'longest', label: t('screens.stats.runningTab.means.longest'), tone: 'volume' as Tone, value: distance(tt.longest_m, 1), unit: 'km', sub: before(pv ? distance(pv.longest_m, 1) : null) },
  ]
})

/* ---- what the payload does not know -------------------------------------------------------------- */
const notes = computed(() => {
  const p = data.value
  if (!p) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  const fresh = freshnessWords(p.freshness)
  if (fresh) out.push({ key: 'fresh', text: fresh, tone: 'watch' })
  if (p.filters.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: p.filters.unreadable.join(', ') }), tone: 'watch' })
  if (p.filters.clamped_to_first_activity) out.push({ key: 'clamped', text: t('screens.stats.clamped', { date: dateLong(p.filters.start) }) })
  if (!nothingYet.value && comparing.value === false && p.compare.mode !== 'none' && p.compare.previous_unavailable) out.push({ key: 'nobase', text: t('screens.stats.runningTab.noBaseline') })
  return out
})
const empty = computed(() => !!data.value && (data.value.totals.activities === 0 || !!data.value.totals.window_unavailable))
/** Nothing on file at all (not this window, not ever): no wider window would help. */
const nothingYet = computed(() => !!data.value && data.value.freshness.last_activity_date === null)
const emptyKind = computed(() => (nothingYet.value ? 'none' : data.value?.totals.window_unavailable ? 'before' : 'window'))

/* ---- the "i" ------------------------------------------------------------------------------------- */
const infoOpen = ref(false)
const infoContent = computed<InfoContent | null>(() => {
  const p = data.value
  if (!p) return null
  const key = spec.value.key
  const caveats: string[] = []
  for (const c of p.volume.caveats) {
    if (c.metric === key && c.missing) caveats.push(t(`screens.stats.runningTab.caveat.${metric.value}`, { n: num(c.missing), of: num(c.n ?? 0) }))
  }
  if (buckets.value.some((b) => b.clipped && !b.partial)) caveats.push(t('screens.stats.runningTab.caveat.clipped'))
  if (current.value >= 0) caveats.push(t(`screens.stats.runningTab.caveat.running.${kind.value === 'month' ? 'month' : 'week'}`))
  if (p.unavailable_metrics?.steps) caveats.push(t('screens.stats.runningTab.caveat.steps'))
  return {
    term: heroTitle.value,
    icon: spec.value.icon,
    tone: spec.value.tone,
    def: t(`screens.stats.runningTab.info.def.${metric.value}`),
    how: comparing.value ? t(`screens.stats.runningTab.info.compare.${p.compare.mode}`) : t('screens.stats.runningTab.info.noCompare'),
    caveats,
    source: t('screens.stats.runningTab.info.source', { sports: sportOptions.value.find((s) => s.value === sport.value)?.label ?? '' }),
  }
})
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="volume" :heading="t('screens.stats.running')" :window="windowText" wide>
    <template #header-actions>
      <MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" />
    </template>
    <template #tabs><StatsTabs current="trcanje" /></template>
    <template #filters>
      <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between min-w-0">
        <div class="lg:hidden"><MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" /></div>
        <MpChipRow v-model="sport" :label="t('screens.stats.runningTab.sport')" :options="sportOptions" size="sm" />
      </div>
      <StatsNotes :notes="notes" />
    </template>

    <template #kpis>
      <MpKpiGrid v-if="!empty && !(query.isError.value && !data)" :cols="4">
        <MpKpi v-for="k in kpis" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :delta="k.delta" :sub="k.sub" :loading="loading" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpEmpty v-if="query.isError.value && !data" variant="card" tone="volume" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty
        v-else-if="empty"
        variant="card"
        tone="volume"
        icon="duotone-person-simple-run"
        :title="t(`screens.stats.runningTab.empty.${emptyKind}.title`)"
        :text="t(`screens.stats.runningTab.empty.${emptyKind}.text`)"
      >
        <template v-if="!nothingYet && range !== '1y'" #actions>
          <MpButton variant="secondary" icon="regular-arrows-horizontal" @click="range = '1y'">{{ t('screens.stats.wider') }}</MpButton>
        </template>
      </MpEmpty>
      <MpCard v-else :tone="spec.tone" :icon="spec.icon" :title="heroTitle" :window="windows.long(range)" :info="t('screens.stats.runningTab.info.label')" :info-open="infoOpen" @info="infoOpen = true">
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <div class="flex flex-col gap-4 min-w-0">
          <MpSegmented v-model="metric" :label="t('screens.stats.runningTab.metric')" :options="metricOptions" size="sm" block />
          <MpChart preset="weeklyVolume" :data="chartData" :opts="chartOpts" :h="desktop ? 'lg' : 'md'" :label="heroTitle">
            <template v-if="averages.length" #head><MpChartAverages :items="averages" /></template>
          </MpChart>
          <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap min-w-0">
            <MpSegmented v-model="bucket" :label="t('screens.stats.runningTab.bucket')" :options="bucketOptions" size="sm" />
            <MpSegmented v-model="compare" :label="t('screens.stats.runningTab.compareLabel')" :options="compareOptions" size="sm" />
          </div>
        </div>
      </MpCard>
    </template>

    <template v-if="loading">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <template v-else-if="data && !empty">
      <MpCard tone="pace" icon="duotone-gauge" :title="t('screens.stats.runningTab.means.title')" :window="windows.long(range)">
        <MpKpiGrid :cols="4">
          <MpKpi v-for="m in means" :key="m.key" size="sm" :label="m.label" :value="m.value" :unit="m.unit" :tone="m.tone" :sub="m.sub" />
        </MpKpiGrid>
      </MpCard>
      <MpCard tone="run" icon="duotone-chart-bar-horizontal" :title="t('screens.stats.runningTab.bySport.title')" :window="t(`screens.stats.runningTab.metrics.${metric}`)">
        <MpList v-if="bySport.length" variant="separated">
          <MpRow v-for="r in bySport" :key="r.key" size="sm" :icon="r.icon" :tone="r.tone" :title="r.title" :sub="r.sub" :trailing="r.trailing" :trailing-unit="unit(metric)" />
        </MpList>
        <MpEmpty v-else size="sm" icon="duotone-chart-bar-horizontal" tone="run" :title="t('screens.stats.runningTab.bySport.empty')" />
      </MpCard>
    </template>
  </PageAnalytics>

  <StatsInfo v-model:open="infoOpen" :content="infoContent" />
</template>
