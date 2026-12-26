<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpKpi, MpKpiGrid, type DeltaProps } from '../../../components/ui'
import { useVolumeQuery } from '../../../api/training/queries'
import type { TrainingFilters } from '../../../api/training/filters'
import { climb, distance, hoursMinutes, num } from '../../../lib/format'
import { volumeDelta } from '../../../lib/volume'

/**
 * The feed's window in four numbers (sessions, distance, time, climb) with the change against the
 * window of the same length before it - from the same filters, through stats/volume, which sums
 * and compares on the server (missing figures left out and counted there). A window with nothing
 * before it (the whole history) has no delta: no pill rather than an invented baseline.
 */
const props = defineProps<{ filters: TrainingFilters }>()
const { t } = useI18n()

const params = computed(() => {
  const f = props.filters
  return {
    ...f,
    // the feed's defaults (every sport, the whole history), said out loud: volume's own are runs, 12 weeks
    sport: f.sport ?? 'all',
    range: f.range ?? (f.start || f.end ? undefined : 'all'),
    bucket: 'month' as const,
    compare: 'prior' as const,
  }
})
const volume = useVolumeQuery(params)
const data = computed(() => volume.data.value)
const loading = computed(() => volume.isPending.value)

/** Described, never judged: the same rule as Statistics -> Running (lib/volume.ts). */
function deltaOf(key: string, format: (abs: number) => string): DeltaProps | undefined {
  const c = data.value?.compare
  if (!c?.baseline) return undefined
  return volumeDelta(c.delta?.[key], format, t('screens.feed.kpis.base', { n: c.baseline.days }))
}

const totals = computed(() => data.value?.totals)
</script>

<template>
  <MpKpiGrid :cols="4" :aria-label="t('screens.feed.kpis.label')">
    <MpKpi
      size="sm"
      tone="accent"
      :label="t('screens.feed.kpis.sessions')"
      :value="totals ? num(totals.activities) : null"
      :loading="loading"
      :delta="deltaOf('activities', (v) => num(v))"
    />
    <MpKpi
      size="sm"
      tone="volume"
      :label="t('screens.feed.kpis.distance')"
      :value="totals?.distance_m == null ? null : distance(totals.distance_m)"
      unit="km"
      :loading="loading"
      :delta="deltaOf('distance_m', (v) => distance(v))"
    />
    <MpKpi
      size="sm"
      tone="time"
      :label="t('screens.feed.kpis.time')"
      :value="totals?.moving_time_s == null ? null : hoursMinutes(totals.moving_time_s)"
      unit="h"
      :loading="loading"
      :delta="deltaOf('moving_time_s', (v) => hoursMinutes(v))"
    />
    <MpKpi
      size="sm"
      tone="climb"
      :label="t('screens.feed.kpis.climb')"
      :value="totals?.elevation_gain_m == null ? null : climb(totals.elevation_gain_m)"
      unit="m"
      :loading="loading"
      :delta="deltaOf('elevation_gain_m', (v) => climb(v))"
    />
  </MpKpiGrid>
</template>
