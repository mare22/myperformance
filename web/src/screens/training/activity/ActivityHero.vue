<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MpBadge,
  MpButton,
  MpCard,
  MpInfo,
  MpInfoSheet,
  MpKpi,
  MpKpiGrid,
  MpMap,
  MpSegmented,
  MpSheet,
  MpStatus,
  type Tone,
} from '../../../components/ui'
import type { ActivityPayload, SpikeBandKey } from '../../../api/training/types'
import { BASEMAP_ATTRIBUTION } from '../../../lib/basemap'
import { climb, distance, duration, hr, kcal, num, pace } from '../../../lib/format'
import { isFoot } from '../../../lib/sport'
import { medalTone, useTrainingWords } from '../shared'
import { DESKTOP, useMedia } from '../useMedia'
import ActivityMap from './ActivityMap.vue'

/**
 * The top of one session (theme tpl-aktivnost): the route map hero and the headline numbers.
 *
 * - Map: MapLibre over the app's own tiles. On phone it starts inert behind "Pomeraj mapu" so a
 *   finger on it scrolls the page; from 1024 px with a mouse it can be dragged at once. Wheel zoom
 *   is never on (the page scrolls); zoom is the buttons. No route (treadmill, gym, no GPS) = no map
 *   at all, never an empty frame. If WebGL or the archive fails, the route is drawn as SVG.
 * - `view` (a search parameter): `map` or `stats` - one tap hides the map and the numbers come first.
 * - Numbers: the four that matter on top (in the glass card over the map on desktop), the rest
 *   under them; a figure the sport cannot have is left out, a missing one is a dash. The distance
 *   carries the one load rule with strong evidence: this session against the longest of the 30
 *   days before it (`spike`), described in words with its band, never in red.
 */
const props = defineProps<{ payload: ActivityPayload; view: 'map' | 'stats'; marker?: [number, number] | null }>()
const emit = defineEmits<{ 'update:view': [view: 'map' | 'stats'] }>()
const { t } = useI18n()
const words = useTrainingWords()
const desktop = useMedia(DESKTOP)
const finePointer = useMedia('(pointer: fine)')

const a = computed(() => props.payload.activity)
const na = computed(() => new Set(props.payload.not_applicable))
const route = computed(() => props.payload.route)
const hasRoute = computed(() => (route.value.track?.length ?? 0) >= 2)
const showMap = computed(() => hasRoute.value && props.view === 'map')
const unlocked = ref(false)
const interactive = computed(() => (desktop.value && finePointer.value) || unlocked.value)
const mapFailed = ref(false)
const mapRef = ref<InstanceType<typeof ActivityMap> | null>(null)
/** how much of the map's height the overlay covers (MpMap measures it on every resize); the route is fitted above it */
const overlayPx = ref(0)

const viewOptions = computed(() => [
  { value: 'map' as const, label: t('screens.activity.view.map') },
  { value: 'stats' as const, label: t('screens.activity.view.stats') },
])

/** The SVG fallback: the track projected into the hero's own box (never a map, only the shape). */
const svgRoute = computed(() => {
  const track = route.value.track
  if (!mapFailed.value || !track || track.length < 2) return undefined
  const lat0 = (track.reduce((s, p) => s + p[0], 0) / track.length) * (Math.PI / 180)
  const pts = track.map(([lat, lon]) => [lon * Math.cos(lat0), -lat] as [number, number])
  const xs = pts.map((p) => p[0])
  const ys = pts.map((p) => p[1])
  const [minX, maxX, minY, maxY] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)]
  const W = 390
  const H = 260
  const pad = 28
  const scale = Math.min((W - 2 * pad) / Math.max(maxX - minX, 1e-9), (H - 2 * pad) / Math.max(maxY - minY, 1e-9))
  const ox = (W - (maxX - minX) * scale) / 2
  const oy = (H - (maxY - minY) * scale) / 2
  const xy = (p: [number, number]): [number, number] => [Math.round((ox + (p[0] - minX) * scale) * 10) / 10, Math.round((oy + (p[1] - minY) * scale) * 10) / 10]
  const d = pts.map((p, i) => `${i ? 'L' : 'M'}${xy(p).join(' ')}`).join('')
  return { d, start: xy(pts[0]!), end: xy(pts[pts.length - 1]!) }
})

// ---- the numbers -------------------------------------------------------------------------------
type Kpi = { key: string; label: string; value: string | null; unit?: string; tone: Tone; sub?: string }
const spike = computed(() => props.payload.spike?.distance ?? null)
const head = computed<Kpi[]>(() => {
  const r = a.value
  const list: Kpi[] = []
  if (!na.value.has('distance')) {
    let sub: string | undefined
    if (spike.value?.max30 !== null && spike.value?.max30 !== undefined) sub = t('screens.activity.kpi.longest30', { v: distance(spike.value.max30) })
    else if (spike.value && spike.value.value !== null) sub = t('screens.activity.kpi.first30')
    list.push({ key: 'distance', label: t('screens.activity.kpi.distance'), value: r.distance_m === null ? null : distance(r.distance_m, r.distance_m < 10000 ? 2 : 1), unit: 'km', tone: 'volume', sub })
  }
  const elapsedSub = r.elapsed_time_s !== null && r.moving_time_s !== null && r.elapsed_time_s - r.moving_time_s >= 60 ? t('screens.activity.kpi.elapsed', { v: duration(r.elapsed_time_s) }) : undefined
  list.push({
    key: 'time',
    label: na.value.has('distance') ? t('screens.activity.kpi.duration') : t('screens.activity.kpi.time'),
    value: r.moving_time_s === null ? null : duration(r.moving_time_s),
    tone: 'time',
    sub: elapsedSub,
  })
  if (!na.value.has('pace')) {
    const gap = props.payload.metrics.gap_s_per_km
    list.push({ key: 'pace', label: t('screens.activity.kpi.pace'), value: r.pace_s_per_km === null ? null : pace(r.pace_s_per_km), unit: '/km', tone: 'pace', sub: gap === null ? undefined : t('screens.activity.kpi.gapSub', { v: pace(gap) }) })
  } else if (!na.value.has('distance')) {
    list.push({ key: 'speed', label: t('screens.activity.kpi.speed'), value: r.avg_speed_mps === null ? null : num(r.avg_speed_mps * 3.6, 1), unit: 'km/h', tone: 'pace' })
  }
  list.push({ key: 'hr', label: t('screens.activity.kpi.hr'), value: r.avg_hr === null ? null : hr(r.avg_hr), tone: 'hr', sub: r.max_hr === null ? undefined : t('screens.activity.kpi.maxHr', { v: hr(r.max_hr) }) })
  return list
})
const more = computed<Kpi[]>(() => {
  const r = a.value
  const m = props.payload.metrics
  const list: Kpi[] = []
  if (!na.value.has('elevation') && !na.value.has('distance')) {
    const loss = r.elevation_loss_m ?? m.elevation_loss_m
    list.push({ key: 'climb', label: t('screens.activity.kpi.climb'), value: r.elevation_gain_m === null ? null : climb(r.elevation_gain_m), unit: 'm', tone: 'climb', sub: loss === null ? undefined : t('screens.activity.kpi.descent', { v: climb(loss) }) })
  }
  list.push({ key: 'kcal', label: t('screens.activity.kpi.kcal'), value: r.calories === null ? null : kcal(r.calories), unit: 'kcal', tone: 'kcal', sub: r.calories === null ? undefined : t('screens.activity.kpi.fromWatch') })
  if (isFoot(r.sport_type) && !na.value.has('distance')) {
    const steps = r.avg_cadence !== null && r.cadence_steps_factor !== null ? r.avg_cadence * r.cadence_steps_factor : null
    list.push({ key: 'cadence', label: t('screens.activity.kpi.cadence'), value: steps === null ? null : num(steps), unit: '/min', tone: 'pace' })
  } else if (r.avg_watts !== null) {
    list.push({ key: 'power', label: t('screens.activity.kpi.power'), value: num(r.avg_watts), unit: 'W', tone: 'fatigue' })
  }
  list.push({ key: 'load', label: t('screens.activity.kpi.load'), value: m.load === null ? null : num(m.load), tone: 'fatigue', sub: t(`screens.activity.metrics.sources.${m.load_source}`) })
  return list
})
const headInOverlay = computed(() => desktop.value && showMap.value)

// ---- badges on the map / above the numbers ------------------------------------------------------
const badge = computed(() => words.workoutBadge(a.value.workout_type))
const bestMedal = computed(() => {
  const best = [...props.payload.best_efforts].filter((e) => medalTone(e.pr_rank)).sort((x, y) => (x.pr_rank ?? 9) - (y.pr_rank ?? 9) || (y.distance_m ?? 0) - (x.distance_m ?? 0))[0]
  if (!best) return undefined
  return { tone: medalTone(best.pr_rank)!, text: `${words.effortName(best.name)} · ${duration(best.elapsed_time_s)}` }
})
const noRoute = computed(() => {
  if (hasRoute.value || na.value.has('distance')) return undefined
  if (a.value.trainer) return t('screens.activity.map.treadmill')
  const reason = route.value.reason
  return reason ? t(`screens.activity.map.noRoute.${reason}`) : t('screens.activity.map.indoor')
})

// ---- the spike rule -------------------------------------------------------------------------------
const spikeOpen = ref(false)
const band = computed<SpikeBandKey | null>(() => spike.value?.band ?? null)
const spikeBands = computed(() =>
  (props.payload.spike?.bands ?? []).map((b) => ({
    label: t(`screens.activity.spike.bandNames.${b.key}`),
    value: t('screens.activity.spike.hazard', { v: num(b.hr, 2) }),
    tone: (b.key === band.value ? 'watch' : undefined) as Tone | undefined,
  })),
)
</script>

<template>
  <div v-if="hasRoute" class="flex">
    <MpSegmented :model-value="view" :label="t('screens.activity.view.label')" :options="viewOptions" size="sm" :block="!desktop" @update:model-value="(v) => v && emit('update:view', v)" />
  </div>

  <MpMap v-if="showMap" :h="desktop ? 'lg' : 'md'" :route="svgRoute" :attribution="route.basemap ? BASEMAP_ATTRIBUTION : undefined" :aria-label="t('screens.activity.map.label')" role="region" @overlay-size="(px) => (overlayPx = px)">
    <template #ground>
      <ActivityMap v-if="!mapFailed" ref="mapRef" :track="route.track!" :bounds="route.bounds" :basemap="route.basemap" :marker="marker" :interactive="interactive" :pad-bottom="overlayPx + 16" @failed="mapFailed = true" />
    </template>
    <template #overlay>
      <MpCard v-if="headInOverlay" variant="glass" size="sm" class="basis-full max-w-[640px]">
        <MpKpiGrid :cols="4">
          <MpKpi v-for="k in head" :key="k.key" size="sm" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" />
        </MpKpiGrid>
      </MpCard>
      <MpBadge v-if="badge" :tone="badge.tone" :size="desktop ? 'lg' : undefined">{{ badge.text }}</MpBadge>
      <MpBadge v-if="bestMedal" :tone="bestMedal.tone" icon="fill-medal" :size="desktop ? 'lg' : undefined">{{ bestMedal.text }}</MpBadge>
      <span class="flex-1" />
      <template v-if="!mapFailed">
        <!-- a mouse gets zoom buttons; a finger pinches once the map is unlocked -->
        <template v-if="desktop && finePointer">
          <MpButton variant="secondary" size="sm" icon="bold-plus" :label="t('screens.activity.map.zoomIn')" @click="mapRef?.zoomIn()" />
          <MpButton variant="secondary" size="sm" icon="bold-minus" :label="t('screens.activity.map.zoomOut')" @click="mapRef?.zoomOut()" />
          <MpButton variant="secondary" size="sm" icon="regular-crosshair-simple" :label="t('screens.activity.map.fit')" @click="mapRef?.fit()" />
        </template>
        <template v-else>
          <MpButton v-if="unlocked" variant="secondary" size="sm" icon="regular-crosshair-simple" :label="t('screens.activity.map.fit')" @click="mapRef?.fit()" />
          <MpButton variant="secondary" size="sm" :icon="unlocked ? 'regular-lock-simple' : 'regular-hand-grabbing'" :pressed="unlocked" @click="unlocked = !unlocked">
            {{ unlocked ? t('screens.activity.map.lock') : t('screens.activity.map.unlock') }}
          </MpButton>
        </template>
      </template>
    </template>
  </MpMap>

  <div v-if="noRoute || badge || bestMedal || band" class="flex flex-wrap items-center gap-2" :class="showMap ? 'lg:hidden' : ''">
    <MpBadge v-if="noRoute" icon="regular-map-trifold">{{ noRoute }}</MpBadge>
    <template v-if="!showMap">
      <MpBadge v-if="badge" :tone="badge.tone">{{ badge.text }}</MpBadge>
      <MpBadge v-if="bestMedal" :tone="bestMedal.tone" icon="fill-medal">{{ bestMedal.text }}</MpBadge>
    </template>
    <span v-if="band" class="inline-flex items-center gap-1">
      <MpStatus tone="watch">{{ t('screens.activity.spike.status', { band: t(`screens.activity.spike.bandNames.${band}`) }) }}</MpStatus>
      <MpInfo :label="t('screens.activity.kpi.spikeInfo')" :expanded="spikeOpen" @click="spikeOpen = true" />
    </span>
  </div>
  <div v-if="band && showMap" class="hidden lg:flex items-center gap-1">
    <MpStatus tone="watch">{{ t('screens.activity.spike.status', { band: t(`screens.activity.spike.bandNames.${band}`) }) }}</MpStatus>
    <MpInfo :label="t('screens.activity.kpi.spikeInfo')" :expanded="spikeOpen" @click="spikeOpen = true" />
  </div>

  <MpKpiGrid v-if="!headInOverlay" :cols="2">
    <MpKpi v-for="k in head" :key="k.key" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :sub="k.sub" />
  </MpKpiGrid>
  <MpKpiGrid :cols="4">
    <MpKpi v-for="k in more" :key="k.key" :size="desktop ? undefined : 'sm'" :label="k.label" :value="k.value" :unit="k.unit" :tone="k.tone" :sub="k.sub" />
  </MpKpiGrid>

  <MpSheet v-model:open="spikeOpen" :title="t('screens.activity.spike.term')" variant="info">
    <MpInfoSheet
      :term="t('screens.activity.spike.term')"
      icon="duotone-path"
      tone="volume"
      :def="t('screens.activity.spike.def')"
      :bands-label="t('screens.activity.spike.bands')"
      :bands="spikeBands"
      :source="payload.spike ? t('screens.activity.spike.source', { source: payload.spike.source }) : undefined"
    >
      <template v-if="spike?.ratio != null" #how>{{ t('screens.activity.spike.ratio', { v: num(spike.ratio, 2) }) }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
