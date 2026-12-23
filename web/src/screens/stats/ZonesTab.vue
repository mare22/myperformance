<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useZonesQuery, type ZoneBound, type ZoneBucketRow, type ZoneModel, type ZonesPayload } from '../../api/training'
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
  MpList,
  MpRange,
  MpRow,
  MpSegmented,
  MpSkeleton,
  MpSpinner,
  MpZonebar,
  type Tone,
} from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { date, dateLong, hoursMinutes, num, pctShares, shareNumbers } from '../../lib/format'
import { sportName } from '../../lib/sport'
import { PageAnalytics } from '../../layouts/templates'
import { zoneBoundText } from '../training/shared'
import { DESKTOP, useMedia } from '../training/useMedia'
import StatsInfo from './StatsInfo.vue'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import { WINDOWS, bucketLabel, bucketTitle, useFreshnessWords, useViewParam, useWindowWords, windowRange, type InfoContent, type StatsWindow } from './stats'

/**
 * Statistika -> Zone (`/statistika/zone`, theme tpl-statistika): time in each zone over the window,
 * by week or month, under the zone model the derive wrote (heart rate, GAP or pace). A bucket with
 * sessions but no zone data is a gap, never a zero bar; a bucket with no sessions is a real zero;
 * the sessions missing from the numbers are listed by name. The bounds are the set in force at the
 * window's end, and the screen says when a new set began inside the window. One request
 * (`stats/zones`); the view is the URL (`range`, `model`, `bucket`, `sport`).
 */
const { t, te } = useI18n()
const desktop = useMedia(DESKTOP)
const windows = useWindowWords()
const freshnessWords = useFreshnessWords()

const SPORTS = ['runs', 'foot', 'all'] as const
const range = useViewParam<StatsWindow>('range', WINDOWS, () => '12w')
const model = useViewParam<ZoneModel>('model', ['hr', 'gap', 'pace'] as const, () => 'hr')
const bucket = useViewParam('bucket', ['auto', 'week', 'month'] as const, () => 'auto')
const sport = useViewParam('sport', SPORTS, () => 'runs')

const query = useZonesQuery(() => ({ range: range.value, model: model.value, bucket: bucket.value, sport: sport.value }))
const data = computed<ZonesPayload | undefined>(() => query.data.value)
const loading = computed(() => query.isPending.value)
const refreshing = computed(() => query.isPlaceholderData.value && query.isFetching.value)
const unavailable = computed(() => data.value?.totals_unavailable ?? null)

const kind = computed(() => data.value?.by_bucket.bucketing ?? 'week')
const modelOptions = computed(() =>
  (['hr', 'gap', 'pace'] as ZoneModel[])
    .filter((m) => (data.value?.available_models.length ? data.value.available_models.includes(m) : m === 'hr'))
    .map((m) => ({ value: m, label: t(`screens.stats.zonesTab.models.${m}`) })),
)
const bucketOptions = computed(() => (['week', 'month'] as const).map((b) => ({ value: b, label: t(`screens.stats.runningTab.buckets.${b}`) })))
const bucketModel = computed({ get: () => kind.value as 'week' | 'month', set: (v: 'week' | 'month') => (bucket.value = v) })
const sportOptions = computed(() => SPORTS.map((s) => ({ value: s, label: t(`screens.stats.runningTab.sports.${s}`) })))

const windowText = computed(() => {
  const p = data.value
  if (!p) return windows.long(range.value)
  return `${windowRange(p.filters.start, p.filters.end)} · ${t('screens.stats.sessions', { n: num(p.coverage.sessions) }, p.coverage.sessions)}`
})

/* ---- bounds in words ----------------------------------------------------------------------------- */
// the one bounds formatter the activity screen uses too (training/shared.ts)
const boundText = (b: ZoneBound | undefined): string => zoneBoundText(b) ?? ''
const boundUnit = computed(() => (data.value?.model === 'hr' ? t('screens.stats.units.bpm') : '/km'))
const zoneTone = (i: number) => `zone-${Math.min(Math.max(i, 0), 4) + 1}` as Tone

/* ---- KPIs ---------------------------------------------------------------------------------------- */
const kpis = computed(() => {
  const p = data.value
  const top = p && p.totals.length ? p.totals.reduce((a, b) => (b.seconds > a.seconds ? b : a)) : null
  // the top zone's share as the bar and the rows print it (rounded together, lib/format shareNumbers)
  const topShare = p && top ? shareNumbers(p.totals.map((z) => (z.share_pct === null ? null : z.share_pct / 100)))[p.totals.indexOf(top)] : null
  return [
    { key: 'total', label: t('screens.stats.zonesTab.kpi.total'), tone: 'hr' as Tone, value: p && !unavailable.value ? hoursMinutes(p.total_s) : null, unit: 'h', sub: undefined as string | undefined },
    {
      key: 'top',
      label: t('screens.stats.zonesTab.kpi.top'),
      tone: top ? zoneTone(top.zone_index) : ('hr' as Tone),
      value: topShare ?? null,
      unit: '%',
      sub: top ? top.zone_name : undefined,
    },
    {
      key: 'coverage',
      label: t('screens.stats.zonesTab.kpi.coverage'),
      tone: 'run' as Tone,
      value: p ? num(p.coverage.with_zones) : null,
      unit: undefined,
      sub: p ? t('screens.stats.zonesTab.kpi.of', { n: num(p.coverage.sessions - p.coverage.not_applicable) }) : undefined,
    },
  ]
})

/* ---- the chart: minutes per zone per bucket ------------------------------------------------------ */
function title(b: ZoneBucketRow): string {
  const parts = [bucketTitle(kind.value, b.start, (d) => t('screens.stats.runningTab.weekOf', { date: d }))]
  if (b.partial_reason === 'running') parts.push(t('screens.stats.runningTab.stillRunning'))
  else if (b.partial_reason === 'clipped') parts.push(t('screens.stats.runningTab.clipped', { range: windowRange(b.start, b.end) }))
  return parts.join(' · ')
}
const chartData = computed(() => {
  const p = data.value
  if (!p) return undefined
  const rows = p.by_bucket.buckets
  return {
    weeks: rows.map((b) => bucketLabel(kind.value, b.start)),
    titles: rows.map(title),
    // no_zone_data: every zone null (a gap); no_sessions: real zeros
    zones: rows.map((b) => b.zones.map((z) => (z.seconds === null ? null : Math.round(z.seconds / 60)))),
    unit: 'min',
    tips: rows.map((b) => {
      if (b.state === 'no_sessions') return [{ label: t('screens.stats.zonesTab.tip.noSessions'), value: null }]
      if (b.state === 'no_zone_data') return [{ label: t('screens.stats.zonesTab.tip.noZoneData', { n: num(b.sessions) }, b.sessions), value: null }]
      return b.with_zones < b.sessions ? [{ label: t('screens.stats.zonesTab.tip.withZones'), value: t('screens.stats.zonesTab.kpi.ofShort', { a: num(b.with_zones), b: num(b.sessions) }) }] : []
    }),
  }
})
const chartOpts = computed<ChartOptions>(() => ({
  fmt: (v: number) => num(v, 0),
  totalName: t('screens.stats.zonesTab.tip.total'),
  window: windows.long(range.value),
  empty: t('screens.stats.zonesTab.emptyChart'),
}))
const averages = computed(() => {
  const p = data.value
  if (!p) return []
  const per = kind.value === 'month' ? 365.25 / 12 : 7
  const out: Array<{ label: string; value: string | null; unit?: string; tone?: Tone }> = []
  const running = p.by_bucket.buckets.find((b) => b.partial_reason === 'running')
  if (running) out.push({ label: t(`screens.stats.runningTab.current.${kind.value === 'month' ? 'month' : 'week'}`), value: hoursMinutes(running.total_s), unit: 'h', tone: 'hr' })
  out.push({ label: t(`screens.stats.runningTab.avg.${kind.value === 'month' ? 'month' : 'week'}`), value: p.filters.days > 0 ? hoursMinutes(p.total_s / (p.filters.days / per)) : null, unit: 'h' })
  return out
})
const moreMissing = computed(() => {
  const c = data.value?.coverage
  return c ? Math.max(0, c.missing.length - 8) + c.missing_more : 0
})
const gaps = computed(() => (data.value?.by_bucket.buckets ?? []).filter((b) => b.state === 'no_zone_data').length)

/* ---- the distribution ------------------------------------------------------------------------------ */
const shares = computed(() => (data.value?.totals ?? []).map((z) => (z.share_pct === null ? null : z.share_pct / 100)))
const zoneRows = computed(() => {
  const p = data.value
  if (!p) return []
  const pcts = pctShares(shares.value)
  return p.totals.map((z, i) => {
    const b = p.bounds.find((x) => x.zone_index === z.zone_index)
    const label = b?.label?.trim()
    return {
      key: z.zone_index,
      title: label ? `${z.zone_name} · ${label}` : z.zone_name,
      sub: `${boundText(b)} ${boundUnit.value}`,
      trailing: hoursMinutes(z.seconds),
      trailingSub: z.share_pct === null ? undefined : pcts[i],
      tone: zoneTone(z.zone_index),
    }
  })
})

/* ---- sessions missing from the numbers ------------------------------------------------------------ */
const missing = computed(() =>
  (data.value?.coverage.missing ?? []).slice(0, 8).map((m) => ({
    id: m.id,
    title: m.name?.trim() || sportName(t, te, m.sport_type),
    sub: `${date(m.local_date)} · ${t(`screens.stats.zonesTab.reasons.${m.reason}`)}`,
  })),
)

/* ---- notes and the "i" ------------------------------------------------------------------------------ */
const notes = computed(() => {
  const p = data.value
  if (!p) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  const fresh = freshnessWords(p.freshness)
  if (fresh) out.push({ key: 'fresh', text: fresh, tone: 'watch' })
  if (p.filters.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: p.filters.unreadable.join(', ') }), tone: 'watch' })
  if (p.sets_in_window.length > 1) out.push({ key: 'sets', text: t('screens.stats.zonesTab.newSet', { date: dateLong(p.bounds_valid_from) }) })
  return out
})
const infoOpen = ref(false)
const info = computed<InfoContent | null>(() => {
  const p = data.value
  if (!p) return null
  const caveats: string[] = []
  if (gaps.value) caveats.push(t('screens.stats.zonesTab.info.gaps', { n: num(gaps.value) }, gaps.value))
  if (p.coverage.without_zones) caveats.push(t('screens.stats.zonesTab.info.missing', { n: num(p.coverage.without_zones) }, p.coverage.without_zones))
  if (p.coverage.not_applicable) caveats.push(t('screens.stats.zonesTab.info.notApplicable', { n: num(p.coverage.not_applicable) }, p.coverage.not_applicable))
  if (p.sets_in_window.length > 1) caveats.push(t('screens.stats.zonesTab.newSet', { date: dateLong(p.bounds_valid_from) }))
  caveats.push(t('screens.stats.zonesTab.info.elapsed'))
  return {
    term: t('screens.stats.zonesTab.hero'),
    icon: 'duotone-heartbeat',
    tone: 'hr',
    def: t(`screens.stats.zonesTab.info.def.${p.model}`),
    how: t(p.by_bucket.chosen === 'auto' ? 'screens.stats.zonesTab.info.autoBucket' : 'screens.stats.zonesTab.info.bucket', { bucket: t(`screens.stats.runningTab.buckets.${kind.value}`) }),
    bandsLabel: t('screens.stats.zonesTab.info.bounds', { date: p.bounds_valid_from ? dateLong(p.bounds_valid_from) : '—' }),
    bands: p.bounds.map((b) => ({ label: `${b.name}${b.label ? ' · ' + b.label : ''}`, value: `${boundText(b)} ${boundUnit.value}`, tone: zoneTone(b.zone_index) })),
    caveats,
    source: t('screens.stats.zonesTab.info.source'),
  }
})
const emptyKey = computed(() => unavailable.value?.code ?? null)
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="hr" :heading="t('screens.stats.zones')" :window="windowText" wide>
    <template #header-actions>
      <MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" />
    </template>
    <template #tabs><StatsTabs current="zone" /></template>
    <template #filters>
      <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between min-w-0">
        <div class="lg:hidden"><MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" /></div>
        <MpChipRow v-model="sport" :label="t('screens.stats.runningTab.sport')" :options="sportOptions" size="sm" />
      </div>
      <StatsNotes :notes="notes" />
    </template>

    <template #kpis>
      <MpKpiGrid v-if="!emptyKey && !(query.isError.value && !data)" :cols="3">
        <MpKpi v-for="k in kpis" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :sub="k.sub" :loading="loading" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpEmpty v-if="query.isError.value && !data" variant="card" tone="hr" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty
        v-else-if="emptyKey"
        variant="card"
        tone="hr"
        icon="duotone-heartbeat"
        :title="t(`screens.stats.zonesTab.unavailable.${emptyKey}.title`)"
        :text="t(`screens.stats.zonesTab.unavailable.${emptyKey}.text`)"
      >
        <template v-if="emptyKey === 'no_sessions' && range !== '1y'" #actions>
          <MpButton variant="secondary" icon="regular-arrows-horizontal" @click="range = '1y'">{{ t('screens.stats.wider') }}</MpButton>
        </template>
        <template v-else-if="emptyKey === 'no_zones_configured'" #actions>
          <MpButton variant="secondary" icon="regular-pencil-line" :to="{ name: 'settings-profile' }">{{ t('screens.stats.zonesTab.setZones') }}</MpButton>
        </template>
      </MpEmpty>
      <MpCard v-else tone="hr" icon="duotone-heartbeat" :title="t('screens.stats.zonesTab.hero')" :window="windows.long(range)" :info="t('screens.stats.zonesTab.info.label')" :info-open="infoOpen" @info="infoOpen = true">
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <div class="flex flex-col gap-4 min-w-0">
          <MpSegmented v-if="modelOptions.length > 1" v-model="model" :label="t('screens.stats.zonesTab.model')" :options="modelOptions" size="sm" block />
          <MpChart preset="zonesStacked" :data="chartData" :opts="chartOpts" :h="desktop ? 'lg' : 'md'" :label="t('screens.stats.zonesTab.hero')">
            <template v-if="averages.length" #head><MpChartAverages :items="averages" /></template>
          </MpChart>
          <MpCardNote v-if="gaps">{{ t('screens.stats.zonesTab.gapNote', { n: num(gaps) }, gaps) }}</MpCardNote>
          <MpSegmented v-model="bucketModel" :label="t('screens.stats.runningTab.bucket')" :options="bucketOptions" size="sm" />
        </div>
      </MpCard>
    </template>

    <template v-if="loading">
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>
    <template v-else-if="data && !emptyKey">
      <MpCard tone="hr" icon="duotone-chart-bar-horizontal" :title="t('screens.stats.zonesTab.split.title')" :window="`${t(`screens.stats.zonesTab.models.${data.model}`)} · ${boundUnit}`">
        <div class="flex flex-col gap-4 min-w-0">
          <MpZonebar :zones="shares" size="lg" />
          <MpList variant="separated">
            <MpRow v-for="z in zoneRows" :key="z.key" size="sm" :dot="z.tone" :title="z.title" :sub="z.sub" :trailing="z.trailing" trailing-unit="h" :trailing-sub="z.trailingSub" />
          </MpList>
        </div>
      </MpCard>
      <MpCard v-if="missing.length || moreMissing" tone="run" icon="duotone-funnel" :title="t('screens.stats.zonesTab.coverage.title')" :window="t('screens.stats.zonesTab.kpi.ofShort', { a: num(data.coverage.with_zones), b: num(data.coverage.sessions - data.coverage.not_applicable) })">
        <MpList variant="separated">
          <MpRow v-for="m in missing" :key="m.id" size="sm" :title="m.title" :sub="m.sub" :to="{ name: 'activity', params: { id: m.id } }" />
        </MpList>
        <template v-if="moreMissing" #footer><span>{{ t('screens.stats.zonesTab.coverage.more', { n: num(moreMissing) }, moreMissing) }}</span></template>
      </MpCard>
    </template>
  </PageAnalytics>

  <StatsInfo v-model:open="infoOpen" :content="info" />
</template>
