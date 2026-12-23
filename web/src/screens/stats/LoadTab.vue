<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useLoadQuery, type DailyLoadRow, type LoadMetricKey, type LoadPayload, type SpikeBandKey, type SpikeMeasure, type TsbBandKey } from '../../api/training'
import {
  MpBadge,
  MpButton,
  MpCard,
  MpCardNote,
  MpChart,
  MpChartAverages,
  MpDivider,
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
} from '../../components/ui'
import type { ChartOptions } from '../../lib/charts'
import { addDays } from '../../lib/calendar'
import { climb, date, dateLong, dateWeekday, distance, duration, num, pct, signed } from '../../lib/format'
import { formText, loadValueText, useLoadDelta } from '../../lib/load'
import { PageAnalytics } from '../../layouts/templates'
import { DESKTOP, useMedia } from '../training/useMedia'
import { sportName } from '../../lib/sport'
import StatsInfo from './StatsInfo.vue'
import StatsNotes from './StatsNotes.vue'
import StatsTabs from './StatsTabs.vue'
import { WINDOWS, meanOf, useFreshnessWords, useViewParam, useWindowWords, windowRange, type InfoContent, type StatsWindow } from './stats'

/**
 * Statistika -> Opterećenje (`/statistika/opterecenje`, theme tpl-statistika): fitness, fatigue and
 * form as separate lanes on one date axis (never one scale) over the daily load; the acute:chronic
 * ratio, the ramp, monotony and strain, each with its evidence tier and the lines the API sends,
 * described and never judged; and the one comparison with strong evidence behind it - a session
 * against the biggest of the 30 days before it - with the study's bands. One request (`stats/load`);
 * the view is the URL (`range`, `measure`).
 */
const { t, te } = useI18n()
const desktop = useMedia(DESKTOP)
const windows = useWindowWords()
const freshnessWords = useFreshnessWords()
const loadDelta = useLoadDelta()

const range = useViewParam<StatsWindow>('range', WINDOWS, () => '6m')
const MEASURES = ['distance', 'time', 'descent'] as const
const measure = useViewParam<SpikeMeasure>('measure', MEASURES, () => 'distance')

const query = useLoadQuery(() => ({ range: range.value }))
const data = computed<LoadPayload | undefined>(() => query.data.value)
const loading = computed(() => query.isPending.value)
const refreshing = computed(() => query.isPlaceholderData.value && query.isFetching.value)
const daily = computed<DailyLoadRow[]>(() => data.value?.daily ?? [])
const cur = computed(() => data.value?.current ?? null)
const empty = computed(() => !!data.value && (!!data.value.window_unavailable || !daily.value.length))

const tier = (key: LoadMetricKey) => data.value?.metrics[key]?.tier ?? null
const tierText = (key: LoadMetricKey) => (tier(key) ? t('screens.stats.loadTab.tier', { tier: tier(key) }) : '')

/* ---- the window ---------------------------------------------------------------------------------- */
const windowText = computed(() => {
  const w = data.value?.window
  return w ? `${windowRange(w.start, w.end)} · ${t('screens.stats.loadTab.days', { n: num(w.days) }, w.days)}` : windows.long(range.value)
})

/* ---- KPIs ---------------------------------------------------------------------------------------- */
function rowOn(day: string): DailyLoadRow | undefined {
  return daily.value.find((r) => r.local_date === day)
}
const kpis = computed(() => {
  const c = cur.value
  const p = data.value
  const atlWeek = c ? rowOn(addDays(c.as_of, -7)) : undefined
  // the same changes Danas shows (lib/load.ts): one decimal, described, "od pre N dana"
  const atlDelta: DeltaProps | undefined = c && c.atl !== null && atlWeek && atlWeek.atl !== null ? loadDelta(c.atl - atlWeek.atl, 7) : undefined
  const ctlDelta: DeltaProps | undefined = p ? loadDelta(p.fitness.change_28d, 28) : undefined
  const band = c?.tsb_band?.key as TsbBandKey | undefined
  const th = p?.thresholds.acwr
  let acwrSub: string | undefined
  if (c && c.acwr !== null && th) {
    acwrSub =
      c.acwr < th.low
        ? t('screens.stats.loadTab.acwrPos.below', { v: num(th.low, 1) })
        : c.acwr <= th.sweet_hi
          ? t('screens.stats.loadTab.acwrPos.between', { a: num(th.low, 1), b: num(th.sweet_hi, 1) })
          : c.acwr <= th.watch_hi
            ? t('screens.stats.loadTab.acwrPos.between', { a: num(th.sweet_hi, 1), b: num(th.watch_hi, 1) })
            : t('screens.stats.loadTab.acwrPos.above', { v: num(th.watch_hi, 1) })
  }
  return [
    { key: 'ctl', label: t('screens.stats.loadTab.kpi.ctl'), tone: 'fitness' as const, value: c ? num(c.ctl, 0) : null, delta: ctlDelta },
    { key: 'atl', label: t('screens.stats.loadTab.kpi.atl'), tone: 'fatigue' as const, value: c ? num(c.atl, 0) : null, delta: atlDelta },
    { key: 'tsb', label: t('screens.stats.loadTab.kpi.tsb'), tone: 'form' as const, value: c ? formText(c.tsb) : null, status: band ? { text: t(`screens.today.tsbBand.${band}`), tone: 'info' as const } : undefined },
    { key: 'acwr', label: t('screens.stats.loadTab.kpi.acwr'), tone: 'fatigue' as const, value: c ? num(c.acwr, 2) : null, sub: acwrSub },
  ]
})

/* ---- the lanes ----------------------------------------------------------------------------------- */
const lanesData = computed(() => {
  const p = data.value
  if (!p) return undefined
  const rows = daily.value
  const th = p.thresholds.tsb
  return {
    dates: rows.map((r) => r.local_date),
    labels: rows.map((r) => date(r.local_date)),
    titles: rows.map((r) => (r.partial ? `${dateWeekday(r.local_date)} · ${t('screens.stats.loadTab.partialDay')}` : dateWeekday(r.local_date))),
    fitness: rows.map((r) => r.ctl),
    fatigue: rows.map((r) => r.atl),
    form: rows.map((r) => r.tsb),
    load: rows.map((r) => r.load),
    formBand: { low: th.neutral, high: th.fresh, label: t('screens.stats.loadTab.formBand', { a: signed(th.neutral, 0), b: signed(th.fresh, 0) }) },
  }
})
const lanesOpts = computed<ChartOptions>(() => ({
  names: { fitness: t('screens.stats.loadTab.lanes.fitness'), fatigue: t('screens.stats.loadTab.lanes.fatigue'), form: t('screens.stats.loadTab.lanes.form'), load: t('screens.stats.loadTab.lanes.load') },
  num: (v: number, d: number) => num(v, d),
  // each lane's current value and tooltip in the precision every screen prints it (form −13 · +4,2)
  valueText: (key: 'fitness' | 'fatigue' | 'form' | 'load', v: number | null) => loadValueText(key, v),
  window: windows.long(range.value),
  height: desktop.value ? 460 : 400,
  empty: t('screens.stats.loadTab.emptyChart'),
}))
const lanesAverages = computed(() => {
  const p = data.value
  if (!p) return []
  const full = p.weekly.filter((w) => !w.partial && w.days === 7)
  return [
    { label: t('screens.stats.loadTab.avg.day'), value: num(meanOf(daily.value.map((r) => r.load)), 0) },
    { label: t('screens.stats.loadTab.avg.week'), value: num(meanOf(full.map((w) => w.load)), 0) },
    { label: t('screens.stats.loadTab.avg.change'), value: p.fitness.change_28d === null ? null : signed(p.fitness.change_28d, 1), tone: 'fitness' as const },
  ]
})
const raceText = computed(() => {
  const r = data.value?.race
  return r ? t('screens.stats.loadTab.race', { name: r.name, days: t('screens.stats.loadTab.days', { n: num(r.days_until) }, r.days_until), date: dateLong(r.date) }) : null
})

/* ---- the Tier C cards ---------------------------------------------------------------------------- */
type SmallKey = 'acwr' | 'ramp_pct' | 'monotony' | 'strain'
const SMALL: Array<{ key: SmallKey; icon: IconName; digits: number; unit: string }> = [
  { key: 'acwr', icon: 'duotone-scales', digits: 2, unit: '' },
  { key: 'ramp_pct', icon: 'duotone-trend-up', digits: 0, unit: '' },
  { key: 'monotony', icon: 'duotone-chart-bar', digits: 2, unit: '' },
  { key: 'strain', icon: 'duotone-lightning', digits: 0, unit: '' },
]
const small = computed(() => {
  const p = data.value
  if (!p) return []
  const rows = daily.value
  const th = p.thresholds
  return SMALL.map((m) => {
    const y = rows.map((r) => r[m.key])
    const now = cur.value ? cur.value[m.key] : null
    // a percentage carries its sign the way the locale writes it (42 % · 42%)
    const fmt = m.key === 'ramp_pct' ? (v: number) => pct(v / 100, 0) : (v: number) => num(v, m.digits)
    const chart: Record<string, unknown> = { dates: rows.map((r) => r.local_date), labels: rows.map((r) => date(r.local_date)), titles: rows.map((r) => dateWeekday(r.local_date)), y }
    let note = ''
    if (m.key === 'acwr') {
      chart.range = { low: th.acwr.low, high: th.acwr.sweet_hi, label: false }
      note = now === null ? '' : t('screens.stats.loadTab.note.acwr', { v: fmt(now) })
    } else if (m.key === 'ramp_pct') {
      note = now === null ? '' : t('screens.stats.loadTab.note.ramp', { v: pct(now / 100, 0) })
    } else if (m.key === 'monotony') {
      chart.goal = th.monotony.concern
      chart.goalLabel = t('screens.stats.loadTab.foster')
      note = now === null ? '' : t(now >= th.monotony.concern ? 'screens.stats.loadTab.note.monotonyAbove' : 'screens.stats.loadTab.note.monotonyBelow', { v: fmt(now), line: num(th.monotony.concern, 1) })
    } else {
      // the line only when the curve comes near it: a line far above would flatten the curve to nothing
      const top = Math.max(0, ...y.filter((v): v is number => typeof v === 'number'))
      if (top >= th.strain.concern * 0.5) chart.goal = th.strain.concern
      chart.goalLabel = t('screens.stats.loadTab.foster')
      note = now === null ? '' : t(now >= th.strain.concern ? 'screens.stats.loadTab.note.strainAbove' : 'screens.stats.loadTab.note.strainBelow', { v: fmt(now), line: num(th.strain.concern, 0) })
    }
    return {
      ...m,
      title: t(`screens.stats.loadTab.metrics.${m.key}.title`),
      chart,
      opts: {
        tone: 'fatigue',
        name: t(`screens.stats.loadTab.metrics.${m.key}.title`),
        unit: m.unit,
        fmt,
        window: windows.long(range.value),
        empty: t('screens.stats.loadTab.notEnough'),
        axisNote: (min: string) => t('screens.stats.axisFrom', { v: min }),
      } satisfies ChartOptions,
      averages: [
        { label: t('screens.stats.loadTab.today'), value: now === null ? null : fmt(now), unit: m.unit || undefined, tone: 'fatigue' as const },
        { label: t('screens.stats.loadTab.avg.window'), value: meanOf(y) === null ? null : fmt(meanOf(y)!), unit: m.unit || undefined },
        ...(m.key === 'acwr' ? [{ label: t('screens.stats.loadTab.acwrBand'), value: `${num(th.acwr.low, 1)}–${num(th.acwr.sweet_hi, 1)}` }] : []),
      ],
      note,
    }
  })
})

/* ---- the spike rule -------------------------------------------------------------------------------- */
const spikes = computed(() => data.value?.spikes ?? null)
const studied = computed(() => spikes.value?.measures[measure.value]?.studied ?? false)
const measureOptions = computed(() => MEASURES.map((m) => ({ value: m, label: t(`screens.stats.loadTab.spike.measures.${m}`) })))
const measureText = (m: SpikeMeasure, v: number | null) => (m === 'time' ? duration(v) : m === 'distance' ? `${distance(v, 1)}\u00a0km` : `${climb(v)}\u00a0m`)
const bandWords = (key: SpikeBandKey) => t(`screens.stats.loadTab.spike.bands.${key}`)
const bandRows = computed(() => {
  const s = spikes.value
  if (!s) return []
  return s.bands.map((b) => {
    const n = s.sessions.filter((x) => x[measure.value]?.band === b.key).length
    return {
      key: b.key,
      title: bandWords(b.key),
      sub: studied.value ? t('screens.stats.loadTab.spike.hazard', { hr: num(b.hr, 2) }) : t('screens.stats.loadTab.spike.noEvidence'),
      trailing: num(n),
    }
  })
})
const flagged = computed(() => {
  const s = spikes.value
  if (!s) return []
  return s.sessions
    .filter((x) => x[measure.value]?.band)
    .slice(0, 5)
    .map((x) => {
      const f = x[measure.value]!
      return {
        id: x.id,
        title: x.name?.trim() || sportName(t, te, x.sport_type),
        sub: `${date(x.local_date)} · ${bandWords(f.band!)}`,
        trailing: t('screens.stats.loadTab.spike.ratio', { ratio: num(f.ratio, 2) }),
        trailingSub: measureText(measure.value, f.value),
      }
    })
})

/* ---- notes ----------------------------------------------------------------------------------------- */
const notes = computed(() => {
  const p = data.value
  if (!p) return []
  const out: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> = []
  const fresh = freshnessWords(p.freshness)
  if (fresh) out.push({ key: 'fresh', text: fresh, tone: 'watch' })
  if (p.window.unreadable.length) out.push({ key: 'unreadable', text: t('screens.stats.unreadable', { keys: p.window.unreadable.join(', ') }), tone: 'watch' })
  if (p.warmup && !p.warmup.ctl_settled) out.push({ key: 'warmup', text: t('screens.stats.loadTab.warmup', { days: num(p.warmup.days_of_history), ctl: p.thresholds.ctl_days }) })
  return out
})

/* ---- the "i" --------------------------------------------------------------------------------------- */
type InfoKey = 'lanes' | SmallKey | 'spike'
const infoKey = ref<InfoKey | null>(null)
const infoOpen = computed({ get: () => infoKey.value !== null, set: (v: boolean) => { if (!v) infoKey.value = null } })
const info = computed<InfoContent | null>(() => {
  const p = data.value
  const k = infoKey.value
  if (!p || !k) return null
  const th = p.thresholds
  if (k === 'lanes') {
    const b = th.tsb
    const s = (v: number) => signed(v, 0)
    const rows: Array<{ key: TsbBandKey; value: string }> = [
      { key: 'very_fresh', value: t('screens.stats.info.above', { v: s(b.very_fresh) }) },
      { key: 'fresh', value: t('screens.stats.info.between', { a: s(b.fresh), b: s(b.very_fresh) }) },
      { key: 'neutral', value: t('screens.stats.info.between', { a: s(b.neutral), b: s(b.fresh) }) },
      { key: 'loaded', value: t('screens.stats.info.between', { a: s(b.loaded), b: s(b.neutral) }) },
      { key: 'deep', value: t('screens.stats.info.below', { v: s(b.loaded) }) },
    ]
    const caveats = [t('screens.stats.loadTab.info.lanes.tiers', { ctl: tier('ctl'), tsb: tier('tsb'), load: tier('load') }), t('screens.stats.loadTab.info.lanes.scales')]
    if (daily.value.some((r) => r.partial)) caveats.push(t('screens.stats.loadTab.info.lanes.partial'))
    if (p.warmup && !p.warmup.ctl_settled) caveats.push(t('screens.stats.loadTab.warmup', { days: num(p.warmup.days_of_history), ctl: th.ctl_days }))
    return {
      term: t('screens.stats.loadTab.lanes.title'),
      icon: 'duotone-chart-line-up',
      tone: 'fatigue',
      def: t('screens.stats.loadTab.info.lanes.def'),
      how: t('screens.stats.loadTab.info.lanes.how', { ctl: th.ctl_days, atl: th.atl_days }),
      bandsLabel: t('screens.stats.loadTab.info.lanes.bands'),
      bands: rows.map((r) => ({ label: t(`screens.today.tsbBand.${r.key}`), value: r.value, tone: r.key === cur.value?.tsb_band?.key ? ('form' as const) : ('neutral' as const) })),
      caveats,
      source: t('screens.stats.loadTab.info.source', { tier: tier('tsb') }),
    }
  }
  if (k === 'spike') {
    const s = p.spikes
    const cov = s.coverage[measure.value]
    const caveats = [t(studied.value ? 'screens.stats.loadTab.info.spike.studied' : 'screens.stats.loadTab.info.spike.description')]
    if (cov.missing) caveats.push(t('screens.stats.loadTab.info.spike.missing', { n: num(cov.missing) }, cov.missing))
    if (cov.no_baseline) caveats.push(t('screens.stats.loadTab.info.spike.noBaseline', { n: num(cov.no_baseline) }, cov.no_baseline))
    if (s.start > p.window.start) caveats.push(t('screens.stats.loadTab.info.spike.lookback', { date: dateLong(s.start) }))
    return {
      term: t('screens.stats.loadTab.spike.title'),
      icon: 'duotone-sneaker-move',
      tone: 'volume',
      def: t('screens.stats.loadTab.info.spike.def', { days: s.lookback_days }),
      how: t('screens.stats.loadTab.info.spike.how', { days: s.lookback_days }),
      bandsLabel: t('screens.stats.loadTab.info.spike.bands'),
      bands: s.bands.map((b) => ({ label: bandWords(b.key), value: t('screens.stats.loadTab.spike.hazardShort', { hr: num(b.hr, 2) }) })),
      caveats,
      source: t('screens.stats.loadTab.info.spike.source'),
    }
  }
  const bands: Array<{ label: string; value: string; tone?: 'fatigue' | 'neutral' }> = []
  if (k === 'acwr') {
    const a = th.acwr
    const v = cur.value?.acwr ?? null
    const at = (lo: number | null, hi: number | null) => v !== null && (lo === null || v >= lo) && (hi === null || v < hi)
    bands.push(
      { label: t('screens.stats.loadTab.info.acwr.low'), value: t('screens.stats.info.below', { v: num(a.low, 1) }), tone: at(null, a.low) ? 'fatigue' : 'neutral' },
      { label: t('screens.stats.loadTab.info.acwr.cited'), value: t('screens.stats.info.between', { a: num(a.low, 1), b: num(a.sweet_hi, 1) }), tone: at(a.low, a.sweet_hi) ? 'fatigue' : 'neutral' },
      { label: t('screens.stats.loadTab.info.acwr.above'), value: t('screens.stats.info.between', { a: num(a.sweet_hi, 1), b: num(a.watch_hi, 1) }), tone: at(a.sweet_hi, a.watch_hi) ? 'fatigue' : 'neutral' },
      { label: t('screens.stats.loadTab.info.acwr.far'), value: t('screens.stats.info.above', { v: num(a.watch_hi, 1) }), tone: at(a.watch_hi, null) ? 'fatigue' : 'neutral' },
    )
  } else if (k === 'monotony') {
    bands.push({ label: t('screens.stats.loadTab.foster'), value: num(th.monotony.concern, 1) })
  } else if (k === 'strain') {
    bands.push({ label: t('screens.stats.loadTab.foster'), value: num(th.strain.concern, 0) })
  }
  return {
    term: t(`screens.stats.loadTab.metrics.${k}.title`),
    icon: SMALL.find((m) => m.key === k)?.icon,
    tone: 'fatigue',
    def: t(`screens.stats.loadTab.metrics.${k}.def`),
    how: t(`screens.stats.loadTab.metrics.${k}.how`),
    bandsLabel: t('screens.stats.loadTab.info.lines'),
    bands,
    caveats: [t(`screens.stats.loadTab.metrics.${k}.caveat`)],
    source: t('screens.stats.loadTab.info.source', { tier: tier(k) }),
  }
})
</script>

<template>
  <PageAnalytics :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="fatigue" :heading="t('screens.stats.load')" :window="windowText">
    <template #header-actions>
      <MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" />
    </template>
    <template #tabs><StatsTabs current="opterecenje" /></template>
    <template #filters>
      <div class="lg:hidden"><MpRange v-model="range" :label="t('screens.stats.window')" :options="windows.options.value" /></div>
      <StatsNotes :notes="notes" />
    </template>

    <template #kpis>
      <MpKpiGrid v-if="!empty && !(query.isError.value && !data)" :cols="4">
        <MpKpi v-for="k in kpis" :key="k.key" variant="tone" :label="k.label" :value="k.value" :tone="k.tone" :delta="k.delta" :status="k.status" :sub="k.sub" :loading="loading" />
      </MpKpiGrid>
    </template>

    <template #hero>
      <MpEmpty v-if="query.isError.value && !data" variant="card" tone="fatigue" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="empty" variant="card" tone="fatigue" icon="duotone-chart-line-up" :title="t('screens.stats.loadTab.empty.title')" :text="t('screens.stats.loadTab.empty.text')" />
      <MpCard
        v-else
        tone="fatigue"
        icon="duotone-chart-line-up"
        :title="t('screens.stats.loadTab.lanes.title')"
        :window="windows.long(range)"
        :info="t('screens.stats.loadTab.lanes.info')"
        :info-open="infoKey === 'lanes'"
        @info="infoKey = 'lanes'"
      >
        <template v-if="refreshing" #header-end><MpSpinner size="sm" :label="t('common.loading')" /></template>
        <MpChart preset="loadLanes" :data="lanesData" :opts="lanesOpts" :label="t('screens.stats.loadTab.lanes.title')">
          <template v-if="lanesAverages.length" #head><MpChartAverages :items="lanesAverages" /></template>
        </MpChart>
        <template v-if="raceText" #footer><span>{{ raceText }}</span></template>
      </MpCard>
    </template>

    <template v-if="loading">
      <MpSkeleton v-for="i in 3" :key="i" shape="card" />
    </template>
    <template v-else-if="data && !empty">
      <!-- a row of its own: the tall spike card never stretches the Tier C cards beside it -->
      <MpCard class="col-span-full" tone="volume" icon="duotone-sneaker-move" :title="t('screens.stats.loadTab.spike.title')" :info="t('screens.stats.loadTab.spike.info')" :info-open="infoKey === 'spike'" @info="infoKey = 'spike'">
        <template #header-end><MpBadge :tone="studied ? 'ok' : undefined" size="sm">{{ studied ? t('screens.stats.loadTab.spike.strong') : t('screens.stats.loadTab.spike.described') }}</MpBadge></template>
        <div class="flex flex-col gap-3 min-w-0">
          <MpSegmented v-model="measure" :label="t('screens.stats.loadTab.spike.measure')" :options="measureOptions" size="sm" block />
          <MpList variant="separated">
            <MpRow v-for="b in bandRows" :key="b.key" size="sm" :title="b.title" :sub="b.sub" :trailing="b.trailing" />
          </MpList>
          <MpDivider :label="t('screens.stats.loadTab.spike.recent')" />
          <MpList v-if="flagged.length" variant="separated">
            <MpRow v-for="f in flagged" :key="f.id" :title="f.title" :sub="f.sub" :trailing="f.trailing" :trailing-sub="f.trailingSub" :to="{ name: 'activity', params: { id: f.id } }" />
          </MpList>
          <MpEmpty v-else size="sm" tone="volume" icon="duotone-sneaker-move" :title="t('screens.stats.loadTab.spike.none')" :text="t('screens.stats.loadTab.spike.noneText')" />
        </div>
      </MpCard>

      <MpCard v-for="m in small" :key="m.key" tone="fatigue" :icon="m.icon" :title="m.title" :info="t('screens.stats.loadTab.metrics.' + m.key + '.info')" :info-open="infoKey === m.key" @info="infoKey = m.key">
        <template #header-end><MpBadge size="sm">{{ tierText(m.key) }}</MpBadge></template>
        <MpChart preset="area" :data="m.chart" :opts="m.opts" h="md" :label="m.title">
          <template #head><MpChartAverages :items="m.averages" /></template>
        </MpChart>
        <MpCardNote v-if="m.note">{{ m.note }}</MpCardNote>
      </MpCard>
    </template>
  </PageAnalytics>

  <StatsInfo v-model:open="infoOpen" :content="info" />
</template>
