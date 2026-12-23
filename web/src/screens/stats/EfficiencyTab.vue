<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useEfficiencyQuery, type EfficiencyMonth, type EfficiencyPayload } from '../../api/training'
import {
  MpButton,
  MpCard,
  MpCardNote,
  MpChart,
  MpChartAverages,
  MpChipRow,
  MpEmpty,
  MpKpi,
  MpKpiGrid,
  MpRange,
  MpSkeleton,
  MpSpinner,
  type DeltaProps,
  type IconName,
  type Tone,
} from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { monthName, monthShort, monthYear, num, pace, paceDelta } from '../../lib/format'
import { PageAnalytics } from '../../layouts/templates'
import { zoneBoundText } from '../training/shared'
import { DESKTOP, useMedia } from '../training/useMedia'
import StatsInfo from './StatsInfo.vue'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import { useViewParam, type InfoContent } from './stats'

/**
 * Statistika -> Efikasnost (`/statistika/efikasnost`, theme tpl-statistika): month by month over
 * ordinary runs (no race, long-run or workout tag, 30 minutes or more), the pace at a fixed heart-
 * rate band (a zone of the user's own set), the efficiency factor with its middle half, and the
 * decoupling - each point a median with the number of runs behind it printed under its month, a
 * hollow point where there are too few to read alone. One request (`stats/efficiency`); the view
 * is the URL (`months`, `zone`).
 */
const { t } = useI18n()
const desktop = useMedia(DESKTOP)

const MONTHS = ['6', '12', '24', '36'] as const
const months = useViewParam('months', MONTHS, () => '12')
const zone = useViewParam('zone', ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'] as const, () => '1')

const query = useEfficiencyQuery(() => ({ months: Number(months.value), band_zone: Number(zone.value) }))
const data = computed<EfficiencyPayload | undefined>(() => query.data.value)
const loading = computed(() => query.isPending.value)
const refreshing = computed(() => query.isPlaceholderData.value && query.isFetching.value)
const rows = computed<EfficiencyMonth[]>(() => data.value?.months ?? [])
const totalRuns = computed(() => rows.value.reduce((s, m) => s + (m.runs ?? 0), 0))
const empty = computed(() => !!data.value && totalRuns.value === 0)
const minRuns = computed(() => data.value?.min_runs ?? 4)

const monthOptions = computed(() => MONTHS.map((m) => ({ value: m, label: t(`screens.stats.efficiencyTab.windows.${m}`) })))
const zoneOptions = computed(() =>
  (data.value?.band_options ?? []).map((z) => ({ value: String(z.zone_index) as (typeof zone)['value'], label: z.name, tone: `zone-${Math.min(z.zone_index, 4) + 1}` as Tone, dot: true })),
)
const band = computed(() => data.value?.band ?? null)
const bandText = computed(() => {
  const b = band.value
  if (!b) return null
  const bpm = t('screens.stats.units.bpm')
  // a zone prints its bounds the way every screen does (training/shared.ts: 130–149, ≥ 176)
  if (b.source === 'zone') return `${zoneBoundText({ zone_index: b.zone_index ?? 0, name: '', label: null, unit: 'bpm', lo: b.lo, hi: b.hi })}\u00a0${bpm}`
  return b.hi === null ? `≥\u00a0${num(b.lo)}\u00a0${bpm}` : `${num(b.lo)}–${num(b.hi)}\u00a0${bpm}`
})
const bandName = computed(() => band.value?.zone_name ?? t('screens.stats.efficiencyTab.band'))
const windowLong = computed(() => t(`screens.stats.efficiencyTab.windowsLong.${months.value}`))
const windowText = computed(() => `${windowLong.value} · ${t('screens.stats.efficiencyTab.runs', { n: num(totalRuns.value) }, totalRuns.value)}`)

/* ---- one series per card: value, count, few ------------------------------------------------- */
interface Series {
  y: Array<number | null>
  n: Array<number | null>
  few: boolean[]
  low?: Array<number | null>
  high?: Array<number | null>
}
const paceSeries = computed<Series>(() => ({
  y: rows.value.map((m) => m.band?.gap_s_per_km.median ?? null),
  n: rows.value.map((m) => (m.unavailable ? null : (m.band?.runs ?? null))),
  few: rows.value.map((m) => !!m.band?.few || (!!m.partial && (m.band?.runs ?? 0) > 0)),
}))
const efSeries = computed<Series>(() => ({
  y: rows.value.map((m) => m.efficiency_factor.median),
  low: rows.value.map((m) => m.efficiency_factor.p25),
  high: rows.value.map((m) => m.efficiency_factor.p75),
  n: rows.value.map((m) => (m.unavailable ? null : m.efficiency_factor.n)),
  few: rows.value.map((m) => m.few || (m.partial && m.efficiency_factor.n > 0)),
}))
const dcplSeries = computed<Series>(() => ({
  y: rows.value.map((m) => m.decoupling_pct.median),
  n: rows.value.map((m) => (m.unavailable ? null : m.decoupling_pct.n)),
  few: rows.value.map((m) => (m.decoupling_pct.n > 0 && m.decoupling_pct.n < minRuns.value) || (m.partial && m.decoupling_pct.n > 0)),
}))

/** The latest point that stands on enough runs (else the latest at all), and the first such point. */
function ends(s: Series): { last: number; first: number } | null {
  const ok = s.y.map((v, i) => (v !== null && !s.few[i] ? i : -1)).filter((i) => i >= 0)
  const any = s.y.map((v, i) => (v !== null ? i : -1)).filter((i) => i >= 0)
  if (!any.length) return null
  const last = ok.length ? ok[ok.length - 1]! : any[any.length - 1]!
  const first = ok.length ? ok[0]! : any[0]!
  return { last, first }
}

/* ---- KPIs ------------------------------------------------------------------------------------- */
const sinceBase = computed(() => t('screens.stats.efficiencyTab.base'))
function kpi(key: string, label: string, tone: Tone, s: Series, text: (v: number) => string, unit: string | undefined, better: 'higher' | 'lower', dfmt: (v: number) => string) {
  const e = ends(s)
  const last = e ? (s.y[e.last] ?? null) : null
  const first = e ? (s.y[e.first] ?? null) : null
  const delta: DeltaProps | undefined = e && e.first !== e.last && last !== null && first !== null ? { change: last - first, better, format: dfmt, base: sinceBase.value } : undefined
  return { key, label, tone, value: last === null ? null : text(last), unit, delta, sub: e ? monthShort(rows.value[e.last]!.start) : undefined }
}
const kpis = computed(() => [
  kpi('pace', t('screens.stats.efficiencyTab.kpi.pace', { zone: bandName.value }), 'pace', paceSeries.value, pace, '/km', 'lower', paceDelta),
  kpi('ef', t('screens.stats.efficiencyTab.kpi.ef'), 'fitness', efSeries.value, (v) => num(v, 2), undefined, 'higher', (v) => num(v, 2)),
  kpi('dcpl', t('screens.stats.efficiencyTab.kpi.dcpl'), 'hr', dcplSeries.value, (v) => num(v, 1), '%', 'lower', (v) => num(v, 1)),
])

/* ---- the charts ---------------------------------------------------------------------------------- */
const labels = computed(() => rows.value.map((m) => monthName(m.start)))
const titles = computed(() => rows.value.map((m) => (m.partial ? `${monthYear(m.start)} · ${t('screens.stats.runningTab.stillRunning')}` : monthYear(m.start))))
function chartOf(s: Series) {
  if (!data.value) return undefined
  return { labels: labels.value, titles: titles.value, y: s.y, n: s.n, few: s.few, low: s.low, high: s.high }
}
const common = computed(() => ({
  nName: t('screens.stats.efficiencyTab.nName'),
  bandName: t('screens.stats.efficiencyTab.middleHalf'),
  window: windowLong.value,
  axisNote: (min: string) => t('screens.stats.axisFrom', { v: min }),
  empty: t('screens.stats.efficiencyTab.emptyChart'),
}))
interface TrendCard {
  key: 'pace' | 'ef' | 'dcpl'
  title: string
  window: string
  icon: IconName
  tone: Tone
  data: ReturnType<typeof chartOf>
  opts: ChartOptions
  averages: Array<{ label: string; value: string | null; unit?: string; tone?: Tone }>
}
function median(values: Array<number | null>): number | null {
  const v = values.filter((x): x is number => x !== null).sort((a, b) => a - b)
  if (!v.length) return null
  const mid = Math.floor(v.length / 2)
  return v.length % 2 ? v[mid]! : (v[mid - 1]! + v[mid]!) / 2
}
const cards = computed<TrendCard[]>(() => {
  const k = kpis.value
  return [
    {
      key: 'pace',
      title: t('screens.stats.efficiencyTab.cards.pace', { zone: bandName.value }),
      window: bandText.value ?? '',
      icon: 'duotone-gauge',
      tone: 'pace',
      data: chartOf(paceSeries.value),
      opts: { ...common.value, tone: 'pace', invert: true, name: t('screens.stats.efficiencyTab.kpi.pace', { zone: bandName.value }), unit: '/km', fmt: (v: number) => pace(v), axisNote: () => t('screens.stats.efficiencyTab.paceAxis') },
      averages: [
        { label: k[0]!.sub ?? t('screens.stats.efficiencyTab.latest'), value: k[0]!.value, unit: '/km', tone: 'pace' },
        { label: t('screens.stats.efficiencyTab.medianOfMonths'), value: pace(median(paceSeries.value.y)), unit: '/km' },
      ],
    },
    {
      key: 'ef',
      title: t('screens.stats.efficiencyTab.cards.ef'),
      window: t('screens.stats.efficiencyTab.allOrdinary'),
      icon: 'duotone-trend-up',
      tone: 'fitness',
      data: chartOf(efSeries.value),
      opts: { ...common.value, tone: 'fitness', name: t('screens.stats.efficiencyTab.kpi.ef'), fmt: (v: number) => num(v, 2) },
      averages: [
        { label: k[1]!.sub ?? t('screens.stats.efficiencyTab.latest'), value: k[1]!.value, tone: 'fitness' },
        { label: t('screens.stats.efficiencyTab.medianOfMonths'), value: num(median(efSeries.value.y), 2) },
      ],
    },
    {
      key: 'dcpl',
      title: t('screens.stats.efficiencyTab.cards.dcpl'),
      window: t('screens.stats.efficiencyTab.allOrdinary'),
      icon: 'duotone-pulse',
      tone: 'hr',
      data: chartOf(dcplSeries.value),
      opts: { ...common.value, tone: 'hr', name: t('screens.stats.efficiencyTab.kpi.dcpl'), unit: '%', fmt: (v: number) => num(v, 1), axisFmt: (v: number, _step: number, digits: number) => num(v, Math.max(1, digits)) },
      averages: [
        { label: k[2]!.sub ?? t('screens.stats.efficiencyTab.latest'), value: k[2]!.value, unit: '%', tone: 'hr' },
        { label: t('screens.stats.efficiencyTab.medianOfMonths'), value: num(median(dcplSeries.value.y), 1), unit: '%' },
      ],
    },
  ]
})
const hero = computed(() => cards.value[0]!)
const rest = computed(() => cards.value.slice(1))
const countNote = computed(() => t('screens.stats.efficiencyTab.countNote', { n: minRuns.value }))

/* ---- notes and the "i" ---------------------------------------------------------------------------- */
const notes = computed(() => {
  const p = data.value
  if (!p) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  if (p.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: p.unreadable.join(', ') }), tone: 'watch' })
  if (!p.band && !p.band_options.length) out.push({ key: 'nozones', text: t('screens.stats.efficiencyTab.noZones') })
  return out
})
const infoKey = ref<'pace' | 'ef' | 'dcpl' | null>(null)
const infoOpen = computed({ get: () => infoKey.value !== null, set: (v: boolean) => { if (!v) infoKey.value = null } })
const info = computed<InfoContent | null>(() => {
  const p = data.value
  const k = infoKey.value
  if (!p || !k) return null
  const card = cards.value.find((c) => c.key === k)!
  const caveats = p.caveats.map((c) => t(`screens.stats.efficiencyTab.caveats.${c.code}`, { n: c.min_runs ?? minRuns.value }))
  caveats.push(t('screens.stats.efficiencyTab.info.filter'))
  const bands =
    k === 'pace' && p.band
      ? [{ label: t('screens.stats.efficiencyTab.info.band', { zone: bandName.value }), value: bandText.value ?? '', tone: `zone-${Math.min(p.band.zone_index ?? 1, 4) + 1}` as Tone }]
      : undefined
  return {
    term: card.title,
    icon: card.icon,
    tone: card.tone,
    def: t(`screens.stats.efficiencyTab.info.${k}.def`),
    how: t(`screens.stats.efficiencyTab.info.${k}.how`),
    bandsLabel: t('screens.stats.efficiencyTab.info.bandLabel'),
    bands,
    caveats,
    source: t('screens.stats.efficiencyTab.info.source'),
  }
})
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="pace" :heading="t('screens.stats.efficiency')" :window="windowText" wide>
    <template #header-actions>
      <MpRange v-model="months" :label="t('screens.stats.window')" :options="monthOptions" />
    </template>
    <template #tabs><StatsTabs current="efikasnost" /></template>
    <template #filters>
      <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between min-w-0">
        <div class="lg:hidden"><MpRange v-model="months" :label="t('screens.stats.window')" :options="monthOptions" /></div>
        <MpChipRow v-if="zoneOptions.length" v-model="zone" :label="t('screens.stats.efficiencyTab.zone')" :options="zoneOptions" size="sm" />
      </div>
      <StatsNotes :notes="notes" />
    </template>

    <template #kpis>
      <MpKpiGrid v-if="!empty && !(query.isError.value && !data)" :cols="3">
        <MpKpi v-for="k in kpis" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :delta="k.delta" :sub="k.sub" :loading="loading" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpEmpty v-if="query.isError.value && !data" variant="card" tone="pace" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="empty" variant="card" tone="pace" icon="duotone-gauge" :title="t('screens.stats.efficiencyTab.empty.title')" :text="t('screens.stats.efficiencyTab.empty.text')">
        <template v-if="months !== '36' && rows.some((m) => !m.unavailable)" #actions>
          <MpButton variant="secondary" icon="regular-arrows-horizontal" @click="months = '36'">{{ t('screens.stats.wider') }}</MpButton>
        </template>
      </MpEmpty>
      <MpCard v-else :tone="hero.tone" :icon="hero.icon" :title="hero.title" :window="hero.window" :info="t('screens.stats.efficiencyTab.infoLabel')" :info-open="infoKey === 'pace'" @info="infoKey = 'pace'">
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <MpChart preset="trend" :data="hero.data" :opts="hero.opts" :h="desktop ? 'lg' : 'md'" :label="hero.title" :empty="band ? undefined : t('screens.stats.efficiencyTab.noZones')">
          <template #head><MpChartAverages :items="hero.averages" /></template>
        </MpChart>
        <MpCardNote>{{ countNote }}</MpCardNote>
      </MpCard>
    </template>

    <template v-if="loading">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <template v-else-if="data && !empty">
      <MpCard v-for="c in rest" :key="c.key" :tone="c.tone" :icon="c.icon" :title="c.title" :window="c.window" :info="t('screens.stats.efficiencyTab.infoLabel')" :info-open="infoKey === c.key" @info="infoKey = c.key">
        <MpChart preset="trend" :data="c.data" :opts="c.opts" h="md" :label="c.title">
          <template #head><MpChartAverages :items="c.averages" /></template>
        </MpChart>
        <MpCardNote>{{ countNote }}</MpCardNote>
      </MpCard>
    </template>
  </PageAnalytics>

  <StatsInfo v-model:open="infoOpen" :content="info" />
</template>
