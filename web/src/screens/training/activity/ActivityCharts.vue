<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpAlert, MpCard, MpChart, MpDivider, MpEmpty } from '../../../components/ui'
import { useActivityStreamsQuery } from '../../../api/training/queries'
import type { ActivityPayload, HrZoneBound } from '../../../api/training/types'
import type { ChartOptions } from '../../../lib/charts'
import { climb, duration, hr, pace } from '../../../lib/format'

/**
 * Heart rate (coloured by zone), pace with GAP and altitude of one session, stacked on one x axis
 * (distance in km when the recording has it, else time) and sharing one pointer: the charts are in
 * one ECharts group, and the x under the pointer goes out as `marker` (the bin's position) for the
 * map. Each chart appears only when its channel was recorded and the sport can have it; pace and
 * GAP exist on foot only. The series come from GET .../streams, asked only when the activity says
 * the recording exists.
 */
const props = defineProps<{ payload: ActivityPayload }>()
const emit = defineEmits<{ marker: [position: [number, number] | null] }>()
const { t } = useI18n()

const a = computed(() => props.payload.activity)
const available = computed(() => props.payload.streams.available)
const streams = useActivityStreamsQuery(() => a.value.id, { points: 600 }, available)
const series = computed(() => streams.data.value?.series ?? null)
const loading = computed(() => available.value && streams.isPending.value)

/** Distance when every bin has one (an x cannot be missing), else time. */
const x = computed<{ byKm: boolean; xs: number[] } | null>(() => {
  const s = series.value
  if (!s) return null
  const d = s.distance_m
  const na = props.payload.not_applicable.includes('distance')
  if (!na && d && d.length && d.every((v) => typeof v === 'number' && Number.isFinite(v)) && (d[d.length - 1] as number) > 200) {
    return { byKm: true, xs: (d as number[]).map((m) => m / 1000) }
  }
  return { byKm: false, xs: s.time_s }
})
const xKey = computed(() => (x.value?.byKm ? 'km' : 't'))

const group = computed(() => `activity-${a.value.id}`)
// no window note in the tooltips: three of them show at once, each should stay one or two lines
const base = computed<ChartOptions>(() => ({ grid: { left: 46, right: 32, containLabel: false } }))

const hrBounds = computed(() => {
  const zones: HrZoneBound[] = streams.data.value?.zones.zones ?? []
  return zones.map((z) => z.hi).filter((v): v is number => typeof v === 'number').slice(0, 4)
})
const z4plus = computed(() => {
  const zones = props.payload.zones.hr
  if (!zones.available) return null
  const secs = zones.zones.filter((z) => z.zone_index >= 3).map((z) => z.seconds)
  return secs.some((s) => s === null) ? null : secs.reduce<number>((sum, s) => sum + (s ?? 0), 0)
})

const hrData = computed(() => (series.value?.hr && x.value ? { [xKey.value]: x.value.xs, hr: series.value.hr, zones: hrBounds.value } : undefined))
const hrOpts = computed<ChartOptions>(() => ({
  ...base.value,
  average: a.value.avg_hr ?? undefined,
  averages: [
    { label: t('screens.activity.charts.avg'), value: a.value.avg_hr === null ? null : hr(a.value.avg_hr), tone: 'hr' },
    { label: t('screens.activity.charts.max'), value: a.value.max_hr === null ? null : hr(a.value.max_hr), tone: 'zone-5' },
    { label: t('screens.activity.charts.z4plus'), value: z4plus.value === null ? null : duration(z4plus.value) },
  ],
}))

const onFoot = computed(() => !props.payload.not_applicable.includes('pace'))
const paceData = computed(() =>
  onFoot.value && series.value?.pace_s_per_km && x.value
    ? { [xKey.value]: x.value.xs, pace: series.value.pace_s_per_km, gap: series.value.gap_s_per_km ?? [] }
    : undefined,
)
const paceOpts = computed<ChartOptions>(() => ({
  ...base.value,
  average: a.value.pace_s_per_km ?? undefined,
  averageGap: props.payload.metrics.gap_s_per_km ?? undefined,
  averages: [
    { label: t('screens.activity.kpi.pace'), value: a.value.pace_s_per_km === null ? null : pace(a.value.pace_s_per_km), unit: '/km', tone: 'pace' },
    { label: t('screens.activity.charts.gap'), value: props.payload.metrics.gap_s_per_km === null ? null : pace(props.payload.metrics.gap_s_per_km), unit: '/km' },
  ],
}))

const climbMeasured = computed(() => !props.payload.not_applicable.includes('elevation') && a.value.elevation_gain_m !== null)
const altData = computed(() =>
  climbMeasured.value && series.value?.altitude_m && x.value
    ? { [xKey.value]: x.value.xs, alt: series.value.altitude_m, grade: series.value.grade_pct ?? [] }
    : undefined,
)
const altOpts = computed<ChartOptions>(() => ({
  ...base.value,
  averages: [
    { label: t('screens.activity.charts.climb'), value: climb(a.value.elevation_gain_m), unit: 'm', tone: 'climb' },
    { label: t('screens.activity.charts.high'), value: a.value.elev_high_m === null ? null : climb(a.value.elev_high_m), unit: 'm' },
    { label: t('screens.activity.charts.low'), value: a.value.elev_low_m === null ? null : climb(a.value.elev_low_m), unit: 'm' },
  ],
}))

/** Which charts this session can have at all (before the series arrive: from the session row). */
const wants = computed(() => ({
  hr: a.value.avg_hr !== null,
  pace: onFoot.value && a.value.distance_m !== null,
  alt: climbMeasured.value,
}))
const count = computed(() => [wants.value.hr, wants.value.pace, wants.value.alt].filter(Boolean).length)
const any = computed(() => count.value > 0)
/** The card's title says what it holds: one chart is named by itself. */
const title = computed(() => {
  const names = (['hr', 'pace', 'altitude'] as const).filter((k) => wants.value[k === 'altitude' ? 'alt' : k]).map((k) => t(`screens.activity.chartWords.${k}`))
  if (names.length === 1) return t(`screens.activity.sections.${wants.value.hr ? 'hr' : wants.value.pace ? 'pace' : 'altitude'}`)
  const list = names.length > 2 ? `${names.slice(0, -1).join(', ')} ${t('screens.activity.chartWords.and')} ${names[names.length - 1]}` : names.join(` ${t('screens.activity.chartWords.and')} `)
  return list.charAt(0).toUpperCase() + list.slice(1)
})

/**
 * The pointer's x -> the nearest bin -> its position (the map's marker). The marker stays where
 * the pointer last was when it leaves the charts: the map is above them, so a finger lifts (or a
 * page scrolls) before the eye gets there.
 */
function onAxis(value: number | null): void {
  const s = series.value
  const xs = x.value?.xs
  if (value === null) return
  if (!s?.latlng || !xs?.length) {
    emit('marker', null)
    return
  }
  let lo = 0
  let hi = xs.length - 1
  while (hi - lo > 1) {
    const mid = (lo + hi) >> 1
    if ((xs[mid] as number) < value) lo = mid
    else hi = mid
  }
  const i = Math.abs((xs[hi] as number) - value) < Math.abs((xs[lo] as number) - value) ? hi : lo
  emit('marker', s.latlng[i] ?? null)
}
</script>

<template>
  <MpCard v-if="any" :title="title" icon="duotone-pulse" tone="hr">
    <MpEmpty
      v-if="!available"
      size="sm"
      variant="dashed"
      icon="duotone-chart-line-up"
      :title="title"
      :text="t(`screens.activity.streams.${payload.streams.reason ?? 'no_file'}`)"
    />
    <MpAlert v-else-if="streams.isError.value" tone="watch" variant="compact" :text="t('screens.activity.charts.error')" />
    <div v-else class="flex flex-col gap-3">
      <template v-if="wants.hr">
        <MpDivider v-if="count > 1" :label="t('screens.activity.sections.hr')" />
        <MpChart
          preset="hrTrace"
          h="md"
          :group="group"
          :data="loading ? undefined : hrData ?? { hr: [] }"
          :opts="hrOpts"
          :empty="!loading && !hrData ? t('screens.activity.charts.noHr') : undefined"
          :label="t('screens.activity.charts.hrLabel')"
          @axis="onAxis"
        />
      </template>
      <template v-if="wants.pace">
        <MpDivider v-if="count > 1" :label="t('screens.activity.sections.pace')" />
        <MpChart
          preset="paceWithGap"
          h="sm"
          :group="group"
          :data="loading ? undefined : paceData ?? { pace: [] }"
          :opts="paceOpts"
          :empty="!loading && !paceData ? t('screens.activity.charts.noPace') : undefined"
          :label="t('screens.activity.charts.paceLabel')"
          @axis="onAxis"
        />
      </template>
      <template v-if="wants.alt">
        <MpDivider v-if="count > 1" :label="t('screens.activity.sections.altitude')" />
        <MpChart
          preset="altitude"
          h="sm"
          :group="group"
          :data="loading ? undefined : altData ?? { alt: [] }"
          :opts="altOpts"
          :empty="!loading && !altData ? t('screens.activity.charts.noAlt') : undefined"
          :label="t('screens.activity.charts.altLabel')"
          @axis="onAxis"
        />
      </template>
    </div>
  </MpCard>
</template>
