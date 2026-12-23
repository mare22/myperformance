<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCard, MpChart, MpInfoSheet, MpSheet, MpTable, type TableColumn } from '../../../components/ui'
import type { ActivityPayload, HrZoneBound, Lap } from '../../../api/training/types'
import { climb, distance, duration, hr, num, pace } from '../../../lib/format'
import { zoneTone } from '../shared'
import { DESKTOP, useMedia } from '../useMedia'

/**
 * Kilometres (the splitsBars preset: length = speed, colour = the kilometre's heart-rate zone
 * under the bounds valid on that day) and laps (a table that becomes cards on phone). Splits exist
 * on foot only; a single lap is the whole session, so laps show from two.
 */
const props = defineProps<{ payload: ActivityPayload }>()
const { t } = useI18n()
const info = ref(false)
const wide = useMedia(DESKTOP)

const bounds = computed(() => (props.payload.zones.hr.zones as Array<HrZoneBound & { seconds: number | null }>).filter((z) => 'lo' in z))
function zoneOf(bpm: number | null): number | undefined {
  if (bpm === null) return undefined
  const z = bounds.value.find((b) => bpm >= b.lo && (b.hi === null || bpm < b.hi))
  return z ? Math.min(z.zone_index, 4) + 1 : undefined
}

const splits = computed(() =>
  props.payload.splits
    .filter((s) => s.pace_s_per_km !== null)
    .map((s, i) => ({
      km: i + 1,
      pace: s.pace_s_per_km,
      zone: zoneOf(s.avg_hr),
      hr: s.avg_hr,
      climb: s.elevation_difference_m,
      // the last, short kilometre says how long it was
      label: s.distance_m !== null && s.distance_m < 950 ? num(s.distance_m / 1000, 1) : String(i + 1),
    })),
)
const window = computed(() => (bounds.value.length ? t('screens.activity.sections.splitsWindow') : undefined))

const foot = computed(() => !props.payload.not_applicable.includes('pace'))
const climbs = computed(() => props.payload.laps.some((l) => l.elevation_gain_m !== null))
const columns = computed<TableColumn<Lap & Record<string, unknown>>[]>(() => {
  const cols: TableColumn<Lap & Record<string, unknown>>[] = [
    {
      key: 'lap',
      label: t('screens.activity.laps.lap'),
      title: true,
      format: (l) => String(l.lap_index + lapBase.value),
      // phone (each lap a card): the distance folds under the lap number, so the card stays short
      sub: (l) => (wide.value || l.distance_m === null ? undefined : `${distance(l.distance_m, 2)}\u00a0km`),
    },
  ]
  if (wide.value) cols.push({ key: 'distance', label: t('screens.activity.laps.distance'), num: true, unit: 'km', format: (l) => (l.distance_m === null ? null : distance(l.distance_m, 2)) })
  cols.push(
    { key: 'time', label: t('screens.activity.laps.time'), num: true, format: (l) => (l.moving_time_s === null ? null : duration(l.moving_time_s)) },
  )
  if (foot.value) cols.push({ key: 'pace', label: t('screens.activity.laps.pace'), num: true, unit: '/km', format: (l) => (l.pace_s_per_km === null ? null : pace(l.pace_s_per_km)) })
  else cols.push({ key: 'speed', label: t('screens.activity.kpi.speed'), num: true, unit: 'km/h', format: (l) => (l.avg_speed_mps === null ? null : num(l.avg_speed_mps * 3.6, 1)) })
  cols.push({
    key: 'hr',
    label: t('screens.activity.laps.hr'),
    num: true,
    format: (l) => (l.avg_hr === null ? null : hr(l.avg_hr)),
    tone: (l) => {
      const z = zoneOf(l.avg_hr)
      return z ? zoneTone(z - 1) : undefined
    },
  })
  if (climbs.value && wide.value) cols.push({ key: 'climb', label: t('screens.activity.laps.climb'), num: true, unit: 'm', format: (l) => (l.elevation_gain_m === null ? null : climb(l.elevation_gain_m)) })
  return cols
})
const laps = computed(() => props.payload.laps as Array<Lap & Record<string, unknown>>)
/** Strava numbers laps from 1; a file that starts at 0 is shifted so the first lap is "1". */
const lapBase = computed(() => (laps.value.some((l) => l.lap_index === 0) ? 1 : 0))
/** Auto laps every kilometre repeat the kilometres above: shown only when they say something new. */
const autoKm = computed(() => {
  const l = laps.value
  if (l.length < 2 || l.length !== props.payload.splits.length) return false
  return l.slice(0, -1).every((lap) => lap.distance_m !== null && Math.abs(lap.distance_m - 1000) <= 25)
})
const showLaps = computed(() => laps.value.length > 1 && !autoKm.value)
</script>

<template>
  <MpCard
    v-if="splits.length"
    :title="t('screens.activity.sections.splits')"
    :window="window"
    icon="duotone-chart-bar"
    tone="pace"
    :info="t('screens.activity.sections.splitsInfo')"
    :info-open="info"
    @info="info = true"
  >
    <MpChart preset="splitsBars" :data="{ splits }" :opts="{ window: payload.activity.name ?? undefined }" :label="t('screens.activity.charts.splitsLabel')" />
  </MpCard>
  <MpCard v-if="showLaps" :title="t('screens.activity.sections.laps')" :window="String(laps.length)" icon="duotone-flag-checkered" tone="time">
    <MpTable :columns="columns" :rows="laps" :row-key="(l) => l.lap_index" density="compact" collapse />
  </MpCard>
  <MpSheet v-model:open="info" :title="t('screens.activity.metrics.info.splits.term')" variant="info">
    <MpInfoSheet :term="t('screens.activity.metrics.info.splits.term')" icon="duotone-chart-bar" tone="pace" :def="t('screens.activity.metrics.info.splits.def')" />
  </MpSheet>
</template>
